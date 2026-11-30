"""Logging: rotating file at <log_dir>/worker.log plus stderr, with secret redaction."""

from __future__ import annotations

import logging
import logging.handlers
import re
import sys

from .config import Paths

_REDACTIONS = (
    (re.compile(r"(Bearer\s+)[A-Za-z0-9._~+/=-]+", re.IGNORECASE), r"\1<redacted>"),
    (re.compile(r'("?(?:access_token|refresh_token|signing_secret|pairing_code|image_base64)"?\s*[:=]\s*"?)[^",\s}]+', re.IGNORECASE), r"\1<redacted>"),
    (re.compile(r"\b[A-Z2-9]{4}-[A-Z2-9]{4}\b"), "<pairing-code>"),
)


class RedactingFilter(logging.Filter):
    """Last line of defence: scrub anything that looks like a token or pairing code."""

    def filter(self, record: logging.LogRecord) -> bool:
        try:
            msg = record.getMessage()
        except Exception:
            return True
        clean = msg
        for pattern, repl in _REDACTIONS:
            clean = pattern.sub(repl, clean)
        if clean != msg:
            record.msg = clean
            record.args = None
        return True


def redact(text: str) -> str:
    for pattern, repl in _REDACTIONS:
        text = pattern.sub(repl, text)
    return text


def setup_logging(paths: Paths, level: str = "INFO", to_file: bool = True, to_stderr: bool = True) -> None:
    root = logging.getLogger()
    for h in list(root.handlers):
        root.removeHandler(h)
    root.setLevel(getattr(logging, str(level).upper(), logging.INFO))
    fmt = logging.Formatter("%(asctime)s %(levelname)s [%(threadName)s] %(name)s: %(message)s")
    redactor = RedactingFilter()
    if to_file:
        try:
            paths.log_dir.mkdir(parents=True, exist_ok=True)
            fh = logging.handlers.RotatingFileHandler(paths.log_file, maxBytes=5 * 1024 * 1024, backupCount=5, encoding="utf-8")
            fh.setFormatter(fmt)
            fh.addFilter(redactor)
            root.addHandler(fh)
        except OSError as exc:
            print(f"akdh-vps: cannot write {paths.log_file} ({exc.strerror}); logging to stderr only", file=sys.stderr)
    if to_stderr:
        sh = logging.StreamHandler(sys.stderr)
        sh.setFormatter(fmt)
        sh.addFilter(redactor)
        root.addHandler(sh)
    for noisy in ("urllib3", "asyncio"):
        logging.getLogger(noisy).setLevel(logging.WARNING)
