"""Allowlisted remote commands (docs/VPS_PROTOCOL.md section 1).

Commands are dispatched by exact name to fixed Python methods. No command
ever runs a shell, takes a path or executes payload content. Anything not in
:data:`ALLOWED_COMMANDS` is acknowledged as ``failed``.
"""

from __future__ import annotations

import json
import logging
import time
from collections import deque
from typing import TYPE_CHECKING, Any

from . import EXIT_RESTART
from .api import ApiError, OperationCancelled
from .config import CredentialStoreError, atomic_write_json

if TYPE_CHECKING:
    from .worker import Worker

log = logging.getLogger(__name__)

ALLOWED_COMMANDS = (
    "start_worker",
    "stop_worker",
    "restart_worker",
    "restart_browser",
    "health_check",
    "update_browser",
    "update_worker",
    "disconnect",
)
# Desktop-protocol aliases the website may still send to any device.
ALIASES = {"pause_worker": "stop_worker", "resume_worker": "start_worker"}


class CommandHandler:
    def __init__(self, worker: Worker) -> None:
        self.worker = worker
        self._seen: deque[str] = deque(maxlen=200)
        self.history: list[dict[str, Any]] = []

    def execute(self, cmd: dict[str, Any]) -> tuple[str, str]:
        cid = cmd.get("id")
        ctype = str(cmd.get("type") or "")
        key = str(cid)
        if cid is not None and key in self._seen:
            return "done", "duplicate"  # already executed + acked; never run twice
        name = ALIASES.get(ctype, ctype)
        handler = getattr(self, f"cmd_{name}", None) if name in ALLOWED_COMMANDS else None
        post_ack = None
        if handler is None:
            status, message = "failed", f"unsupported command: {ctype[:40]}"
            log.warning("Rejected non-allowlisted command %r", ctype[:40])
        else:
            log.info("Executing command %s (%s)", name, cid)
            try:
                status, message, post_ack = handler()
            except Exception as exc:  # report, never crash the heartbeat
                log.exception("Command %s failed", name)
                status, message = "failed", f"{type(exc).__name__}: {str(exc)[:200]}"
        if cid is not None:
            self._seen.append(key)
            if self.worker.api is not None:
                try:
                    self.worker.api.ack_command(cid, status, message)
                except (ApiError, OperationCancelled) as exc:
                    log.warning("Could not ack command %s (%s)", cid, getattr(exc, "code", type(exc).__name__))
        self.history.append({"id": cid, "type": ctype, "status": status, "message": message, "at": time.time()})
        if post_ack is not None:
            post_ack()
        return status, message

    # ------------------------------------------------------------- commands
    # each returns (status, message, optional action to run after the ack)

    def cmd_start_worker(self) -> tuple[str, str, None]:
        self.worker.set_job_loop_enabled(True)
        return "done", "job loop started", None

    def cmd_stop_worker(self) -> tuple[str, str, None]:
        self.worker.set_job_loop_enabled(False)
        busy = self.worker.current is not None
        return "done", "job loop stopped" + (" after the current job" if busy else ""), None

    def cmd_restart_worker(self) -> tuple[str, str, Any]:
        # ack first; the process then exits with 75 so systemd / supervisor restarts it
        return "done", f"restarting (exit {EXIT_RESTART})", lambda: self.worker.request_exit(EXIT_RESTART)

    def cmd_restart_browser(self) -> tuple[str, str, None]:
        if self.worker.current is not None:
            self.worker.browser_restart_requested = True
            self.worker.wake.set()
            return "done", "browser restart scheduled after the current job", None
        self.worker.browser.restart()
        return "done", f"browser restarted ({self.worker.browser.browser_version})", None

    def cmd_health_check(self) -> tuple[str, str, None]:
        summary = self.worker.health_summary()
        text = json.dumps(summary, separators=(",", ":"))
        if len(text) > 500:
            summary.pop("err", None)
            text = json.dumps(summary, separators=(",", ":"))[:500]
        return ("done" if summary.get("ok") else "failed"), text, None

    def cmd_update_browser(self) -> tuple[str, str, None]:
        flag = self.worker.paths.update_browser_flag
        atomic_write_json(flag, {"requested_at": int(time.time()), "by": "server"}, mode=0o644)
        return "done", "browser update requested", None

    def cmd_update_worker(self) -> tuple[str, str, None]:
        ok, msg = self.worker.request_worker_update(force=True)
        return ("done" if ok else "failed"), msg, None

    def cmd_disconnect(self) -> tuple[str, str, Any]:
        def _after() -> None:
            w = self.worker
            w.disconnect_requested = True
            w.set_job_loop_enabled(True)  # a fresh pairing starts working immediately
            try:
                w.store.wipe()
            except CredentialStoreError:
                log.exception("Could not wipe credentials")
            w.session_stop.set()
            w.wake.set()
            if w.api is not None:
                w.api.stop_event.set()

        return "done", "disconnecting; credentials wiped", _after
