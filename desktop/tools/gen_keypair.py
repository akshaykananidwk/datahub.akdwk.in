"""Generate an Ed25519 release-signing key pair.

    python tools/gen_keypair.py --out release_signing_key.pem

Writes the PRIVATE key (PKCS#8 PEM, file mode 0600) and prints the public
key as base64 of the raw 32 bytes - embed that in the agent build
(build.ps1 -UpdatePublicKey ... or akdatahub_agent/update_keys.py) and
configure it on the website if it verifies releases too.

Keep the private key offline / in a CI secret (AGENT_SIGNING_KEY). Never
commit it.
"""

from __future__ import annotations

import argparse
import base64
import json
import os
import sys
from pathlib import Path

from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey


def public_key_b64(private_key: Ed25519PrivateKey) -> str:
    raw = private_key.public_key().public_bytes(serialization.Encoding.Raw, serialization.PublicFormat.Raw)
    return base64.b64encode(raw).decode("ascii")


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--out", required=True, type=Path, help="private key output file (PEM)")
    p.add_argument("--force", action="store_true", help="overwrite an existing file")
    args = p.parse_args(argv)
    if args.out.exists() and not args.force:
        print(f"{args.out} exists; use --force to overwrite", file=sys.stderr)
        return 1
    key = Ed25519PrivateKey.generate()
    pem = key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8, serialization.NoEncryption())
    fd = os.open(args.out, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "wb") as fh:
        fh.write(pem)
    print(json.dumps({"private_key_file": str(args.out), "public_key_b64": public_key_b64(key)}, indent=2))
    return 0


if __name__ == "__main__":
    sys.exit(main())
