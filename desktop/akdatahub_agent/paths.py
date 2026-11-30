"""Per-user directories (platformdirs-like, without the dependency).

Windows: ``%APPDATA%\\AKDataHub``
macOS:   ``~/Library/Application Support/AKDataHub``
Linux:   ``$XDG_CONFIG_HOME/AKDataHub`` (default ``~/.config/AKDataHub``)

``AKDH_HOME`` overrides everything (used by tests and portable setups).
"""

from __future__ import annotations

import os
import sys
from pathlib import Path

from .version import APP_SHORT_NAME


def app_data_dir() -> Path:
    override = os.environ.get("AKDH_HOME")
    if override:
        return Path(override)
    if sys.platform == "win32":
        base = os.environ.get("APPDATA") or str(Path.home() / "AppData" / "Roaming")
        return Path(base) / APP_SHORT_NAME
    if sys.platform == "darwin":
        return Path.home() / "Library" / "Application Support" / APP_SHORT_NAME
    base = os.environ.get("XDG_CONFIG_HOME") or str(Path.home() / ".config")
    return Path(base) / APP_SHORT_NAME


def ensure_app_data_dir() -> Path:
    path = app_data_dir()
    path.mkdir(parents=True, exist_ok=True)
    return path


def config_file() -> Path:
    return app_data_dir() / "config.json"


def log_dir() -> Path:
    return app_data_dir() / "logs"


def update_history_file() -> Path:
    return app_data_dir() / "update_history.json"


def lock_file() -> Path:
    return app_data_dir() / "agent.lock"


def resource_path(*parts: str) -> Path:
    """Locate bundled read-only resources (works from source and PyInstaller)."""
    base = getattr(sys, "_MEIPASS", None)
    if base:
        return Path(base).joinpath(*parts)
    return Path(__file__).resolve().parent.parent.joinpath(*parts)


def install_dir() -> Path:
    """Directory of the running executable (frozen) or the source tree."""
    if getattr(sys, "frozen", False):
        return Path(sys.executable).resolve().parent
    return Path(__file__).resolve().parent.parent
