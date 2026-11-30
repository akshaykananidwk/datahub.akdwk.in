"""Request signing (docs/AGENT_PROTOCOL.md section 3, used unchanged by docs/VPS_PROTOCOL.md).

string_to_sign = METHOD \\n PATH \\n TIMESTAMP \\n NONCE \\n BODY_SHA256
signature      = hex(HMAC_SHA256(base64decode(signing_secret), string_to_sign))
"""

from __future__ import annotations

import hashlib
import hmac
import secrets

NONCE_BYTES = 16


def body_sha256(body: bytes) -> str:
    return hashlib.sha256(body or b"").hexdigest()


def string_to_sign(method: str, path: str, timestamp: int | str, nonce: str, body: bytes) -> str:
    if not path.startswith("/"):
        raise ValueError("path must be relative to the API base and start with '/'")
    return "\n".join([method.upper(), path, str(timestamp), nonce, body_sha256(body)])


def sign(key: bytes, method: str, path: str, timestamp: int | str, nonce: str, body: bytes) -> str:
    msg = string_to_sign(method, path, timestamp, nonce, body).encode("utf-8")
    return hmac.new(key, msg, hashlib.sha256).hexdigest()


def new_nonce() -> str:
    """32 lowercase hex chars from 16 CSPRNG bytes."""
    return secrets.token_hex(NONCE_BYTES)


def verify(key: bytes, signature: str, method: str, path: str, timestamp: int | str, nonce: str, body: bytes) -> bool:
    expected = sign(key, method, path, timestamp, nonce, body)
    return hmac.compare_digest(expected, signature or "")
