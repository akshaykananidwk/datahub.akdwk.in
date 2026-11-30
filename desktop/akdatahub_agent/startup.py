"""Windows "run at startup" via HKCU\\Software\\Microsoft\\Windows\\CurrentVersion\\Run.

Per-user, no admin rights needed. A no-op on other platforms.
"""

from __future__ import annotations

import logging
import sys


log = logging.getLogger(__name__)

RUN_KEY = r"Software\Microsoft\Windows\CurrentVersion\Run"
VALUE_NAME = "AKDataHubAgent"  # also used by installer.iss - keep in sync


def is_supported() -> bool:
    return sys.platform == "win32"


def startup_command() -> str:
    if getattr(sys, "frozen", False):
        return f'"{sys.executable}" --minimized'
    exe = sys.executable
    if exe.lower().endswith("python.exe"):
        exe = exe[: -len("python.exe")] + "pythonw.exe"
    return f'"{exe}" -m akdatahub_agent --minimized'


def is_enabled() -> bool:
    if not is_supported():
        return False
    import winreg  # type: ignore[import-not-found]

    try:
        with winreg.OpenKey(winreg.HKEY_CURRENT_USER, RUN_KEY, 0, winreg.KEY_READ) as key:
            winreg.QueryValueEx(key, VALUE_NAME)
            return True
    except OSError:
        return False


def enable(command: str | None = None) -> None:
    if not is_supported():
        return
    import winreg  # type: ignore[import-not-found]

    with winreg.CreateKeyEx(winreg.HKEY_CURRENT_USER, RUN_KEY, 0, winreg.KEY_SET_VALUE) as key:
        winreg.SetValueEx(key, VALUE_NAME, 0, winreg.REG_SZ, command or startup_command())
    log.info("Run-at-startup enabled")


def disable() -> None:
    if not is_supported():
        return
    import winreg  # type: ignore[import-not-found]

    try:
        with winreg.OpenKey(winreg.HKEY_CURRENT_USER, RUN_KEY, 0, winreg.KEY_SET_VALUE) as key:
            winreg.DeleteValue(key, VALUE_NAME)
        log.info("Run-at-startup disabled")
    except FileNotFoundError:
        pass


def set_enabled(enabled: bool) -> None:
    try:
        if enabled:
            enable()
        else:
            disable()
    except OSError as exc:
        log.error("Could not change run-at-startup: %s", exc)
        raise


__all__ = ["is_supported", "is_enabled", "enable", "disable", "set_enabled", "startup_command"]
