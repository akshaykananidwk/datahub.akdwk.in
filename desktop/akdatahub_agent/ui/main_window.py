"""Main window + system tray.

Shows ONLY: connection status, device name, agent version, worker status,
CPU/RAM usage, last heartbeat, current job (name + progress) and error
notifications. Business records are never displayed.
"""

from __future__ import annotations

import time
from datetime import datetime

from PySide6.QtCore import Qt, QTimer, Signal
from PySide6.QtGui import QAction, QCloseEvent, QPixmap
from PySide6.QtWidgets import (
    QApplication,
    QFrame,
    QScrollArea,
    QSizePolicy,
    QGridLayout,
    QHBoxLayout,
    QLabel,
    QListWidget,
    QListWidgetItem,
    QMainWindow,
    QMenu,
    QMessageBox,
    QProgressBar,
    QPushButton,
    QSystemTrayIcon,
    QVBoxLayout,
    QWidget,
)

from ..runtime import AgentRuntime
from ..status import StatusSnapshot, WorkerState
from ..sysinfo import collect_metrics
from ..updater_client import UpdateInfo
from ..version import APP_NAME, __version__
from .dialogs import PairingDialog, SettingsDialog, friendly_error
from .icon import app_icon, paint_icon
from .style import MUTED, STATE_COLORS
from .tasks import run_in_background

WORKER_LABELS = {
    WorkerState.IDLE: "Idle – waiting for jobs",
    WorkerState.BUSY: "Busy – processing",
    WorkerState.PAUSED: "Paused",
    WorkerState.ERROR: "Error – retrying",
    WorkerState.STOPPED: "Stopped",
}


class Card(QFrame):
    def __init__(self, title: str, parent: QWidget | None = None) -> None:
        super().__init__(parent)
        self.setObjectName("Card")
        # never compress a card below its content (text was clipped on Windows at 96 DPI)
        self.setSizePolicy(QSizePolicy.Policy.Preferred, QSizePolicy.Policy.Minimum)
        self.body = QVBoxLayout(self)
        self.body.setContentsMargins(16, 12, 16, 14)
        self.body.setSpacing(6)
        heading = QLabel(title.upper())
        heading.setObjectName("CardTitle")
        self.body.addWidget(heading)


class ValueCard(Card):
    def __init__(self, title: str, parent: QWidget | None = None) -> None:
        super().__init__(title, parent)
        row = QHBoxLayout()
        row.setSpacing(8)
        self.dot = QLabel("●")
        self.dot.setFixedWidth(14)
        self.dot.hide()
        self.value = QLabel("—")
        self.value.setObjectName("CardValue")
        self.value.setTextInteractionFlags(Qt.TextInteractionFlag.TextSelectableByMouse)
        row.addWidget(self.dot)
        row.addWidget(self.value, 1)
        self.body.addLayout(row)
        self.hint = QLabel("")
        self.hint.setObjectName("CardHint")
        self.body.addWidget(self.hint)

    def set(self, value: str, hint: str = "", color: str | None = None) -> None:
        self.value.setText(value)
        self.hint.setText(hint)
        self.hint.setVisible(bool(hint))
        if color:
            self.dot.setStyleSheet(f"color: {color}; font-size: 12pt;")
            self.dot.show()
        else:
            self.dot.hide()


class MainWindow(QMainWindow):
    exit_requested = Signal()

    def __init__(self, runtime: AgentRuntime, *, enable_tray: bool = True) -> None:
        super().__init__()
        self.runtime = runtime
        self._quitting = False
        self._error_key: tuple[int, float] = (0, time.time())
        self.setWindowTitle(APP_NAME)
        self.setWindowIcon(app_icon())
        self.setMinimumSize(720, 640)

        root = QWidget()
        layout = QVBoxLayout(root)
        layout.setContentsMargins(18, 18, 18, 12)
        layout.setSpacing(14)
        layout.addWidget(self._build_header())

        grid = QGridLayout()
        grid.setHorizontalSpacing(14)
        grid.setVerticalSpacing(14)
        self.connection_card = ValueCard("Connection Status")
        self.device_card = ValueCard("Device Name")
        self.version_card = ValueCard("Agent Version")
        self.worker_card = ValueCard("Worker Status")
        self.heartbeat_card = ValueCard("Last Heartbeat")
        self.resources_card = self._build_resources_card()
        grid.addWidget(self.connection_card, 0, 0)
        grid.addWidget(self.device_card, 0, 1)
        grid.addWidget(self.version_card, 0, 2)
        grid.addWidget(self.worker_card, 1, 0)
        grid.addWidget(self.resources_card, 1, 1)
        grid.addWidget(self.heartbeat_card, 1, 2)
        for col in range(3):
            grid.setColumnStretch(col, 1)
        layout.addLayout(grid)
        layout.addWidget(self._build_job_card())
        layout.addWidget(self._build_errors_card(), 1)
        layout.addLayout(self._build_buttons())
        # small screens scroll instead of squeezing the cards
        scroll = QScrollArea()
        scroll.setWidgetResizable(True)
        scroll.setFrameShape(QFrame.Shape.NoFrame)
        scroll.setWidget(root)
        self.setCentralWidget(scroll)
        self.version_card.set(__version__)

        self.tray: QSystemTrayIcon | None = None
        if enable_tray and QSystemTrayIcon.isSystemTrayAvailable():
            self._build_tray()

        self.exit_requested.connect(self.quit_app, Qt.ConnectionType.QueuedConnection)
        runtime.on_exit_request = self.exit_requested.emit

        self.timer = QTimer(self)
        self.timer.timeout.connect(self.refresh)
        self.timer.start(1000)
        self.metrics_timer = QTimer(self)
        self.metrics_timer.timeout.connect(self._sample_metrics)
        self.metrics_timer.start(2000)
        self._sample_metrics()
        self.refresh()

    # -------------------------------------------------------------- building

    def _build_header(self) -> QWidget:
        header = QFrame()
        header.setObjectName("Header")
        row = QHBoxLayout(header)
        row.setContentsMargins(18, 14, 18, 14)
        logo = QLabel()
        logo.setPixmap(QPixmap.fromImage(paint_icon(44)))
        titles = QVBoxLayout()
        titles.setSpacing(0)
        title = QLabel(APP_NAME)
        title.setObjectName("AppTitle")
        subtitle = QLabel("Secure background worker for datahub.akdwk.in")
        subtitle.setObjectName("AppSubtitle")
        titles.addWidget(title)
        titles.addWidget(subtitle)
        self.header_pill = QLabel("")
        self.header_pill.setObjectName("Pill")
        row.addWidget(logo)
        row.addSpacing(8)
        row.addLayout(titles, 1)
        row.addWidget(self.header_pill, 0, Qt.AlignmentFlag.AlignVCenter)
        return header

    def _build_resources_card(self) -> Card:
        card = Card("CPU / RAM Usage")
        self.cpu_bar = QProgressBar()
        self.cpu_bar.setRange(0, 100)
        self.cpu_bar.setFormat("CPU %p%")
        self.ram_bar = QProgressBar()
        self.ram_bar.setRange(0, 100)
        self.ram_bar.setFormat("RAM %p%")
        self.ram_hint = QLabel("")
        self.ram_hint.setObjectName("CardHint")
        card.body.addWidget(self.cpu_bar)
        card.body.addWidget(self.ram_bar)
        card.body.addWidget(self.ram_hint)
        return card

    def _build_job_card(self) -> Card:
        card = Card("Current Job")
        top = QHBoxLayout()
        self.job_name = QLabel("No active job")
        self.job_name.setObjectName("CardValue")
        self.job_state = QLabel("")
        self.job_state.setObjectName("CardHint")
        top.addWidget(self.job_name, 1)
        top.addWidget(self.job_state)
        self.job_bar = QProgressBar()
        self.job_bar.setRange(0, 1000)
        self.job_bar.setValue(0)
        self.job_bar.setTextVisible(False)
        self.job_counts = QLabel("")
        self.job_counts.setObjectName("CardHint")
        card.body.addLayout(top)
        card.body.addWidget(self.job_bar)
        card.body.addWidget(self.job_counts)
        return card

    def _build_errors_card(self) -> Card:
        card = Card("Error Notifications")
        self.error_list = QListWidget()
        self.error_list.setMinimumHeight(110)
        self.error_list.setSelectionMode(QListWidget.SelectionMode.NoSelection)
        clear = QPushButton("Clear")
        clear.clicked.connect(self._clear_errors)
        row = QHBoxLayout()
        row.addStretch(1)
        row.addWidget(clear)
        card.body.addWidget(self.error_list, 1)
        card.body.addLayout(row)
        return card

    def _build_buttons(self) -> QHBoxLayout:
        self.pair_btn = QPushButton("Pair device")
        self.pair_btn.setObjectName("Primary")
        self.pair_btn.clicked.connect(self._pair_or_unpair)
        self.pause_btn = QPushButton("Pause worker")
        self.pause_btn.clicked.connect(self._toggle_pause)
        self.update_btn = QPushButton("Check for updates")
        self.update_btn.clicked.connect(self._check_updates)
        self.settings_btn = QPushButton("Settings")
        self.settings_btn.clicked.connect(self._open_settings)
        self.status_line = QLabel("")
        self.status_line.setStyleSheet(f"color: {MUTED};")
        row = QHBoxLayout()
        row.addWidget(self.pair_btn)
        row.addWidget(self.pause_btn)
        row.addWidget(self.update_btn)
        row.addWidget(self.settings_btn)
        row.addStretch(1)
        row.addWidget(self.status_line)
        return row

    def _build_tray(self) -> None:
        self.tray = QSystemTrayIcon(app_icon(), self)
        self.tray.setToolTip(APP_NAME)
        menu = QMenu()
        self.tray_show = QAction("Show", self, triggered=self.show_normal)
        self.tray_pause = QAction("Pause", self, triggered=self.runtime.pause_worker)
        self.tray_resume = QAction("Resume", self, triggered=self.runtime.resume_worker)
        self.tray_quit = QAction("Quit", self, triggered=self.quit_app)
        for action in (self.tray_show, self.tray_pause, self.tray_resume):
            menu.addAction(action)
        menu.addSeparator()
        menu.addAction(self.tray_quit)
        self.tray.setContextMenu(menu)
        self._tray_menu = menu
        self.tray.activated.connect(self._tray_activated)
        self.tray.show()

    # -------------------------------------------------------------- refresh

    def _sample_metrics(self) -> None:
        m = collect_metrics()
        self.cpu_bar.setValue(int(round(m.cpu_percent)))
        self.ram_bar.setValue(int(round(m.ram_percent)))
        self.ram_hint.setText(f"{m.ram_used_mb:,} MB in use")

    def refresh(self) -> None:
        snap = self.runtime.status.snapshot()
        self._render(snap)

    def _render(self, snap: StatusSnapshot) -> None:
        conn_color = STATE_COLORS.get(snap.connection, MUTED)
        self.connection_card.set(snap.connection, self.runtime.config.server_url, conn_color)
        self.header_pill.setText(snap.connection)
        self.header_pill.setStyleSheet(f"background: {conn_color};")
        self.device_card.set(snap.device_name or self.runtime.config.device_name, "")
        self.worker_card.set(WORKER_LABELS.get(snap.worker, snap.worker), "", STATE_COLORS.get(snap.worker))

        if snap.last_heartbeat:
            ago = int(time.time() - snap.last_heartbeat)
            when = datetime.fromtimestamp(snap.last_heartbeat).strftime("%H:%M:%S")
            self.heartbeat_card.set(when, f"{ago} s ago")
        else:
            self.heartbeat_card.set("Never", "")

        if snap.job_id is not None:
            self.job_name.setText(snap.job_name or f"Job {snap.job_id}")
            self.job_state.setText(snap.job_state.capitalize())
            self.job_bar.setValue(int(snap.job_progress * 1000))
            if snap.job_total:
                self.job_counts.setText(f"{snap.job_processed:,} of {snap.job_total:,} processed ({snap.job_progress:.0%})")
            else:
                self.job_counts.setText(f"{snap.job_processed:,} processed")
        else:
            self.job_name.setText("No active job")
            self.job_state.setText("")
            self.job_bar.setValue(0)
            self.job_counts.setText("")

        error_key = (len(snap.errors), snap.errors[0].timestamp if snap.errors else 0.0)
        if error_key != self._error_key:
            self.error_list.clear()
            for entry in snap.errors:
                stamp = datetime.fromtimestamp(entry.timestamp).strftime("%d %b %H:%M:%S")
                QListWidgetItem(f"{stamp}   {entry.message}", self.error_list)
            if snap.errors and snap.errors[0].timestamp > self._error_key[1]:
                self._notify(snap.errors[0].message)
            self._error_key = error_key

        paired = self.runtime.is_paired
        self.pair_btn.setText("Unpair (Disconnect)" if paired else "Pair device")
        self.pair_btn.setObjectName("Danger" if paired else "Primary")
        self.pair_btn.style().unpolish(self.pair_btn)
        self.pair_btn.style().polish(self.pair_btn)
        paused = self.runtime.worker_paused
        self.pause_btn.setText("Resume worker" if paused else "Pause worker")
        self.pause_btn.setEnabled(paired and self.runtime.is_running)
        self.update_btn.setEnabled(paired)
        if self.tray is not None:
            self.tray_pause.setEnabled(paired and not paused)
            self.tray_resume.setEnabled(paired and paused)
            self.tray.setToolTip(f"{APP_NAME}\n{snap.connection} · {snap.worker}")
        if snap.update_message:
            self.status_line.setText(snap.update_message)

    def _notify(self, message: str) -> None:
        if self.tray is not None and not self.isVisible():
            self.tray.showMessage(APP_NAME, message, QSystemTrayIcon.MessageIcon.Warning, 8000)

    # -------------------------------------------------------------- actions

    def _clear_errors(self) -> None:
        self.runtime.status.clear_errors()
        self.refresh()

    def _pair_or_unpair(self) -> None:
        if self.runtime.is_paired:
            answer = QMessageBox.question(
                self,
                "Unpair device",
                "Disconnect this device? The stored credentials are deleted and the device "
                "must be paired again with a new code.",
            )
            if answer != QMessageBox.StandardButton.Yes:
                return
            self.pair_btn.setEnabled(False)
            run_in_background(self.runtime.unpair, self._after_unpair)
        else:
            self.open_pairing()

    def _after_unpair(self, _result: object, error: BaseException | None) -> None:
        self.pair_btn.setEnabled(True)
        if error is not None:
            QMessageBox.warning(self, "Unpair", friendly_error(error))
        self.refresh()

    def open_pairing(self) -> None:
        dialog = PairingDialog(self.runtime, self)
        if dialog.exec():
            self.status_line.setText("Device paired")
        self.refresh()

    def _toggle_pause(self) -> None:
        if self.runtime.worker_paused:
            self.runtime.resume_worker()
        else:
            self.runtime.pause_worker()
        self.refresh()

    def _open_settings(self) -> None:
        SettingsDialog(self.runtime, self).exec()
        self.refresh()

    def _check_updates(self) -> None:
        self.update_btn.setEnabled(False)
        self.status_line.setText("Checking for updates…")
        run_in_background(self.runtime.check_for_update, self._update_checked)

    def _update_checked(self, info: UpdateInfo | None, error: BaseException | None) -> None:
        self.update_btn.setEnabled(True)
        if error is not None:
            self.status_line.setText("Update check failed")
            QMessageBox.warning(self, "Check for updates", friendly_error(error))
            return
        if info is None:
            self.status_line.setText("Agent is up to date")
            QMessageBox.information(self, "Check for updates", f"You are running the latest version ({__version__}).")
            return
        notes = f"\n\n{info.notes}" if info.notes else ""
        answer = QMessageBox.question(
            self,
            "Update available",
            f"Version {info.version} is available (installed: {__version__}).{notes}\n\n"
            "Install now? The agent restarts automatically.",
        )
        if answer == QMessageBox.StandardButton.Yes:
            self.update_btn.setEnabled(False)
            run_in_background(lambda: self.runtime.apply_update(info), self._update_applied)

    def _update_applied(self, _result: object, error: BaseException | None) -> None:
        self.update_btn.setEnabled(True)
        if error is not None:
            QMessageBox.critical(self, "Update failed", friendly_error(error))

    # ---------------------------------------------------------- window/tray

    def show_normal(self) -> None:
        self.showNormal()
        self.raise_()
        self.activateWindow()

    def _tray_activated(self, reason: QSystemTrayIcon.ActivationReason) -> None:
        if reason in (QSystemTrayIcon.ActivationReason.Trigger, QSystemTrayIcon.ActivationReason.DoubleClick):
            self.show_normal()

    def closeEvent(self, event: QCloseEvent) -> None:  # noqa: N802 (Qt API)
        if not self._quitting and self.tray is not None and self.runtime.config.minimize_to_tray:
            event.ignore()
            self.hide()
            self.tray.showMessage(APP_NAME, "Still running in the background.", QSystemTrayIcon.MessageIcon.Information, 3000)
            return
        self._quitting = True
        event.accept()
        self.quit_app()

    def quit_app(self) -> None:
        self._quitting = True
        self.timer.stop()
        self.metrics_timer.stop()
        self.status_line.setText("Stopping…")
        self.runtime.stop()
        if self.tray is not None:
            self.tray.hide()
        app = QApplication.instance()
        if app is not None:
            app.quit()


__all__ = ["MainWindow"]
