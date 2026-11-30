"""GUI entry point."""

from __future__ import annotations

import logging
import sys

from PySide6.QtCore import QTimer
from PySide6.QtWidgets import QApplication, QSystemTrayIcon

from ..runtime import AgentRuntime
from ..version import APP_NAME, PUBLISHER
from .icon import app_icon
from .main_window import MainWindow
from .style import QSS

log = logging.getLogger(__name__)


def create_app(argv: list[str] | None = None) -> QApplication:
    app = QApplication.instance() or QApplication(argv if argv is not None else sys.argv)
    app.setApplicationName(APP_NAME)
    app.setOrganizationName(PUBLISHER)
    app.setWindowIcon(app_icon())
    app.setStyle("Fusion")
    app.setStyleSheet(QSS)
    return app  # type: ignore[return-value]


def run_gui(runtime: AgentRuntime, start_minimized: bool = False) -> int:
    app = create_app()
    tray_ok = QSystemTrayIcon.isSystemTrayAvailable()
    app.setQuitOnLastWindowClosed(not tray_ok)
    window = MainWindow(runtime, enable_tray=tray_ok)
    runtime.sync_startup_setting()
    started = runtime.start()

    minimized = (start_minimized or runtime.config.start_minimized) and tray_ok and started
    if not minimized:
        window.show()
    if not started:
        QTimer.singleShot(300, window.open_pairing)
    try:
        return app.exec()
    finally:
        runtime.stop()
