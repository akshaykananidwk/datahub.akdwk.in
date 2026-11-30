"""Thread-safe status shared between the worker/heartbeat threads and the UI.

The UI never receives business records - only connection state, job name,
progress counters and error text.
"""

from __future__ import annotations

import threading
import time
from collections import deque
from dataclasses import dataclass, field, replace
from typing import Any


class ConnectionState:
    NOT_PAIRED = "Not paired"
    CONNECTING = "Connecting"
    CONNECTED = "Connected"
    RECONNECTING = "Reconnecting"
    REPAIR_REQUIRED = "Re-pair required"
    STOPPED = "Stopped"


class WorkerState:
    """Values match the heartbeat ``worker_status`` enum."""

    IDLE = "idle"
    BUSY = "busy"
    PAUSED = "paused"
    ERROR = "error"
    STOPPED = "stopped"


@dataclass(frozen=True)
class ErrorEntry:
    timestamp: float
    message: str


@dataclass(frozen=True)
class StatusSnapshot:
    connection: str = ConnectionState.NOT_PAIRED
    device_name: str = ""
    device_id: str = ""
    worker: str = WorkerState.STOPPED
    job_id: Any = None
    job_name: str = ""
    job_state: str = ""
    job_processed: int = 0
    job_total: int = 0
    cpu_percent: float = 0.0
    ram_percent: float = 0.0
    ram_used_mb: int = 0
    last_heartbeat: float | None = None
    last_error: str | None = None
    update_message: str = ""
    errors: tuple[ErrorEntry, ...] = field(default_factory=tuple)

    @property
    def job_progress(self) -> float:
        if self.job_total <= 0:
            return 0.0
        return max(0.0, min(1.0, self.job_processed / self.job_total))


class AgentStatus:
    MAX_ERRORS = 50

    def __init__(self) -> None:
        self._lock = threading.Lock()
        self._snap = StatusSnapshot()
        self._errors: deque[ErrorEntry] = deque(maxlen=self.MAX_ERRORS)
        self._version = 0

    def update(self, **changes: Any) -> None:
        with self._lock:
            self._snap = replace(self._snap, **changes)
            self._version += 1

    def clear_job(self) -> None:
        self.update(job_id=None, job_name="", job_state="", job_processed=0, job_total=0)

    def add_error(self, message: str) -> None:
        entry = ErrorEntry(time.time(), message[:500])
        with self._lock:
            self._errors.appendleft(entry)
            self._snap = replace(self._snap, last_error=entry.message)
            self._version += 1

    def clear_errors(self) -> None:
        with self._lock:
            self._errors.clear()
            self._snap = replace(self._snap, last_error=None)
            self._version += 1

    def clear_last_error(self) -> None:
        with self._lock:
            self._snap = replace(self._snap, last_error=None)
            self._version += 1

    def snapshot(self) -> StatusSnapshot:
        with self._lock:
            return replace(self._snap, errors=tuple(self._errors))

    @property
    def version(self) -> int:
        with self._lock:
            return self._version
