"""Worker main loop: heartbeat thread + job loop (docs/VPS_PROTOCOL.md).

* The heartbeat thread reports telemetry, applies the server config and runs
  allowlisted commands.
* The job loop claims one job at a time, runs its steps on the browser and
  reports ``/progress`` after every step (honouring ``continue=false``:
  paused -> poll every 10 s, cancelled -> close the session and go idle),
  uploads screenshots and finishes with ``/complete`` or ``/fail``.
* The current job is persisted in ``current_job.json``. When the server is
  unreachable the worker keeps that state, retries with jittered backoff and
  resumes after reconnecting - or after a process restart. A final
  ``/complete`` / ``/fail`` is persisted before it is sent and is never sent
  twice once acknowledged.
"""

from __future__ import annotations

import base64
import json
import logging
import os
import socket
import threading
import time
from collections.abc import Callable
from dataclasses import dataclass
from typing import Any, TypeVar

from . import __version__, telemetry
from .api import (
    ApiClient,
    ApiError,
    AuthError,
    DeviceRevokedError,
    NotPairedError,
    OperationCancelled,
    backoff_delay,
    is_offline_error,
)
from .browser import BrowserCrashed, BrowserError, BrowserManager, BrowserSettings
from .config import (
    CredentialStore,
    LocalConfig,
    Paths,
    ServerConfigStore,
    atomic_write_json,
    get_paths,
    load_local_config,
    parse_version,
    read_json,
)
from .workflows import (
    AllowlistViolation,
    JobSpec,
    WorkflowError,
    detect_interstitial,
    parse_job,
    parse_search_context,
    redact_url,
    url_allowed,
)

log = logging.getLogger(__name__)
T = TypeVar("T")

MAX_SCREENSHOTS_PER_JOB = 30
REPORT_RETRIES = 2  # API-level retries before the worker's own offline loop takes over


class StopRequested(Exception):
    """The worker is shutting down; the persisted job resumes on the next start."""


class JobLost(Exception):
    """The server no longer assigns this job to us (409 not_claimed etc.)."""


class JobCancelled(Exception):
    pass


@dataclass
class StepOutcome:
    message: str
    http_status: int | None = None
    log: list[dict[str, str]] | None = None


class JobRun:
    """Mutable state of the job being executed; mirrored to current_job.json."""

    def __init__(self, raw: dict[str, Any], state: dict[str, Any] | None = None) -> None:
        state = state or {}
        self.raw = raw
        self.started_at: float = float(state.get("started_at") or time.time())
        self.result: dict[str, Any] = dict(state.get("result") or {})
        self.screenshots: dict[str, str] = dict(state.get("screenshots") or {})
        self.final: dict[str, Any] | None = state.get("final")
        self.resumes: int = int(state.get("resumes") or 0)
        self.last_step: str | None = state.get("last_step")
        self.spec: JobSpec | None = None
        self.paused = False

    @property
    def job_id(self) -> Any:
        return self.raw.get("id")

    def to_state(self) -> dict[str, Any]:
        return {
            "job": self.raw,
            "started_at": self.started_at,
            "result": self.result,
            "screenshots": self.screenshots,
            "final": self.final,
            "resumes": self.resumes,
            "last_step": self.last_step,
            "saved_at": time.time(),
        }


class Worker:
    def __init__(
        self,
        paths: Paths | None = None,
        local_config: LocalConfig | None = None,
        *,
        allow_root: bool = False,
        browser: BrowserManager | None = None,
        api_factory: Callable[[str, CredentialStore, threading.Event, Callable[[AuthError], None]], ApiClient] | None = None,
    ) -> None:
        self.paths = paths or get_paths()
        self.paths.ensure()
        self.local = local_config or load_local_config(self.paths)
        self.allow_root = allow_root
        self.store = CredentialStore(self.paths.credentials_file)
        self.server_config = ServerConfigStore(self.paths)
        self._update_requested: str | None = None
        self.browser = browser or BrowserManager(self.browser_settings)
        self._api_factory = api_factory
        self.api: ApiClient | None = None

        self.exit_event = threading.Event()  # whole process stops
        self.session_stop = threading.Event()  # current paired session stops (auth lost / disconnect)
        self.wake = threading.Event()
        self.config_ready = threading.Event()
        self.exit_code = 0
        self._lock = threading.RLock()
        self.current: JobRun | None = None
        self.worker_status = "idle"
        self.in_session = False
        self.last_error: str | None = None
        self.last_heartbeat_at: float | None = None
        self.heartbeat_count = 0
        self.browser_restart_requested = False
        self.disconnect_requested = False
        self.completed_jobs = 0
        self.failed_jobs = 0
        self._heartbeat_thread: threading.Thread | None = None
        self.internet = telemetry.InternetChecker(self.local.server_url)
        self.job_loop_enabled = self._load_worker_state().get("job_loop_enabled", True)

        from .commands import CommandHandler

        self.commands = CommandHandler(self)

    # ------------------------------------------------------------- settings

    def browser_settings(self) -> BrowserSettings:
        sc = self.server_config.get()
        headless = self.local.headless if sc.headless is None else sc.headless
        return BrowserSettings(
            headless=headless,
            channel=self.local.browser_channel,
            sandbox=self.local.chrome_sandbox,
            timeout_seconds=sc.browser_timeout_seconds or self.local.browser_timeout_seconds,
            viewport_width=self.local.viewport_width,
            viewport_height=self.local.viewport_height,
            auto_restart=sc.auto_restart,
            session_cleanup=sc.session_cleanup,
            allow_root=self.allow_root,
        )

    # ---------------------------------------------------------- persistence

    def _load_worker_state(self) -> dict[str, Any]:
        raw = read_json(self.paths.worker_state_file)
        return raw if isinstance(raw, dict) else {}

    def set_job_loop_enabled(self, enabled: bool) -> None:
        self.job_loop_enabled = enabled
        try:
            atomic_write_json(self.paths.worker_state_file, {"job_loop_enabled": enabled, "updated_at": time.time()})
        except OSError:
            log.warning("Cannot persist worker state")
        self.wake.set()

    def _persist_job(self, run: JobRun) -> None:
        try:
            atomic_write_json(self.paths.current_job_file, run.to_state(), mode=0o640)
        except OSError as exc:
            log.error("Cannot persist current job (%s)", type(exc).__name__)

    def _clear_job(self) -> None:
        try:
            self.paths.current_job_file.unlink()
        except FileNotFoundError:
            pass
        except OSError:
            log.error("Cannot remove current_job.json")

    def load_persisted_job(self) -> dict[str, Any] | None:
        raw = read_json(self.paths.current_job_file)
        if isinstance(raw, dict) and isinstance(raw.get("job"), dict) and raw["job"].get("id") is not None:
            return raw
        return None

    def write_status_file(self) -> None:
        try:
            atomic_write_json(self.paths.status_file, self.status_snapshot())
        except OSError:
            pass

    # --------------------------------------------------------------- status

    def effective_status(self) -> str:
        with self._lock:
            if self.current is not None:
                return "paused" if self.current.paused else "busy"
            if not self.in_session or not self.job_loop_enabled or self.session_stop.is_set():
                return "stopped"
            if self.worker_status == "error":
                return "error"
            return "idle"

    def status_snapshot(self) -> dict[str, Any]:
        with self._lock:
            job = self.current
            return {
                "agent_version": __version__,
                "pid": os.getpid(),
                "worker_status": self.effective_status(),
                "job_loop_enabled": self.job_loop_enabled,
                "current_job_id": job.job_id if job else None,
                "last_error": self.last_error,
                "online": self.api.online if self.api else None,
                "last_heartbeat_at": self.last_heartbeat_at,
                "browser_status": self.browser.status,
                "browser_version": self.browser.browser_version,
                "browser_restarts": self.browser.restart_count,
                "completed_jobs": self.completed_jobs,
                "failed_jobs": self.failed_jobs,
                "updated_at": time.time(),
            }

    def heartbeat_payload(self) -> dict[str, Any]:
        metrics = telemetry.system_metrics()
        sc = self.server_config.get()
        settings = self.browser_settings()
        with self._lock:
            job = self.current
        current_url = self.browser.current_url
        if current_url and not url_allowed(current_url, sc.allowed_domains):
            current_url = None
        payload: dict[str, Any] = {
            "agent_version": __version__,
            "worker_status": self.effective_status(),
            **metrics,
            "current_job_id": job.job_id if job else None,
            "last_error": self.last_error,
            "vps": telemetry.vps_info(
                internet_ok=self.internet.check().get("internet_ok"),
                chrome=self.browser.browser_version or telemetry.chrome_version(),
                browser_status=self.browser.status,
                current_url=redact_url(current_url, 500) if current_url else None,
                headless=settings.headless,
            ),
        }
        return payload

    def health_summary(self) -> dict[str, Any]:
        """Compact summary used by the ``health_check`` command ack (<= 500 chars)."""
        bh = self.browser.health_check(timeout=60)
        m = telemetry.system_metrics()
        net = self.internet.check(force=True)
        with self._lock:
            job = self.current
        summary = {
            "ok": bool(bh.get("ok") or bh.get("busy")) and net.get("server_ok", False),
            "worker": self.effective_status(),
            "job": job.job_id if job else None,
            "browser": bh.get("browser_status"),
            "browser_ok": bh.get("ok"),
            "chrome": self.browser.browser_version or telemetry.chrome_version(),
            "pw": telemetry.playwright_version(),
            "py": telemetry.python_version(),
            "net": net.get("internet_ok"),
            "cpu": m["cpu_percent"],
            "ram": m["ram_percent"],
            "disk": m["disk_percent"],
            "restarts": self.browser.restart_count,
            "up": m["uptime_seconds"],
        }
        if bh.get("error"):
            summary["err"] = str(bh["error"])[:120]
        return summary

    # ------------------------------------------------------------ lifecycle

    def request_exit(self, code: int = 0) -> None:
        self.exit_code = code
        self.exit_event.set()
        self.session_stop.set()
        self.wake.set()
        if self.api is not None:
            self.api.stop_event.set()

    def on_auth_lost(self, err: AuthError) -> None:
        log.error("Authentication lost (%s); worker stopped until the device is re-paired", err.code)
        self.last_error = f"{err.code}: re-pair required"
        self.session_stop.set()
        self.wake.set()

    def _make_api(self, stop_event: threading.Event) -> ApiClient:
        creds = self.store.load()
        server = self.local.server_url or (creds.server_url if creds else "")
        if not server:
            raise NotPairedError()
        if self._api_factory is not None:
            return self._api_factory(server, self.store, stop_event, self.on_auth_lost)
        return ApiClient(
            server,
            self.store,
            stop_event=stop_event,
            on_auth_lost=self.on_auth_lost,
            backoff_cap=self.local.offline_backoff_cap,
        )

    def run(self) -> int:
        """Run until a stop / restart is requested. Returns the process exit code."""
        if os.geteuid() == 0 and not self.allow_root:
            log.error("Refusing to run as root; run as the akdhvps service user")
            from . import EXIT_REFUSED

            return EXIT_REFUSED
        log.info("AK DataHub VPS worker %s starting (pid %d)", __version__, os.getpid())
        waiting_logged = False
        try:
            while not self.exit_event.is_set():
                if self.store.load() is None:
                    if not waiting_logged:
                        log.warning("Not paired: waiting for credentials (run 'akdh-vps pair ...')")
                        waiting_logged = True
                    self.worker_status = "stopped"
                    self.write_status_file()
                    self.exit_event.wait(5)
                    continue
                waiting_logged = False
                self._run_session()
                if self.disconnect_requested:
                    self.disconnect_requested = False
                    log.info("Disconnected; credentials wiped")
                    break
                if not self.exit_event.is_set():
                    self.exit_event.wait(10)  # avoid a tight loop on persistent auth errors
        finally:
            self.browser.shutdown()
            self.write_status_file()
        log.info("Worker exiting with code %d", self.exit_code)
        return self.exit_code

    def _run_session(self) -> None:
        self.session_stop.clear()
        self.config_ready.clear()
        stop_event = threading.Event()
        try:
            self.api = self._make_api(stop_event)
        except NotPairedError:
            self.exit_event.wait(5)
            return
        self.internet = telemetry.InternetChecker(self.api.server_url)
        self.worker_status = "idle"
        if self.server_config.received:
            self.config_ready.set()
        self._heartbeat_thread = threading.Thread(target=self._heartbeat_loop, name="heartbeat", daemon=True)
        self.in_session = True
        self._heartbeat_thread.start()
        try:
            self._job_loop()
        finally:
            self.in_session = False
            stop_event.set()
            self.session_stop.set()
            self.wake.set()
            if self._heartbeat_thread is not None:
                self._heartbeat_thread.join(30)
            self._heartbeat_thread = None

    # -------------------------------------------------------------- heartbeat

    def heartbeat_once(self) -> dict[str, Any]:
        assert self.api is not None
        data = self.api.heartbeat(self.heartbeat_payload(), retries=1)
        self.last_heartbeat_at = time.time()
        self.heartbeat_count += 1
        cfg = data.get("config")
        if isinstance(cfg, dict):
            self.server_config.update(cfg)
            self.config_ready.set()
        elif not self.config_ready.is_set():
            try:
                self.server_config.update(self.api.get_config(retries=1))
                self.config_ready.set()
            except ApiError as exc:
                log.warning("Could not fetch /vps/config (%s)", exc.code)
        if self.current is None and self.server_config.get().auto_update_worker:
            self.request_worker_update()
        commands = data.get("commands")
        if isinstance(commands, list):
            for cmd in commands:
                if isinstance(cmd, dict):
                    self.commands.execute(cmd)
        return data

    def request_worker_update(self, force: bool = False) -> tuple[bool, str]:
        """Ask the root helper to install the newer signed release advertised by the website.

        The worker cannot install code itself (it does not own /opt/akdh-vps). It only writes a
        request; the root helper downloads the archive, checks its sha256 and verifies the Ed25519
        signature against the public key pinned at install time before installing anything.
        """
        rel = self.server_config.get().worker_release
        if not rel:
            return False, "no worker release published on the website"
        try:
            newer = parse_version(rel["version"]) > parse_version(__version__)
        except ValueError:
            return False, "invalid release version"
        if not newer:
            return False, f"already on {__version__} (published {rel['version']})"
        if not force:
            if self._update_requested == rel["signature"]:
                return False, "update already requested"
            prev = read_json(self.paths.update_worker_result)
            # do not retry the exact same signed release after it failed (no update loop);
            # a different signature (e.g. a re-published release) is tried again
            if isinstance(prev, dict) and prev.get("version") == rel["version"] and prev.get("signature") == rel["signature"] and not prev.get("ok"):
                return False, f"update to {rel['version']} failed before: {str(prev.get('error'))[:200]}"
        atomic_write_json(self.paths.update_worker_flag, {**rel, "requested_at": int(time.time()), "from_version": __version__}, mode=0o644)
        self._update_requested = rel["signature"]
        log.info("Worker update %s -> %s requested (root helper verifies the signature)", __version__, rel["version"])
        return True, f"update {__version__} -> {rel['version']} requested"

    def _heartbeat_loop(self) -> None:
        failures = 0
        while not self.session_stop.is_set():
            interval: float = self.server_config.get().heartbeat_interval or self.local.heartbeat_interval
            try:
                data = self.heartbeat_once()
                failures = 0
                try:
                    interval = float(data.get("next_heartbeat_seconds") or interval)
                except (TypeError, ValueError):
                    pass
            except OperationCancelled:
                break
            except (DeviceRevokedError, NotPairedError) as exc:
                self.on_auth_lost(exc)
                break
            except AuthError as exc:
                if self.store.load() is None:  # refresh rejected -> credentials wiped
                    self.on_auth_lost(exc)
                    break
                failures += 1
                interval = max(10.0, backoff_delay(failures, 10.0, 300.0))
                self.last_error = f"heartbeat rejected: {exc.code}"
                log.error("Heartbeat rejected (%s); retrying in %.0fs", exc.code, interval)
            except ApiError as exc:
                failures += 1
                if is_offline_error(exc):
                    interval = min(interval, max(1.0, backoff_delay(failures, 2.0, self.local.offline_backoff_cap)))
                log.warning("Heartbeat failed (%s); next attempt in %.0fs", exc.code, interval)
            except Exception:
                failures += 1
                log.exception("Unexpected heartbeat error")
            self.write_status_file()
            self.session_stop.wait(max(1.0, min(600.0, interval)))

    # --------------------------------------------------------------- job loop

    def _stop_check(self) -> None:
        if self.session_stop.is_set() or self.exit_event.is_set():
            raise StopRequested()

    def _job_loop(self) -> None:
        # wait for the first config (allowed_domains) before touching any job
        while not self.config_ready.is_set():
            if self.session_stop.wait(0.2):
                return
        persisted = self.load_persisted_job()
        if persisted is not None:
            log.info("Resuming persisted job %s", persisted["job"].get("id"))
            run = JobRun(persisted["job"], persisted)
            run.resumes += 1
            self._execute(run)
        claim_failures = 0
        while not self.session_stop.is_set():
            if self.browser_restart_requested and self.current is None:
                self._do_browser_restart()
            if not self.job_loop_enabled:
                self.wake.wait(5)
                self.wake.clear()
                continue
            try:
                assert self.api is not None
                raw = self.api.claim_job(active_job_ids=[], retries=REPORT_RETRIES)
                claim_failures = 0
            except OperationCancelled:
                return
            except AuthError:
                return
            except ApiError as exc:
                claim_failures += 1
                delay = max(0.5, backoff_delay(claim_failures, 2.0, self.local.offline_backoff_cap))
                log.warning("Job claim failed (%s); retrying in %.1fs", exc.code, delay)
                self.session_stop.wait(delay)
                continue
            if raw is None:
                self.wake.wait(self.local.job_poll_seconds)
                self.wake.clear()
                continue
            self._execute(JobRun(raw))

    def _do_browser_restart(self) -> None:
        self.browser_restart_requested = False
        try:
            self.browser.restart()
            log.info("Browser restarted on request")
        except Exception as exc:
            self.last_error = f"browser restart failed: {str(exc)[:200]}"
            log.error("Browser restart failed: %s", exc)

    def _reliable(self, run: JobRun, what: str, fn: Callable[[], T]) -> T:
        """Call ``fn`` until it reaches the server. Offline -> keep state, backoff, retry."""
        attempt = 0
        while True:
            self._stop_check()
            try:
                return fn()
            except OperationCancelled as exc:
                raise StopRequested() from exc
            except ApiError as exc:
                if isinstance(exc, AuthError):
                    raise
                if is_offline_error(exc):
                    attempt += 1
                    self._persist_job(run)
                    delay = max(0.2, backoff_delay(attempt, 1.0, self.local.offline_backoff_cap))
                    if attempt == 1:
                        log.warning("Offline while sending %s for job %s; state kept, retrying", what, run.job_id)
                    if self.session_stop.wait(delay):
                        raise StopRequested() from exc
                    continue
                if exc.http_status in (404, 409) or exc.code in ("not_claimed", "job_not_found", "not_found"):
                    raise JobLost(exc.code) from exc
                raise

    def _execute(self, run: JobRun) -> None:
        job_id = run.job_id
        with self._lock:
            self.current = run
        self._persist_job(run)
        try:
            if run.final is not None:
                self._send_final(run)
                return
            try:
                self._run_steps(run)
            except JobCancelled:
                log.info("Job %s cancelled by the server", job_id)
                self._clear_job()
                return
            except AllowlistViolation as exc:
                log.warning("Job %s stopped: %s", job_id, exc.message)
                run.final = {"kind": "fail", "error": f"{exc.code}: {exc.message}", "retryable": False}
            except WorkflowError as exc:
                log.warning("Job %s rejected: %s", job_id, exc.message)
                run.final = {"kind": "fail", "error": f"{exc.code}: {exc.message}", "retryable": False}
            except BrowserError as exc:
                log.warning("Job %s browser failure (%s): %s", job_id, exc.code, exc)
                run.final = {"kind": "fail", "error": f"{exc.code}: {str(exc)[:300]}", "retryable": exc.retryable}
                if isinstance(exc, BrowserCrashed):
                    self.last_error = "browser crashed"
            if run.final is not None:
                self._send_final(run)
        except StopRequested:
            if self.disconnect_requested:
                self._clear_job()
            else:
                log.info("Stopping with job %s persisted for resume", job_id)
                self._persist_job(run)
        except JobLost as exc:
            log.warning("Job %s is no longer assigned to this VPS (%s); dropping it", job_id, exc)
            self._clear_job()
        except AuthError:
            log.error("Authentication lost during job %s", job_id)
            self._clear_job()
        except Exception as exc:  # unexpected: report as retryable, never crash the loop
            log.exception("Unexpected error in job %s", job_id)
            run.final = {"kind": "fail", "error": f"internal_error: {type(exc).__name__}", "retryable": True}
            try:
                self._send_final(run)
            except (StopRequested, JobLost, AuthError, ApiError):
                pass
        finally:
            spec = run.spec
            if spec is not None:
                self.browser.close_session(spec.browser_session_id, force=self.session_stop.is_set())
            with self._lock:
                self.current = None
            self.write_status_file()

    def _send_final(self, run: JobRun) -> None:
        assert self.api is not None and run.final is not None
        self._persist_job(run)  # written BEFORE sending: a restart re-sends, never re-runs
        final = run.final
        api = self.api
        try:
            if final["kind"] == "complete":
                self._reliable(run, "complete", lambda: api.complete_job(run.job_id, final["result"], final["duration_ms"], retries=REPORT_RETRIES))
                self.completed_jobs += 1
                log.info("Job %s completed", run.job_id)
            else:
                resp = self._reliable(run, "fail", lambda: api.fail_job(run.job_id, final["error"], final["retryable"], retries=REPORT_RETRIES))
                self.failed_jobs += 1
                log.info("Job %s reported failed (retryable=%s, server=%s)", run.job_id, final["retryable"], resp.get("job_status"))
        except JobLost:
            # already finalised by an earlier attempt whose response was lost, or released
            log.info("Server already closed job %s; not re-sending", run.job_id)
        self._clear_job()

    # ------------------------------------------------------------------ steps

    def _progress(self, run: JobRun, step: str, idx: int, total: int, outcome: StepOutcome) -> dict[str, Any]:
        assert self.api is not None
        current_url = self.browser.current_url or "about:blank"
        sc = self.server_config.get()
        if current_url != "about:blank" and not url_allowed(current_url, sc.allowed_domains):
            current_url = "about:blank"
        body: dict[str, Any] = {
            "step": step,
            "step_index": idx,
            "steps_total": total,
            "message": outcome.message[:500],
            "current_url": current_url,
            "http_status": outcome.http_status,
        }
        if outcome.log:
            body["log"] = outcome.log[:20]
        api = self.api
        return self._reliable(run, f"progress:{step}", lambda: api.progress(run.job_id, body, retries=REPORT_RETRIES))

    def _handle_flow(self, run: JobRun, resp: dict[str, Any]) -> None:
        """Honour ``continue=false``: paused -> wait polling, cancelled -> stop."""
        while True:
            status = str(resp.get("job_status") or "running")
            cont = resp.get("continue", True)
            if status == "cancelled":
                raise JobCancelled()
            if cont is not False and status != "paused":
                run.paused = False
                return
            if status != "paused":
                # continue=false for any other reason (e.g. server failed the job)
                raise JobLost(f"server stopped job ({status})")
            if not run.paused:
                log.info("Job %s paused by the server", run.job_id)
            run.paused = True
            if self.session_stop.wait(self.local.pause_poll_seconds):
                raise StopRequested()
            assert self.api is not None
            api = self.api
            resp = self._reliable(run, "progress:waiting", lambda: api.progress(run.job_id, {"step": "waiting"}, retries=REPORT_RETRIES))

    def _run_steps(self, run: JobRun) -> None:
        sc = self.server_config.get()
        settings = self.browser_settings()
        spec = parse_job(run.raw, sc.allowed_domains, settings.timeout_seconds)
        run.spec = spec
        shot_cfg = run.raw.get("screenshot") if isinstance(run.raw.get("screenshot"), dict) else {}
        full_page = bool(shot_cfg.get("full_page", sc.screenshot_full_page))
        try:
            quality = int(shot_cfg.get("quality", sc.screenshot_quality))
        except (TypeError, ValueError):
            quality = sc.screenshot_quality
        log.info(
            "Job %s: %s %s (attempt %s%s)",
            spec.id,
            spec.workflow,
            redact_url(spec.url),
            spec.attempt,
            f", resume {run.resumes}" if run.resumes else "",
        )
        # a job handed out as paused waits before the first step
        if str(run.raw.get("status") or "") == "paused":
            self._handle_flow(run, {"job_status": "paused", "continue": False})

        total = len(spec.steps)
        for idx, step in enumerate(spec.steps, start=1):
            self._stop_check()
            outcome = self._run_step(run, spec, step, full_page, quality)
            run.last_step = step
            self._persist_job(run)
            resp = self._progress(run, step, idx, total, outcome)
            self._handle_flow(run, resp)

        duration_ms = int((time.time() - run.started_at) * 1000)
        result = {
            "final_url": run.result.get("final_url") or spec.url,
            "http_status": run.result.get("http_status"),
            "title": run.result.get("title"),
            "load_ms": run.result.get("load_ms"),
            "search_context": run.result.get("search_context"),
            "page_state": run.result.get("page_state", "ok"),
            "screenshot_ids": list(run.screenshots.values()),
        }
        run.final = {"kind": "complete", "result": result, "duration_ms": duration_ms}

    def _run_step(self, run: JobRun, spec: JobSpec, step: str, full_page: bool, quality: int) -> StepOutcome:
        sid = spec.browser_session_id
        domains = self.server_config.get().allowed_domains
        b = self.browser
        if step == "launch":
            b.open_session(sid, domains)
            return StepOutcome(f"Browser session ready ({b.browser_version or 'chrome'})")
        if step == "navigate":
            nav = b.navigate(sid, spec.url, spec.timeout_seconds)
            run.result.update(final_url=nav["url"], http_status=nav["http_status"], load_ms=nav["elapsed_ms"])
            msg = f"Response {nav['http_status']} after {nav['elapsed_ms'] / 1000:.1f} s"
            if nav["redirects"]:
                msg += f" ({nav['redirects']} redirect(s))"
            return StepOutcome(msg, http_status=nav["http_status"])
        if step == "wait_load":
            res = b.wait_load(sid, spec.timeout_seconds)
            run.result.update(final_url=res["url"], load_ms=res["load_ms"])
            settled = res.get("settled_ms", res["load_ms"])
            return StepOutcome(f"Loaded in {res['load_ms'] / 1000:.1f} s, rendered after {settled / 1000:.1f} s", http_status=run.result.get("http_status"))
        if step == "check":
            return self._check_page(run, sid)
        if step == "screenshot":
            return self._screenshot(run, spec, full_page, quality)
        if step == "context":
            url = run.result.get("final_url") or spec.url
            ctx = parse_search_context(url, spec.command if spec.workflow == "google_maps_search" else None)
            run.result["search_context"] = ctx
            return StepOutcome(f"Search context: {ctx.get('query') or 'none'}")
        if step == "finish":
            if run.result.get("title") is None:
                self._check_page(run, sid)
            if spec.workflow == "google_maps_search" and not run.result.get("search_context"):
                run.result["search_context"] = parse_search_context(run.result.get("final_url") or spec.url, spec.command)
            b.close_session(sid)
            return StepOutcome("Session closed", http_status=run.result.get("http_status"))
        raise WorkflowError("invalid_steps", f"Unknown step {step!r}")

    def _check_page(self, run: JobRun, sid: str) -> StepOutcome:
        info = self.browser.page_info(sid)
        run.result.update(final_url=info["url"], title=info["title"])
        if info.get("http_status") is not None:
            run.result["http_status"] = info["http_status"]
        state = detect_interstitial(info["url"], info["title"], run.result.get("http_status"))
        run.result["page_state"] = state or "ok"
        logs = None
        if state:
            # reported only - the worker never interacts with consent / CAPTCHA pages
            logs = [{"level": "warning", "message": f"{state} page detected; reported without interaction"}]
            log.warning("Job %s: %s page detected (not interacting)", run.job_id, state)
        return StepOutcome(f"HTTP {run.result.get('http_status')}, title: {info['title'][:120]}", run.result.get("http_status"), logs)

    def _screenshot(self, run: JobRun, spec: JobSpec, full_page: bool, quality: int) -> StepOutcome:
        if "screenshot" in run.screenshots:
            return StepOutcome("Screenshot already uploaded")
        if len(run.screenshots) >= MAX_SCREENSHOTS_PER_JOB:
            return StepOutcome("Screenshot limit reached")
        shot = self.browser.screenshot(spec.browser_session_id, self.local.screenshot_format, quality, full_page)
        payload = {
            "step": "screenshot",
            "image_base64": base64.b64encode(shot["data"]).decode("ascii"),
            "mime": shot["mime"],
            "width": shot["width"],
            "height": shot["height"],
            "url": shot["url"],
        }
        assert self.api is not None
        api = self.api
        resp = self._reliable(run, "screenshot", lambda: api.upload_screenshot(run.job_id, payload, retries=REPORT_RETRIES))
        run.screenshots["screenshot"] = str(resp.get("screenshot_id") or "")
        self._persist_job(run)
        return StepOutcome(f"Screenshot {shot['width']}x{shot['height']} {shot['mime']} ({len(shot['data']) // 1024} KB) uploaded")


def hostname() -> str:
    return socket.gethostname()


def dumps_compact(data: dict[str, Any]) -> str:
    return json.dumps(data, separators=(",", ":"), sort_keys=False)
