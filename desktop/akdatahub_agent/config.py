"""Non-secret agent settings, persisted as a small JSON file.

Only the fields of :class:`AgentConfig` are ever written. Secrets live in
the OS credential store (see :mod:`akdatahub_agent.credentials`) and
business data is never written to disk at all.
"""

from __future__ import annotations

import json
import logging
import os
import socket
import tempfile
from dataclasses import asdict, dataclass, fields
from pathlib import Path
from typing import Any
from urllib.parse import urlsplit

from . import paths

log = logging.getLogger(__name__)

DEFAULT_SERVER_URL = "https://datahub.akdwk.in"
API_PREFIX = "/api/v1"
MIN_HEARTBEAT = 5
MAX_HEARTBEAT = 3600
LOOPBACK_HOSTS = {"localhost", "127.0.0.1", "::1"}


class ConfigError(ValueError):
    """Invalid setting value supplied by the user."""


def default_device_name() -> str:
    try:
        return socket.gethostname()[:100] or "Desktop-Agent"
    except OSError:
        return "Desktop-Agent"


@dataclass
class AgentConfig:
    server_url: str = DEFAULT_SERVER_URL
    device_name: str = ""
    run_at_startup: bool = False
    start_minimized: bool = False
    minimize_to_tray: bool = True
    heartbeat_interval: int = 30

    def __post_init__(self) -> None:
        if not self.device_name:
            self.device_name = default_device_name()
        self.heartbeat_interval = clamp_heartbeat(self.heartbeat_interval)

    @property
    def api_base(self) -> str:
        return api_base_url(self.server_url)

    def to_dict(self) -> dict[str, Any]:
        return asdict(self)

    @classmethod
    def from_dict(cls, data: dict[str, Any]) -> "AgentConfig":
        cfg = cls()
        for f in fields(cls):
            if f.name not in data:
                continue
            value = data[f.name]
            default = getattr(cfg, f.name)
            try:
                if isinstance(default, bool):
                    value = bool(value)
                elif isinstance(default, int):
                    value = int(value)
                else:
                    value = str(value)
            except (TypeError, ValueError):
                log.warning("Ignoring invalid config value for %s", f.name)
                continue
            setattr(cfg, f.name, value)
        cfg.__post_init__()
        return cfg


def clamp_heartbeat(value: Any) -> int:
    try:
        seconds = int(value)
    except (TypeError, ValueError):
        return 30
    return max(MIN_HEARTBEAT, min(MAX_HEARTBEAT, seconds))


def normalize_server_url(url: str) -> str:
    """Validate and normalise the user supplied server URL.

    HTTPS is mandatory. Plain HTTP is accepted only for loopback hosts so
    developers can run a local server; certificates are always verified.
    """
    url = (url or "").strip()
    if not url:
        raise ConfigError("Server URL is required")
    if "://" not in url:
        url = "https://" + url
    parts = urlsplit(url)
    scheme = parts.scheme.lower()
    host = (parts.hostname or "").lower()
    if not host:
        raise ConfigError("Server URL has no host")
    if scheme != "https" and not (scheme == "http" and host in LOOPBACK_HOSTS):
        raise ConfigError("Server URL must use https://")
    if parts.query or parts.fragment:
        raise ConfigError("Server URL must not contain a query or fragment")
    path = parts.path.rstrip("/")
    if path.endswith(API_PREFIX):
        path = path[: -len(API_PREFIX)]
    netloc = parts.netloc.lower()
    return f"{scheme}://{netloc}{path}"


def api_base_url(server_url: str) -> str:
    return normalize_server_url(server_url) + API_PREFIX


class ConfigStore:
    """Loads/saves :class:`AgentConfig` atomically."""

    def __init__(self, path: Path | None = None) -> None:
        self.path = path or paths.config_file()

    def load(self) -> AgentConfig:
        try:
            raw = self.path.read_text(encoding="utf-8")
        except FileNotFoundError:
            return AgentConfig()
        except OSError as exc:
            log.warning("Cannot read config file: %s", exc)
            return AgentConfig()
        try:
            data = json.loads(raw)
            if not isinstance(data, dict):
                raise ValueError("config root is not an object")
        except ValueError:
            log.warning("Config file is corrupt; using defaults")
            return AgentConfig()
        return AgentConfig.from_dict(data)

    def save(self, cfg: AgentConfig) -> None:
        self.path.parent.mkdir(parents=True, exist_ok=True)
        payload = json.dumps(cfg.to_dict(), indent=2, sort_keys=True)
        fd, tmp = tempfile.mkstemp(prefix=".config-", suffix=".json", dir=str(self.path.parent))
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as fh:
                fh.write(payload)
            os.replace(tmp, self.path)
        except BaseException:
            try:
                os.unlink(tmp)
            except OSError:
                pass
            raise
