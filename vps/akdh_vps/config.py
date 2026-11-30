"""Paths, local configuration, server-pushed configuration and credentials.

Default layout (production)::

    /etc/akdh-vps/config.json         local configuration (server URL, browser options)
    /etc/akdh-vps/credentials.json    device credentials, mode 600, owner akdhvps
    /var/lib/akdh-vps/                state (current_job.json, server_config.json, flags)
    /var/log/akdh-vps/worker.log      rotating log

``AKDH_VPS_HOME`` relocates everything below one directory (``etc/``, ``state/``,
``log/``), which the tests use. ``AKDH_VPS_CONFIG_DIR``, ``AKDH_VPS_STATE_DIR``
and ``AKDH_VPS_LOG_DIR`` override single directories.
"""

from __future__ import annotations

import base64
import json
import logging
import os
import re
import tempfile
import threading
from dataclasses import asdict, dataclass, field, fields
from pathlib import Path
from typing import Any
from urllib.parse import urlsplit

log = logging.getLogger(__name__)

API_PREFIX = "/api/v1"
LOOPBACK_HOSTS = frozenset({"localhost", "127.0.0.1", "::1"})
DOWNLOAD_PATH = "/downloads/akdh-vps-worker.zip"


# --------------------------------------------------------------------- paths


@dataclass(frozen=True)
class Paths:
    config_dir: Path
    state_dir: Path
    log_dir: Path

    @property
    def config_file(self) -> Path:
        return self.config_dir / "config.json"

    @property
    def credentials_file(self) -> Path:
        return self.config_dir / "credentials.json"

    @property
    def current_job_file(self) -> Path:
        return self.state_dir / "current_job.json"

    @property
    def server_config_file(self) -> Path:
        return self.state_dir / "server_config.json"

    @property
    def worker_state_file(self) -> Path:
        return self.state_dir / "worker_state.json"

    @property
    def status_file(self) -> Path:
        return self.state_dir / "status.json"

    @property
    def update_browser_flag(self) -> Path:
        return self.state_dir / "update-browser.request"

    @property
    def update_worker_flag(self) -> Path:
        return self.state_dir / "update-worker.request"

    @property
    def update_worker_result(self) -> Path:
        return self.state_dir / "update-worker.result"

    @property
    def log_file(self) -> Path:
        return self.log_dir / "worker.log"

    def ensure(self) -> None:
        for d in (self.state_dir, self.log_dir):
            try:
                d.mkdir(parents=True, exist_ok=True)
            except OSError:
                log.debug("Cannot create %s", d)


def get_paths() -> Paths:
    home = os.environ.get("AKDH_VPS_HOME")
    if home:
        base = Path(home)
        config_dir, state_dir, log_dir = base / "etc", base / "state", base / "log"
    else:
        config_dir, state_dir, log_dir = Path("/etc/akdh-vps"), Path("/var/lib/akdh-vps"), Path("/var/log/akdh-vps")
    config_dir = Path(os.environ.get("AKDH_VPS_CONFIG_DIR", config_dir))
    state_dir = Path(os.environ.get("AKDH_VPS_STATE_DIR", state_dir))
    log_dir = Path(os.environ.get("AKDH_VPS_LOG_DIR", log_dir))
    return Paths(config_dir, state_dir, log_dir)


# ------------------------------------------------------------------ helpers


def atomic_write_json(path: Path, data: Any, mode: int = 0o644) -> None:
    """Write JSON atomically (temp file + rename) with the given permissions."""
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp = tempfile.mkstemp(prefix=f".{path.name}.", dir=str(path.parent))
    try:
        os.fchmod(fd, mode)
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            json.dump(data, fh, indent=2, sort_keys=True)
            fh.write("\n")
            fh.flush()
            os.fsync(fh.fileno())
        os.replace(tmp, path)
    except BaseException:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise


def read_json(path: Path) -> Any | None:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except FileNotFoundError:
        return None
    except (OSError, ValueError) as exc:
        log.warning("Ignoring unreadable %s (%s)", path.name, type(exc).__name__)
        return None


def normalize_server_url(url: str) -> str:
    """Validate and normalise the website URL (https only; http for loopback)."""
    url = (url or "").strip().rstrip("/")
    parts = urlsplit(url)
    scheme = parts.scheme.lower()
    host = (parts.hostname or "").lower()
    if not host:
        raise ValueError("Server URL must include a host, e.g. https://datahub.akdwk.in")
    if scheme != "https" and not (scheme == "http" and host in LOOPBACK_HOSTS):
        raise ValueError("Server URL must use https://")
    if parts.query or parts.fragment or parts.username or parts.password:
        raise ValueError("Server URL must not contain credentials, query or fragment")
    path = parts.path.rstrip("/")
    if path.endswith(API_PREFIX):
        path = path[: -len(API_PREFIX)]
    netloc = parts.netloc.lower()
    return f"{scheme}://{netloc}{path}"


def api_base_url(server_url: str) -> str:
    return normalize_server_url(server_url) + API_PREFIX


# ------------------------------------------------------------- local config


SCREENSHOT_FORMATS = ("png", "jpeg")
SANDBOX_MODES = ("auto", "on", "off")


@dataclass
class LocalConfig:
    """``/etc/akdh-vps/config.json``. Written by the installer / configure-browser.sh."""

    server_url: str = ""
    device_name: str = ""
    headless: bool = True
    browser_timeout_seconds: int = 60
    browser_channel: str = "chrome"  # "chrome" (Google Chrome) or "chromium" (Playwright build)
    chrome_sandbox: str = "auto"  # auto: try the Chrome sandbox, fall back without it
    screenshot_format: str = "jpeg"  # the website prefers JPEG at the server's screenshot_quality
    viewport_width: int = 1366
    viewport_height: int = 768
    heartbeat_interval: int = 30
    pause_poll_seconds: float = 10.0
    job_poll_seconds: float = 5.0
    offline_backoff_cap: float = 60.0
    log_level: str = "INFO"

    @classmethod
    def from_dict(cls, raw: dict[str, Any]) -> LocalConfig:
        known = {f.name for f in fields(cls)}
        cfg = cls(**{k: v for k, v in raw.items() if k in known})
        cfg.validate()
        return cfg

    def validate(self) -> None:
        if self.server_url:
            self.server_url = normalize_server_url(self.server_url)
        self.headless = bool(self.headless)
        self.browser_timeout_seconds = _clamp_int(self.browser_timeout_seconds, 5, 600, 60)
        if self.browser_channel not in ("chrome", "chromium"):
            self.browser_channel = "chrome"
        if self.chrome_sandbox not in SANDBOX_MODES:
            self.chrome_sandbox = "auto"
        if self.screenshot_format not in SCREENSHOT_FORMATS:
            self.screenshot_format = "jpeg"
        self.viewport_width = _clamp_int(self.viewport_width, 320, 3840, 1366)
        self.viewport_height = _clamp_int(self.viewport_height, 240, 2160, 768)
        self.heartbeat_interval = _clamp_int(self.heartbeat_interval, 5, 600, 30)
        try:
            self.pause_poll_seconds = max(0.05, float(self.pause_poll_seconds))
        except (TypeError, ValueError):
            self.pause_poll_seconds = 10.0
        try:
            self.job_poll_seconds = max(0.05, float(self.job_poll_seconds))
        except (TypeError, ValueError):
            self.job_poll_seconds = 5.0
        try:
            self.offline_backoff_cap = max(0.1, float(self.offline_backoff_cap))
        except (TypeError, ValueError):
            self.offline_backoff_cap = 60.0

    def to_dict(self) -> dict[str, Any]:
        return asdict(self)


def load_local_config(paths: Paths | None = None) -> LocalConfig:
    paths = paths or get_paths()
    raw = read_json(paths.config_file)
    if not isinstance(raw, dict):
        return LocalConfig()
    try:
        return LocalConfig.from_dict(raw)
    except (TypeError, ValueError) as exc:
        log.error("Invalid config.json (%s); using defaults", exc)
        return LocalConfig()


def save_local_config(cfg: LocalConfig, paths: Paths | None = None) -> None:
    paths = paths or get_paths()
    cfg.validate()
    atomic_write_json(paths.config_file, cfg.to_dict(), mode=0o640)


def _clamp_int(value: Any, lo: int, hi: int, default: int) -> int:
    try:
        v = int(value)
    except (TypeError, ValueError):
        return default
    return max(lo, min(hi, v))


# ------------------------------------------------------------ server config


_RELEASE_URL = re.compile(r"^(https://[^\s]{4,490}|http://(127\.0\.0\.1|localhost)(:\d+)?/[^\s]{0,480})$")


def parse_version(v: str) -> tuple[int, ...]:
    return tuple(int(x) for x in v.split("."))


def validate_release(raw: Any) -> dict[str, str] | None:
    """Shape check only. Authenticity is verified by the root helper (Ed25519, pinned key)."""
    if not isinstance(raw, dict):
        return None
    v, url, sha, sig = (str(raw.get(k) or "") for k in ("version", "download_url", "sha256", "signature"))
    if not re.fullmatch(r"\d{1,3}\.\d{1,3}\.\d{1,4}", v) or not _RELEASE_URL.match(url):
        return None
    if not re.fullmatch(r"[0-9a-f]{64}", sha) or not re.fullmatch(r"[A-Za-z0-9+/]{86}==", sig):
        return None
    return {"version": v, "download_url": url, "sha256": sha, "signature": sig}


@dataclass
class ServerConfig:
    """``config`` object of the heartbeat response (VPS_PROTOCOL.md section 1)."""

    headless: bool | None = None
    browser_timeout_seconds: int = 60
    max_concurrent_jobs: int = 1
    heartbeat_interval: int = 30
    retry_count: int = 2
    screenshot_full_page: bool = False
    screenshot_quality: int = 80
    session_cleanup: bool = True
    auto_restart: bool = True
    allowed_domains: list[str] = field(default_factory=list)
    auto_update_browser: bool = False
    auto_update_worker: bool = True
    worker_release: dict[str, str] | None = None

    @classmethod
    def from_dict(cls, raw: dict[str, Any] | None) -> ServerConfig:
        cfg = cls()
        if not isinstance(raw, dict):
            return cfg
        if "headless" in raw and raw["headless"] is not None:
            cfg.headless = bool(raw["headless"])
        cfg.browser_timeout_seconds = _clamp_int(raw.get("browser_timeout_seconds"), 5, 600, 60)
        cfg.max_concurrent_jobs = 1  # this worker always runs one job at a time
        cfg.heartbeat_interval = _clamp_int(raw.get("heartbeat_interval"), 5, 600, 30)
        cfg.retry_count = _clamp_int(raw.get("retry_count"), 0, 10, 2)
        cfg.screenshot_full_page = bool(raw.get("screenshot_full_page", False))
        cfg.screenshot_quality = _clamp_int(raw.get("screenshot_quality"), 10, 100, 80)
        cfg.session_cleanup = bool(raw.get("session_cleanup", True))
        cfg.auto_restart = bool(raw.get("auto_restart", True))
        cfg.auto_update_browser = bool(raw.get("auto_update_browser", False))
        cfg.auto_update_worker = bool(raw.get("auto_update_worker", True))
        cfg.worker_release = validate_release(raw.get("worker_release"))
        domains = raw.get("allowed_domains")
        if isinstance(domains, list):
            cfg.allowed_domains = [str(d) for d in domains if isinstance(d, str) and d.strip()][:500]
        return cfg

    def to_dict(self) -> dict[str, Any]:
        return asdict(self)


class ServerConfigStore:
    """Thread-safe holder of the latest server config, persisted for restarts."""

    def __init__(self, paths: Paths) -> None:
        self.paths = paths
        self._lock = threading.Lock()
        raw = read_json(paths.server_config_file)
        self._cfg = ServerConfig.from_dict(raw if isinstance(raw, dict) else None)
        self.received = isinstance(raw, dict)

    def get(self) -> ServerConfig:
        with self._lock:
            return ServerConfig.from_dict(self._cfg.to_dict())

    def update(self, raw: dict[str, Any]) -> ServerConfig:
        cfg = ServerConfig.from_dict(raw)
        with self._lock:
            changed = cfg.to_dict() != self._cfg.to_dict() or not self.received
            self._cfg = cfg
            self.received = True
        if changed:
            try:
                atomic_write_json(self.paths.server_config_file, cfg.to_dict(), mode=0o640)
            except OSError as exc:
                log.warning("Cannot persist server config (%s)", type(exc).__name__)
        return cfg


# --------------------------------------------------------------- credentials


class CredentialStoreError(Exception):
    pass


@dataclass(frozen=True)
class Credentials:
    device_id: str
    access_token: str
    refresh_token: str
    signing_secret: str
    access_expires_at: str = ""
    server_url: str = ""

    def signing_key(self) -> bytes:
        try:
            return base64.b64decode(self.signing_secret, validate=True)
        except (ValueError, TypeError) as exc:
            raise CredentialStoreError("Stored signing secret is not valid base64") from exc

    def __repr__(self) -> str:  # never print secrets
        return f"Credentials(device_id={self.device_id!r}, <redacted>)"


class CredentialStore:
    """JSON file credential store (mode 600). Thread-safe."""

    def __init__(self, path: Path) -> None:
        self.path = path
        self._lock = threading.RLock()

    def load(self) -> Credentials | None:
        with self._lock:
            raw = read_json(self.path)
        if not isinstance(raw, dict):
            return None
        try:
            return Credentials(
                device_id=str(raw["device_id"]),
                access_token=str(raw["access_token"]),
                refresh_token=str(raw["refresh_token"]),
                signing_secret=str(raw["signing_secret"]),
                access_expires_at=str(raw.get("access_expires_at") or ""),
                server_url=str(raw.get("server_url") or ""),
            )
        except KeyError:
            log.error("credentials.json is incomplete; re-pair required")
            return None

    def exists(self) -> bool:
        return self.load() is not None

    def save(self, creds: Credentials) -> None:
        with self._lock:
            try:
                atomic_write_json(self.path, asdict(creds), mode=0o600)
            except OSError as exc:
                raise CredentialStoreError(f"Cannot write credentials ({type(exc).__name__})") from exc

    def update_tokens(self, access_token: str, refresh_token: str, access_expires_at: str) -> None:
        with self._lock:
            creds = self.load()
            if creds is None:
                raise CredentialStoreError("No credentials to update")
            self.save(
                Credentials(
                    device_id=creds.device_id,
                    access_token=access_token,
                    refresh_token=refresh_token,
                    signing_secret=creds.signing_secret,
                    access_expires_at=access_expires_at,
                    server_url=creds.server_url,
                )
            )

    def wipe(self) -> None:
        with self._lock:
            try:
                size = self.path.stat().st_size
                # overwrite before unlinking so tokens do not linger in the file's blocks
                with open(self.path, "r+b") as fh:
                    fh.write(b"\0" * size)
                    fh.flush()
                    os.fsync(fh.fileno())
                self.path.unlink()
            except FileNotFoundError:
                return
            except OSError as exc:
                raise CredentialStoreError(f"Cannot wipe credentials ({type(exc).__name__})") from exc
