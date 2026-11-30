"""Sign a release installer for the agent updater.

    python tools/sign_release.py --key release_signing_key.pem --file AKDataHubAgentSetup-1.1.0.exe
    python tools/sign_release.py --key release_signing_key.pem --print-public-key

Outputs JSON: {"file", "version"?, "sha256", "signature", "public_key"}.
The signature is Ed25519 over the lowercase sha256 hex string (ASCII), as
required by AGENT_PROTOCOL.md section 6. The key file may be PKCS#8 PEM or
base64 of the raw 32-byte private seed.
"""

from __future__ import annotations

import argparse
import base64
import binascii
import hashlib
import json
import sys
from pathlib import Path

from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey


def load_private_key(data: bytes) -> Ed25519PrivateKey:
    text = data.strip()
    if text.startswith(b"-----BEGIN"):
        key = serialization.load_pem_private_key(text, password=None)
        if not isinstance(key, Ed25519PrivateKey):
            raise ValueError("PEM key is not an Ed25519 private key")
        return key
    try:
        raw = base64.b64decode(text, validate=True)
    except (binascii.Error, ValueError) as exc:
        raise ValueError("Key must be PKCS#8 PEM or base64 of a 32-byte seed") from exc
    if len(raw) != 32:
        raise ValueError("Raw private key must be 32 bytes")
    return Ed25519PrivateKey.from_private_bytes(raw)


def public_key_b64(key: Ed25519PrivateKey) -> str:
    raw = key.public_key().public_bytes(serialization.Encoding.Raw, serialization.PublicFormat.Raw)
    return base64.b64encode(raw).decode("ascii")


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with open(path, "rb") as fh:
        for chunk in iter(lambda: fh.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def sign_file(key: Ed25519PrivateKey, path: Path) -> dict[str, str]:
    sha = sha256_file(path)
    signature = base64.b64encode(key.sign(sha.encode("ascii"))).decode("ascii")
    return {"file": path.name, "sha256": sha, "signature": signature, "public_key": public_key_b64(key)}


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--key", required=True, type=Path, help="Ed25519 private key file")
    p.add_argument("--file", type=Path, help="installer to sign")
    p.add_argument("--version", help="version to include in the output")
    p.add_argument("--out", type=Path, help="write JSON here instead of stdout")
    p.add_argument("--print-public-key", action="store_true", help="print the base64 public key and exit")
    args = p.parse_args(argv)
    key = load_private_key(args.key.read_bytes())
    if args.print_public_key:
        print(public_key_b64(key))
        return 0
    if not args.file:
        p.error("--file is required")
    result = sign_file(key, args.file)
    if args.version:
        result["version"] = args.version
    text = json.dumps(result, indent=2)
    if args.out:
        args.out.write_text(text + "\n", encoding="utf-8")
    else:
        print(text)
    return 0


if __name__ == "__main__":
    sys.exit(main())
