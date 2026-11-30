"""Background job worker: claim -> lease batch -> process -> submit -> loop.

State handling (AGENT_PROTOCOL.md section 5):

* ``paused`` batch status: wait (poll every ``paused_poll`` s, default 10)
  while keeping the job claimed.
* ``cancelled``: stop the job and become idle.
* ``completed``: call ``/complete`` and become idle.
* API errors: retried ``max_job_errors`` times, then the job is reported via
  ``/log`` + ``/fail``.
* Network outages never fail a job - the worker waits and resumes; if the
  server released the job in the meantime (404/409) it is simply dropped.

Local controls: :meth:`pause`, :meth:`resume`, :meth:`restart`, :meth:`stop`.
Business records only ever live in local variables of one loop iteration.
"""

from __future__ import annotations

import logging
import threading
import time
from collections.abc import Callable
from typing import Any

from .api_client import ApiClient, ApiError, AuthError, NetworkError, OperationCancelled, RateLimitedError, ServerError
from .processor import process_batch
from .status import AgentStatus, WorkerState

log = logging.getLogger(__name__)

JOB_GONE_STATUSES = frozenset({404, 409, 410})


class _JobInterrupted(Exception):
    """Internal: abandon the current job (stop/restart requested)."""


class Worker:
    def __init__(
        self,
        client: ApiClient,
        status: AgentStatus,
        *,
        idle_poll: float = 15.0,
        paused_poll: float = 10.0,
        empty_batch_poll: float = 5.0,
        max_job_errors: int = 3,
        error_retry_delay: float = 5.0,
        network_retry_delay: float = 15.0,
        on_auth_lost: Callable[[AuthError], None] | None = None,
    ) -> None:
        self.client = client
        self.status = status
        self.idle_poll = idle_poll
        self.paused_poll = paused_poll
        self.empty_batch_poll = empty_batch_poll
        self.max_job_errors = max_job_errors
        self.error_retry_delay = error_retry_delay
        self.network_retry_delay = network_retry_delay
        self.on_auth_lost = on_auth_lost

        self._lock = threading.Lock()
        self._wake = threading.Event()
        self._stop = threading.Event()
        self._paused = False
        self._restart = False
        self._thread: threading.Thread | None = None
        self._current_job_id: Any = None

    # ----------------------------------------------------------- controls

    def start(self) -> None:
        with self._lock:
            if self._thread and self._thread.is_alive():
                return
            self._stop.clear()
            self._restart = False
            self._thread = threading.Thread(target=self._run_safe, name="akdh-worker", daemon=True)
            self._thread.start()

    def stop(self, timeout: float | None = 10.0) -> None:
        self._stop.set()
        self._wake.set()
        thread = self._thread
        if thread and thread.is_alive() and thread is not threading.current_thread():
            thread.join(timeout)

    def pause(self) -> None:
        with self._lock:
            self._paused = True
        self._wake.set()
        log.info("Worker pause requested")

    def resume(self) -> None:
        with self._lock:
            self._paused = False
        self._wake.set()
        log.info("Worker resumed")

    def restart(self) -> None:
        """Abandon in-memory state of the current job and start the loop afresh."""
        log.info("Worker restart requested")
        with self._lock:
            alive = bool(self._thread and self._thread.is_alive())
            self._restart = alive
            self._paused = False
        self._wake.set()
        if not alive:
            self.start()

    @property
    def paused(self) -> bool:
        with self._lock:
            return self._paused

    @property
    def is_running(self) -> bool:
        return bool(self._thread and self._thread.is_alive())

    @property
    def current_job_id(self) -> Any:
        return self._current_job_id

    def join(self, timeout: float | None = None) -> None:
        if self._thread:
            self._thread.join(timeout)

    # ------------------------------------------------------------ helpers

    def _wait(self, seconds: float) -> None:
        self._wake.wait(max(0.0, seconds))
        self._wake.clear()

    def _check_interrupt(self) -> None:
        if self._stop.is_set():
            raise _JobInterrupted()
        with self._lock:
            if self._restart:
                raise _JobInterrupted()

    def _set_worker(self, state: str) -> None:
        self.status.update(worker=state)

    # --------------------------------------------------------------- loop

    def _run_safe(self) -> None:
        try:
            self._run()
        except Exception as exc:  # pragma: no cover - last line of defence
            log.exception("Worker crashed")
            self.status.add_error(f"Worker crashed: {type(exc).__name__}")
            self._set_worker(WorkerState.ERROR)
            return
        self._current_job_id = None
        self.status.clear_job()
        self._set_worker(WorkerState.STOPPED)

    def _run(self) -> None:
        log.info("Worker started")
        while not self._stop.is_set():
            with self._lock:
                if self._restart:
                    self._restart = False
                    log.info("Worker restarted")
                paused = self._paused
            self._current_job_id = None
            self.status.clear_job()
            if paused:
                self._set_worker(WorkerState.PAUSED)
                self._wait(self.paused_poll)
                continue
            self._set_worker(WorkerState.IDLE)
            try:
                job = self.client.claim_job()
            except OperationCancelled:
                return
            except AuthError as exc:
                self._auth_lost(exc)
                return
            except (NetworkError, ServerError, RateLimitedError) as exc:
                log.warning("Cannot claim job: %s", exc.code)
                self._set_worker(WorkerState.ERROR)
                self._wait(self.network_retry_delay)
                continue
            except ApiError as exc:
                log.warning("Claim rejected: %s", exc.code)
                self.status.add_error(f"Job claim failed: {exc.message or exc.code}")
                self._set_worker(WorkerState.ERROR)
                self._wait(self.error_retry_delay)
                continue
            if not job:
                self._wait(self.idle_poll)
                continue
            try:
                self._run_job(job)
            except _JobInterrupted:
                log.info("Job %s interrupted locally", job.get("id"))
            except OperationCancelled:
                return
            except AuthError as exc:
                self._auth_lost(exc)
                return
        log.info("Worker stopped")

    def _auth_lost(self, exc: AuthError) -> None:
        log.error("Worker stopping: authentication lost (%s)", exc.code)
        self._current_job_id = None
        self.status.clear_job()
        self._set_worker(WorkerState.STOPPED)
        self._stop.set()
        if self.on_auth_lost:
            self.on_auth_lost(exc)

    def _run_job(self, job: dict[str, Any]) -> None:
        job_id = job.get("id")
        if job_id is None:
            log.error("Claimed job without id; ignoring")
            return
        name = str(job.get("name") or f"Job {job_id}")
        total = _int(job.get("total"))
        self._current_job_id = job_id
        self.status.update(
            job_id=job_id, job_name=name, job_state="running", job_processed=0, job_total=total, worker=WorkerState.BUSY
        )
        log.info("Claimed job %s (mode=%s, provider=%s, total=%d)", job_id, job.get("mode"), job.get("provider"), total)
        self._safe_job_log(job_id, "info", "Job picked up by desktop agent")

        errors = 0
        while True:
            self._check_interrupt()
            if self.paused:
                self.status.update(worker=WorkerState.PAUSED, job_state="paused (local)")
                self._wait(self.paused_poll)
                continue
            try:
                done = self._step(job_id)
                errors = 0
                if done:
                    return
            except (_JobInterrupted, OperationCancelled, AuthError):
                raise
            except (NetworkError, ServerError, RateLimitedError) as exc:
                # transient: keep the job, the server holds the lock for 5 min
                log.warning("Job %s: server unreachable (%s); will retry", job_id, exc.code)
                self.status.update(worker=WorkerState.ERROR, job_state="waiting for connection")
                self._wait(self.network_retry_delay)
            except ApiError as exc:
                if exc.http_status in JOB_GONE_STATUSES:
                    log.warning("Job %s no longer available (%s); dropping", job_id, exc.code)
                    self.status.add_error(f"Job '{name}' was released by the server ({exc.code})")
                    return
                errors += 1
                log.warning("Job %s error %d/%d: %s", job_id, errors, self.max_job_errors, exc.code)
                if errors >= self.max_job_errors:
                    self._fail_job(job_id, name, f"{exc.code}: {exc.message}".strip(": "))
                    return
                self.status.update(worker=WorkerState.ERROR)
                self._wait(self.error_retry_delay)
            except Exception as exc:
                errors += 1
                log.exception("Job %s processing error %d/%d", job_id, errors, self.max_job_errors)
                if errors >= self.max_job_errors:
                    self._fail_job(job_id, name, f"agent_error: {type(exc).__name__}")
                    return
                self._wait(self.error_retry_delay)

    def _step(self, job_id: Any) -> bool:
        """One lease/process/submit cycle. Returns True when the job is over."""
        batch = self.client.lease_batch(job_id)
        state = str(batch.get("status") or "")
        if state == "paused":
            self.status.update(worker=WorkerState.BUSY, job_state="paused")
            self._wait(self.paused_poll)
            return False
        if state == "cancelled":
            log.info("Job %s cancelled by server", job_id)
            self.status.update(job_state="cancelled")
            return True
        if state == "completed":
            self.client.complete_job(job_id)
            log.info("Job %s completed", job_id)
            self.status.update(job_state="completed")
            return True
        if state != "running":
            raise ApiError("bad_response", f"Unknown batch status '{state[:20]}'")

        items = batch.get("items") or []
        batch_id = batch.get("batch_id")
        self.status.update(worker=WorkerState.BUSY, job_state="running")
        if not items or not batch_id:
            self._wait(self.empty_batch_poll)
            return False

        started = time.monotonic()
        outcome = process_batch(items if isinstance(items, list) else [])
        del items, batch  # drop raw records as early as possible
        duration_ms = int((time.monotonic() - started) * 1000)
        payload = {
            "batch_id": batch_id,
            "results": outcome.results,
            "failed": outcome.failed,
            "duration_ms": duration_ms,
        }
        n_ok, n_failed = len(outcome.results), len(outcome.failed)
        del outcome
        resp = self.client.submit_results(job_id, payload)
        del payload
        processed = _int(resp.get("processed"))
        total = _int(resp.get("total")) or self.status.snapshot().job_total
        self.status.update(job_processed=processed, job_total=total)
        log.info(
            "Job %s batch submitted: ok=%d failed=%d accepted=%s duplicates=%s progress=%d/%d",
            job_id, n_ok, n_failed, resp.get("accepted"), resp.get("duplicates"), processed, total,
        )
        job_status = str(resp.get("job_status") or "running")
        if job_status in ("cancelled", "failed"):
            log.info("Job %s is now %s on the server", job_id, job_status)
            self.status.update(job_state=job_status)
            return True
        return False

    def _fail_job(self, job_id: Any, name: str, message: str) -> None:
        self.status.add_error(f"Job '{name}' failed: {message}")
        self._set_worker(WorkerState.ERROR)
        self._safe_job_log(job_id, "error", message)
        try:
            self.client.fail_job(job_id, message)
            log.error("Job %s reported as failed", job_id)
        except (OperationCancelled, AuthError):
            raise
        except ApiError as exc:
            log.error("Could not report failure of job %s: %s", job_id, exc.code)
        self._wait(self.error_retry_delay)

    def _safe_job_log(self, job_id: Any, level: str, message: str) -> None:
        try:
            self.client.job_log(job_id, level, message)
        except (OperationCancelled, AuthError):
            raise
        except ApiError as exc:
            log.debug("Job log not delivered: %s", exc.code)


def _int(value: Any) -> int:
    try:
        return max(0, int(value))
    except (TypeError, ValueError):
        return 0
