"""Pairing and settings dialogs."""

from __future__ import annotations

from PySide6.QtCore import Qt
from PySide6.QtWidgets import (
    QCheckBox,
    QDialog,
    QFormLayout,
    QHBoxLayout,
    QLabel,
    QLineEdit,
    QPushButton,
    QVBoxLayout,
    QWidget,
)

from .. import startup
from ..api_client import ApiError, normalize_pairing_code
from ..config import ConfigError, normalize_server_url
from ..runtime import AgentRuntime
from .tasks import run_in_background


def _label(text: str) -> QLabel:
    lbl = QLabel(text)
    lbl.setObjectName("FormLabel")
    return lbl


def friendly_error(exc: BaseException) -> str:
    if isinstance(exc, ApiError):
        known = {
            "network_error": "Cannot reach the server. Check the URL and your internet connection.",
            "invalid_pairing_code": "The pairing code is invalid or has expired.",
            "pairing_code_expired": "The pairing code has expired. Generate a new one on the website.",
            # codes returned by the AK DataHub server (web/app/Services/DeviceService.php)
            "invalid_code": "The pairing code is invalid or has already been used.",
            "code_expired": "The pairing code has expired. Generate a new one on the website.",
            "insecure_url": "The server URL must use https://.",
            "rate_limited": "Too many attempts. Please wait a moment and try again.",
        }
        return known.get(exc.code, exc.message or exc.code)
    return str(exc) or type(exc).__name__


class PairingDialog(QDialog):
    def __init__(self, runtime: AgentRuntime, parent: QWidget | None = None) -> None:
        super().__init__(parent)
        self.runtime = runtime
        self.setWindowTitle("Pair this device")
        self.setModal(True)
        self.setMinimumWidth(440)

        intro = QLabel(
            "On the AK DataHub website open <b>Desktop Agents → Generate Pairing Code</b> "
            "and enter the 8-character code below. Codes are valid for 10 minutes."
        )
        intro.setWordWrap(True)
        intro.setTextFormat(Qt.TextFormat.RichText)

        self.server_edit = QLineEdit(runtime.config.server_url)
        self.server_edit.setPlaceholderText("https://datahub.akdwk.in")
        self.code_edit = QLineEdit()
        self.code_edit.setPlaceholderText("XXXX-XXXX")
        self.code_edit.setMaxLength(9)
        self.code_edit.textEdited.connect(self._uppercase)
        self.name_edit = QLineEdit(runtime.config.device_name)
        self.name_edit.setMaxLength(100)

        form = QFormLayout()
        form.setSpacing(10)
        form.addRow(_label("Server URL"), self.server_edit)
        form.addRow(_label("Pairing code"), self.code_edit)
        form.addRow(_label("Device name"), self.name_edit)

        self.error_label = QLabel("")
        self.error_label.setObjectName("ErrorText")
        self.error_label.setWordWrap(True)

        self.cancel_btn = QPushButton("Cancel")
        self.cancel_btn.clicked.connect(self.reject)
        self.pair_btn = QPushButton("Pair device")
        self.pair_btn.setObjectName("Primary")
        self.pair_btn.setDefault(True)
        self.pair_btn.clicked.connect(self._submit)

        buttons = QHBoxLayout()
        buttons.addStretch(1)
        buttons.addWidget(self.cancel_btn)
        buttons.addWidget(self.pair_btn)

        layout = QVBoxLayout(self)
        layout.setContentsMargins(22, 22, 22, 18)
        layout.setSpacing(14)
        layout.addWidget(intro)
        layout.addLayout(form)
        layout.addWidget(self.error_label)
        layout.addLayout(buttons)
        self.code_edit.setFocus()

    def _uppercase(self, text: str) -> None:
        upper = text.upper()
        if upper != text:
            pos = self.code_edit.cursorPosition()
            self.code_edit.setText(upper)
            self.code_edit.setCursorPosition(pos)

    def _set_busy(self, busy: bool) -> None:
        for w in (self.server_edit, self.code_edit, self.name_edit, self.pair_btn, self.cancel_btn):
            w.setEnabled(not busy)
        self.pair_btn.setText("Pairing…" if busy else "Pair device")

    def _submit(self) -> None:
        self.error_label.setText("")
        try:
            server = normalize_server_url(self.server_edit.text())
            code = normalize_pairing_code(self.code_edit.text())
        except (ConfigError, ValueError) as exc:
            self.error_label.setText(str(exc))
            return
        name = self.name_edit.text().strip()
        if not name:
            self.error_label.setText("Device name is required")
            return
        self._set_busy(True)
        run_in_background(lambda: self.runtime.pair(code, server, name), self._done)

    def _done(self, _result: object, error: BaseException | None) -> None:
        self._set_busy(False)
        if error is not None:
            self.error_label.setText(friendly_error(error))
            return
        self.accept()


class SettingsDialog(QDialog):
    def __init__(self, runtime: AgentRuntime, parent: QWidget | None = None) -> None:
        super().__init__(parent)
        self.runtime = runtime
        cfg = runtime.config
        self.setWindowTitle("Settings")
        self.setModal(True)
        self.setMinimumWidth(440)

        self.server_edit = QLineEdit(cfg.server_url)
        paired = runtime.is_paired
        self.server_edit.setReadOnly(paired)
        if paired:
            self.server_edit.setToolTip("Unpair the device to change the server URL")

        self.startup_check = QCheckBox("Start with Windows")
        self.startup_check.setChecked(cfg.run_at_startup)
        if not startup.is_supported():
            self.startup_check.setEnabled(False)
            self.startup_check.setToolTip("Only available on Windows")
        self.minimized_check = QCheckBox("Start minimized to the system tray")
        self.minimized_check.setChecked(cfg.start_minimized)
        self.tray_check = QCheckBox("Closing the window keeps the agent running in the tray")
        self.tray_check.setChecked(cfg.minimize_to_tray)

        form = QFormLayout()
        form.setSpacing(10)
        form.addRow(_label("Server URL"), self.server_edit)

        self.error_label = QLabel("")
        self.error_label.setObjectName("ErrorText")
        self.error_label.setWordWrap(True)

        cancel = QPushButton("Cancel")
        cancel.clicked.connect(self.reject)
        save = QPushButton("Save")
        save.setObjectName("Primary")
        save.setDefault(True)
        save.clicked.connect(self._save)
        buttons = QHBoxLayout()
        buttons.addStretch(1)
        buttons.addWidget(cancel)
        buttons.addWidget(save)

        layout = QVBoxLayout(self)
        layout.setContentsMargins(22, 22, 22, 18)
        layout.setSpacing(12)
        layout.addLayout(form)
        layout.addWidget(self.startup_check)
        layout.addWidget(self.minimized_check)
        layout.addWidget(self.tray_check)
        layout.addWidget(self.error_label)
        layout.addLayout(buttons)

    def _save(self) -> None:
        try:
            self.runtime.apply_settings(
                server_url=None if self.server_edit.isReadOnly() else self.server_edit.text(),
                run_at_startup=self.startup_check.isChecked() if self.startup_check.isEnabled() else None,
                start_minimized=self.minimized_check.isChecked(),
                minimize_to_tray=self.tray_check.isChecked(),
            )
        except (ConfigError, ValueError, OSError) as exc:
            self.error_label.setText(str(exc))
            return
        self.accept()
