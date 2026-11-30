"""Release verification shared by the agent and the separate updater.

A release is accepted only if

1. the SHA-256 of the downloaded file equals the advertised hex digest, and
2. the advertised Ed25519 signature verifies over that lowercase hex digest
   (ASCII bytes) with the public key embedded at build time.

Only depends on :mod:`cryptography` and the standard library.
"""

from __future__ import annotations

import base64
import binascii
import hashlib
import hmac
import re
from pathlib import Path

from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey

_HEX64 = re.compile(r"^[0-9a-f]{64}$")


class UpdateVerificationError(Exception):
    pass


def sha256_file(path: str | Path, chunk_size: int = 1024 * 1024) -> str:
    digest = hashlib.sha256()
    with open(path, "rb") as fh:
        while True:
            chunk = fh.read(chunk_size)
            if not chunk:
                break
            digest.update(chunk)
    return digest.hexdigest()


def load_public_key(public_key_b64: str) -> Ed25519PublicKey:
    if not public_key_b64:
        raise UpdateVerificationError("No update signing key is embedded in this build")
    try:
        raw = base64.b64decode(public_key_b64.strip(), validate=True)
    except (binascii.Error, ValueError) as exc:
        raise UpdateVerificationError("Update public key is not valid base64") from exc
    if len(raw) != 32:
        raise UpdateVerificationError("Update public key must be 32 raw bytes")
    return Ed25519PublicKey.from_public_bytes(raw)


def verify_signature(sha256_hex: str, signature_b64: str, public_key_b64: str) -> bool:
    key = load_public_key(public_key_b64)
    try:
        signature = base64.b64decode((signature_b64 or "").strip(), validate=True)
    except (binascii.Error, ValueError):
        return False
    if len(signature) != 64:
        return False
    try:
        key.verify(signature, sha256_hex.strip().lower().encode("ascii"))
    except InvalidSignature:
        return False
    return True


def verify_release(path: str | Path, expected_sha256: str, signature_b64: str, public_key_b64: str) -> str:
    """Raise :class:`UpdateVerificationError` unless the file is authentic.
    Returns the verified sha256 hex digest."""
    expected = (expected_sha256 or "").strip().lower()
    if not _HEX64.match(expected):
        raise UpdateVerificationError("Advertised sha256 is malformed")
    actual = sha256_file(path)
    if not hmac.compare_digest(actual, expected):
        raise UpdateVerificationError("SHA-256 mismatch: file is corrupt or tampered")
    if not verify_signature(expected, signature_b64, public_key_b64):
        raise UpdateVerificationError("Invalid release signature")
    return actual
