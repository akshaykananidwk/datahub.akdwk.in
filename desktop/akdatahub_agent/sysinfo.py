"""Host information: metrics for heartbeats and identifiers for pairing."""

from __future__ import annotations

import hashlib
import platform
import socket
import sys
import uuid
from dataclasses import dataclass
from pathlib import Path

import psutil


@dataclass(frozen=True)
class Metrics:
    cpu_percent: float
    ram_percent: float
    ram_used_mb: int


def collect_metrics() -> Metrics:
    """Non-blocking sample (psutil returns usage since the previous call)."""
    cpu = psutil.cpu_percent(interval=None)
    mem = psutil.virtual_memory()
    return Metrics(
        cpu_percent=round(float(cpu), 1),
        ram_percent=round(float(mem.percent), 1),
        ram_used_mb=int((mem.total - mem.available) / (1024 * 1024)),
    )


def hostname() -> str:
    try:
        return socket.gethostname()
    except OSError:
        return "unknown"


def os_description() -> str:
    if sys.platform == "win32":
        edition = ""
        try:
            edition = platform.win32_edition() or ""
        except Exception:
            pass
        version = platform.version()  # e.g. 10.0.22631
        release = platform.release()
        try:
            if release == "10" and int(version.split(".")[2]) >= 22000:
                release = "11"
        except (IndexError, ValueError):
            pass
        edition_label = {"Professional": "Pro", "Core": "Home"}.get(edition, edition)
        return " ".join(p for p in ("Windows", release, edition_label, version) if p)
    return f"{platform.system()} {platform.release()}".strip()


def _windows_machine_guid() -> str | None:
    try:
        import winreg  # type: ignore[import-not-found]

        with winreg.OpenKey(
            winreg.HKEY_LOCAL_MACHINE,
            r"SOFTWARE\Microsoft\Cryptography",
            0,
            winreg.KEY_READ | getattr(winreg, "KEY_WOW64_64KEY", 0),
        ) as key:
            value, _ = winreg.QueryValueEx(key, "MachineGuid")
            return str(value)
    except OSError:
        return None


def machine_fingerprint() -> str:
    """sha256 hex of stable machine identifiers (never the raw identifiers)."""
    parts: list[str] = []
    if sys.platform == "win32":
        guid = _windows_machine_guid()
        if guid:
            parts.append(guid)
    else:
        for candidate in ("/etc/machine-id", "/var/lib/dbus/machine-id"):
            try:
                text = Path(candidate).read_text(encoding="ascii").strip()
            except OSError:
                continue
            if text:
                parts.append(text)
                break
    if not parts:
        parts.append(f"{uuid.getnode():012x}")
    parts.append(platform.machine())
    return hashlib.sha256("|".join(parts).encode("utf-8")).hexdigest()
