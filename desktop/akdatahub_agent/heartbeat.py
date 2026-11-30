"""Heartbeat thread: reports health, executes server commands, acks them,
and keeps reconnecting (exponential backoff) while the server is unreachable."""

from __future__ import annotations

import logging
import threading
import time
from collections import OrderedDict
from collections.abc import Callable
from dataclasses import dataclass
from typing import Any

from .api_client import ApiClient, ApiError, AuthError, NetworkError, OperationCancelled, RateLimitedError, ServerError
from .config import clamp_heartbeat
from .status import AgentStatus, ConnectionState
from .sysinfo import Metrics, collect_metrics
from .version import __version__

log = logging.getLogger(__name__)

KNOWN_COMMANDS = frozenset({"restart_worker", "pause_worker", "resume_worker", "disconnect", "check_update"})


@dataclass
class CommandResult:
    status: str  # "done" | "failed"
    message: str | None = None
    after_ack: Callable[[], None] | None = None


CommandHandler = Callable[[str, dict[str, Any]], CommandResult]
WorkerInfo = Callable[[], tuple[str, Any]]  # -> (worker_status, current_job_id)


class Heartbeat:
    def __init__(
        self,
        client: ApiClient,
        status: AgentStatus,
        *,
        interval: int = 30,
        worker_info: WorkerInfo,
        command_handler: CommandHandler,
        metrics: Callable[[], Metrics] = collect_metrics,
        reconnect_min: float = 5.0,
        reconnect_max: float = 60.0,
        on_auth_lost: Callable[[AuthError], None] | None = None,
        on_interval_change: Callable[[int], None] | None = None,
    ) -> None:
        self.client = client
        self.status = status
        self.interval = clamp_heartbeat(interval)
        self.worker_info = worker_info
        self.command_handler = command_handler
        self.metrics = metrics
        self.reconnect_min = reconnect_min
        self.reconnect_max = reconnect_max
        self.on_auth_lost = on_auth_lost
        self.on_interval_change = on_interval_change
        self.started_at = time.monotonic()
        self.beats = 0

        self._stop = threading.Event()
        self._wake = threading.Event()
        self._thread: threading.Thread | None = None
        self._done: OrderedDict[str, CommandResult] = OrderedDict()  # command id -> result
        self._pending_acks: OrderedDict[str, CommandResult] = OrderedDict()

    # ------------------------------------------------------------ control

    def start(self) -> None:
        if self._thread and self._thread.is_alive():
            return
        self._stop.clear()
        self._thread = threading.Thread(target=self._run, name="akdh-heartbeat", daemon=True)
        self._thread.start()

    def stop(self, timeout: float | None = 10.0) -> None:
        self._stop.set()
        self._wake.set()
        thread = self._thread
        if thread and thread.is_alive() and thread is not threading.current_thread():
            thread.join(timeout)

    def poke(self) -> None:
        """Send the next heartbeat immediately."""
        self._wake.set()

    @property
    def is_running(self) -> bool:
        return bool(self._thread and self._thread.is_alive())

    def _wait(self, seconds: float) -> None:
        self._wake.wait(max(0.0, seconds))
        self._wake.clear()

    # --------------------------------------------------------------- loop

    def build_payload(self) -> dict[str, Any]:
        m = self.metrics()
        worker_status, job_id = self.worker_info()
        snap = self.status.snapshot()
        self.status.update(cpu_percent=m.cpu_percent, ram_percent=m.ram_percent, ram_used_mb=m.ram_used_mb)
        return {
            "agent_version": __version__,
            "worker_status": worker_status,
            "cpu_percent": m.cpu_percent,
            "ram_percent": m.ram_percent,
            "ram_used_mb": m.ram_used_mb,
            "current_job_id": job_id,
            "uptime_seconds": int(time.monotonic() - self.started_at),
            "last_error": snap.last_error,
        }

    def beat_once(self) -> dict[str, Any]:
        self._flush_pending_acks()
        payload = self.build_payload()
        resp = self.client.heartbeat(payload)
        self.beats += 1
        if payload["last_error"] is not None and self.status.snapshot().last_error == payload["last_error"]:
            self.status.clear_last_error()  # delivered once; the UI keeps its notification list
        changes: dict[str, Any] = {"connection": ConnectionState.CONNECTED, "last_heartbeat": time.time()}
        if resp.get("device_name"):
            changes["device_name"] = str(resp["device_name"])
        self.status.update(**changes)
        next_seconds = resp.get("next_heartbeat_seconds")
        if next_seconds is not None:
            new_interval = clamp_heartbeat(next_seconds)
            if new_interval != self.interval:
                self.interval = new_interval
                if self.on_interval_change:
                    self.on_interval_change(new_interval)
        commands = resp.get("commands") or []
        if isinstance(commands, list):
            for cmd in commands:
                if isinstance(cmd, dict):
                    self._execute(cmd)
        return resp

    def _run(self) -> None:
        log.info("Heartbeat started (interval %ss)", self.interval)
        backoff = self.reconnect_min
        while not self._stop.is_set():
            try:
                self.beat_once()
                backoff = self.reconnect_min
                self._wait(self.interval)
            except OperationCancelled:
                break
            except AuthError as exc:
                log.error("Heartbeat stopping: authentication lost (%s)", exc.code)
                self.status.update(connection=ConnectionState.REPAIR_REQUIRED)
                if self.on_auth_lost:
                    self.on_auth_lost(exc)
                break
            except (NetworkError, ServerError, RateLimitedError) as exc:
                log.warning("Server unreachable (%s); reconnecting in %.0fs", exc.code, backoff)
                self.status.update(connection=ConnectionState.RECONNECTING)
                self._wait(backoff)
                backoff = min(self.reconnect_max, backoff * 2)
            except ApiError as exc:
                log.warning("Heartbeat rejected: %s", exc.code)
                self.status.add_error(f"Heartbeat rejected: {exc.message or exc.code}")
                self._wait(self.interval)
            except Exception:  # pragma: no cover - keep the loop alive
                log.exception("Unexpected heartbeat failure")
                self._wait(self.interval)
        log.info("Heartbeat stopped")

    # ----------------------------------------------------------- commands

    def _execute(self, cmd: dict[str, Any]) -> None:
        cmd_id = str(cmd.get("id"))
        cmd_type = str(cmd.get("type") or "")
        if cmd_id in self._done:
            # already executed (e.g. our ack got lost) - just re-ack
            self._ack(cmd_id, self._done[cmd_id], run_after=False)
            return
        payload = cmd.get("payload") if isinstance(cmd.get("payload"), dict) else {}
        log.info("Executing command %s (%s)", cmd_id, cmd_type)
        if cmd_type not in KNOWN_COMMANDS:
            result = CommandResult("failed", f"Unsupported command '{cmd_type[:40]}'")
        else:
            try:
                result = self.command_handler(cmd_type, payload)
            except Exception as exc:
                log.exception("Command %s failed", cmd_type)
                result = CommandResult("failed", f"{type(exc).__name__}")
        self._done[cmd_id] = result
        while len(self._done) > 200:
            self._done.popitem(last=False)
        self._ack(cmd_id, result, run_after=True)

    def _ack(self, cmd_id: str, result: CommandResult, run_after: bool) -> None:
        try:
            self.client.ack_command(cmd_id, result.status, result.message)
            self._pending_acks.pop(cmd_id, None)
        except (NetworkError, ServerError, RateLimitedError):
            log.warning("Ack for command %s deferred (server unreachable)", cmd_id)
            self._pending_acks[cmd_id] = result
        except AuthError:
            raise
        except ApiError as exc:
            log.warning("Ack for command %s rejected: %s", cmd_id, exc.code)
        if run_after and result.after_ack is not None:
            try:
                result.after_ack()
            except Exception:
                log.exception("Post-ack action for command %s failed", cmd_id)

    def _flush_pending_acks(self) -> None:
        for cmd_id, result in list(self._pending_acks.items()):
            self._ack(cmd_id, result, run_after=False)
