"""Run blocking agent calls off the GUI thread and deliver results back
on it via a queued Qt signal."""

from __future__ import annotations

import logging
import threading
from collections.abc import Callable
from typing import Any

from PySide6.QtCore import QObject, Signal

log = logging.getLogger(__name__)


class BackgroundTask(QObject):
    finished = Signal(object, object)  # (result, exception or None)

    _active: set["BackgroundTask"] = set()

    def __init__(self, fn: Callable[[], Any], on_done: Callable[[Any, BaseException | None], None] | None = None) -> None:
        super().__init__()
        self._fn = fn
        if on_done is not None:
            self.finished.connect(on_done)
        self.finished.connect(self._cleanup)

    def start(self) -> "BackgroundTask":
        BackgroundTask._active.add(self)
        threading.Thread(target=self._run, name="akdh-ui-task", daemon=True).start()
        return self

    def _run(self) -> None:
        try:
            result = self._fn()
        except BaseException as exc:  # delivered to the UI, which shows it
            log.info("Background task failed: %s", type(exc).__name__)
            self.finished.emit(None, exc)
            return
        self.finished.emit(result, None)

    def _cleanup(self, *_: object) -> None:
        BackgroundTask._active.discard(self)


def run_in_background(
    fn: Callable[[], Any], on_done: Callable[[Any, BaseException | None], None] | None = None
) -> BackgroundTask:
    return BackgroundTask(fn, on_done).start()
