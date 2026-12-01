"""System telemetry for heartbeats and health checks.

No external IP lookup service is contacted: ``public_ip`` is reported as
``null``. The internet check is an HTTPS HEAD to the configured website plus
a DNS resolution of ``google.com``.
"""

from __future__ import annotations

import logging
import os
import platform
import re
import shutil
import socket
import subprocess
import threading
import time
from importlib import metadata
from pathlib import Path
from typing import Any

import psutil
import requests

log = logging.getLogger(__name__)

_PROCESS_START = time.time()
CHROME_CANDIDATES = (
    "/opt/google/chrome/chrome",
    "/usr/bin/google-chrome-stable",
    "/usr/bin/google-chrome",
)


def os_name() -> str:
    try:
        for line in Path("/etc/os-release").read_text(encoding="utf-8").splitlines():
            if line.startswith("PRETTY_NAME="):
                return line.split("=", 1)[1].strip().strip('"')
    except OSError:
        pass
    return f"{platform.system()} {platform.release()}"


def os_version_id() -> str:
    try:
        for line in Path("/etc/os-release").read_text(encoding="utf-8").splitlines():
            if line.startswith("VERSION_ID="):
                return line.split("=", 1)[1].strip().strip('"')
    except OSError:
        pass
    return ""


def python_version() -> str:
    return platform.python_version()


def playwright_version() -> str | None:
    try:
        return metadata.version("playwright")
    except metadata.PackageNotFoundError:
        return None


def find_chrome() -> str | None:
    """Path of the installed Google Chrome binary, or None."""
    for candidate in CHROME_CANDIDATES:
        if os.path.isfile(candidate) and os.access(candidate, os.X_OK):
            return candidate
    found = shutil.which("google-chrome-stable") or shutil.which("google-chrome")
    return found


_chrome_version_cache: dict[str, str | None] = {}


def chrome_version(binary: str | None = None) -> str | None:
    """Version of the installed Chrome (``google-chrome --version``), cached per binary."""
    binary = binary or find_chrome()
    if not binary:
        return None
    if binary in _chrome_version_cache:
        return _chrome_version_cache[binary]
    version: str | None = None
    try:
        out = subprocess.run([binary, "--version"], capture_output=True, text=True, timeout=20, check=False).stdout
        m = re.search(r"(\d+\.\d+\.\d+\.\d+)", out or "")
        version = m.group(1) if m else None
    except (OSError, subprocess.SubprocessError):
        version = None
    _chrome_version_cache[binary] = version
    return version


def reset_chrome_version_cache() -> None:
    _chrome_version_cache.clear()


def system_metrics(disk_path: str = "/") -> dict[str, Any]:
    vm = psutil.virtual_memory()
    try:
        disk = psutil.disk_usage(disk_path).percent
    except OSError:
        disk = None
    return {
        "cpu_percent": round(psutil.cpu_percent(interval=None), 1),
        "ram_percent": round(vm.percent, 1),
        "ram_used_mb": int((vm.total - vm.available) / (1024 * 1024)),
        "disk_percent": round(disk, 1) if disk is not None else None,
        "uptime_seconds": int(time.time() - _PROCESS_START),
    }


def system_uptime_seconds() -> int:
    return int(time.time() - psutil.boot_time())


class InternetChecker:
    """Cached connectivity probe: HTTPS HEAD to the website + DNS for google.com."""

    def __init__(self, server_url: str, ttl: float = 60.0, timeout: float = 5.0) -> None:
        self.server_url = server_url
        self.ttl = ttl
        self.timeout = timeout
        self._lock = threading.Lock()
        self._last: tuple[float, dict[str, Any]] | None = None

    def check(self, force: bool = False) -> dict[str, Any]:
        with self._lock:
            if not force and self._last and time.monotonic() - self._last[0] < self.ttl:
                return dict(self._last[1])
        result = {"server_ok": self._head_server(), "dns_ok": self._dns()}
        result["internet_ok"] = bool(result["server_ok"] and result["dns_ok"])
        with self._lock:
            self._last = (time.monotonic(), result)
        return dict(result)

    def _head_server(self) -> bool:
        if not self.server_url:
            return False
        try:
            resp = requests.head(self.server_url + "/", timeout=self.timeout, allow_redirects=False, verify=True)
            return resp.status_code < 500
        except requests.RequestException:
            return False

    @staticmethod
    def _dns(host: str = "google.com") -> bool:
        try:
            return bool(socket.getaddrinfo(host, 443, proto=socket.IPPROTO_TCP))
        except OSError:
            return False


def hardware_totals(disk_path: str = "/") -> dict[str, Any]:
    try:
        disk_total = round(psutil.disk_usage(disk_path).total / (1024**3), 1)
    except OSError:
        disk_total = None
    return {
        "cpu_count": psutil.cpu_count(logical=True),
        "ram_total_mb": int(psutil.virtual_memory().total / (1024 * 1024)),
        "disk_total_gb": disk_total,
    }


def vps_info(*, internet_ok: bool | None, chrome: str | None, browser_status: str, current_url: str | None, headless: bool) -> dict[str, Any]:
    return {
        **hardware_totals(),
        "hostname": socket.gethostname(),
        "os": os_name(),
        "public_ip": None,
        "internet_ok": internet_ok,
        "chrome_version": chrome,
        "python_version": python_version(),
        "playwright_version": playwright_version(),
        "browser_status": browser_status,
        "current_url": current_url,
        "headless": headless,
    }


# prime psutil's cpu_percent so the first heartbeat is meaningful
psutil.cpu_percent(interval=None)


def playwright_driver_check(timeout: float = 15.0) -> dict[str, Any]:
    """Run Playwright's bundled node runtime once (it fails when e.g. libatomic1 is missing)."""
    import subprocess

    try:
        from playwright._impl._driver import compute_driver_executable

        node = str(compute_driver_executable()[0])
        out = subprocess.run([node, "--version"], capture_output=True, text=True, timeout=timeout)
    except Exception as exc:  # noqa: BLE001 - report, never crash a health check
        return {"driver_ok": False, "driver_error": str(exc)[:300]}
    if out.returncode == 0:
        return {"driver_ok": True, "node": out.stdout.strip()[:40]}
    err = (out.stderr or out.stdout or f"exit {out.returncode}").strip().splitlines()
    msg = err[-1] if err else f"exit {out.returncode}"
    if "libatomic" in msg:
        msg += " (fix: apt-get install -y libatomic1)"
    return {"driver_ok": False, "driver_error": msg[:300]}
