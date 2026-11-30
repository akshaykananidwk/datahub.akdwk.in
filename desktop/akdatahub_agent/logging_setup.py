"""Rotating file logging with a defensive redaction filter.

The code never logs secrets or business data on purpose; the filter is a
second safety net that masks bearer tokens and long token-like strings.
"""

from __future__ import annotations

import logging
import re
import sys
from logging.handlers import RotatingFileHandler
from pathlib import Path

from . import paths

LOG_FORMAT = "%(asctime)s %(levelname)-7s [%(threadName)s] %(name)s: %(message)s"
_PATTERNS = (
    (re.compile(r"(?i)(bearer\s+)[A-Za-z0-9._~+/=-]+"), r"\1***"),
    (re.compile(r"(?i)((?:access|refresh)_token|signing_secret|password)(\W{1,4})[^\s,'\"}]+"), r"\1\2***"),
    (re.compile(r"\b[A-Za-z0-9+_-]{40,}={0,2}"), "***"),
)


def redact(text: str) -> str:
    for pattern, repl in _PATTERNS:
        text = pattern.sub(repl, text)
    return text


class RedactingFilter(logging.Filter):
    def filter(self, record: logging.LogRecord) -> bool:
        try:
            message = record.getMessage()
        except Exception:
            return True
        cleaned = redact(message)
        if cleaned != message:
            record.msg = cleaned
            record.args = None
        return True


def setup_logging(level: str = "INFO", log_dir: Path | None = None, console: bool = False) -> Path:
    directory = log_dir or paths.log_dir()
    directory.mkdir(parents=True, exist_ok=True)
    log_path = directory / "agent.log"
    root = logging.getLogger()
    root.setLevel(getattr(logging, level.upper(), logging.INFO))
    for handler in list(root.handlers):
        if getattr(handler, "_akdh", False):
            root.removeHandler(handler)
    redactor = RedactingFilter()
    file_handler = RotatingFileHandler(log_path, maxBytes=1_000_000, backupCount=5, encoding="utf-8")
    file_handler.setFormatter(logging.Formatter(LOG_FORMAT))
    file_handler.addFilter(redactor)
    file_handler._akdh = True  # type: ignore[attr-defined]
    root.addHandler(file_handler)
    if console and sys.stderr is not None:
        stream = logging.StreamHandler(sys.stderr)
        stream.setFormatter(logging.Formatter(LOG_FORMAT))
        stream.addFilter(redactor)
        stream._akdh = True  # type: ignore[attr-defined]
        root.addHandler(stream)
    logging.getLogger("urllib3").setLevel(logging.WARNING)
    return log_path
