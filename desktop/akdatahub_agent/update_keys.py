"""Ed25519 public key used to verify agent releases.

The key is embedded at build time: ``build/build.ps1`` (and the CI workflow)
write ``_embedded_key.py`` next to this file, derived from the release
signing key. Alternatively set :data:`UPDATE_PUBLIC_KEY_B64` here to the
output of ``tools/gen_keypair.py`` (a public key is not a secret).

When no key is embedded, updates are refused - an unsigned update is never
installed. The key deliberately cannot be changed from the user-writable
config file.
"""

from __future__ import annotations

UPDATE_PUBLIC_KEY_B64 = ""


def get_update_public_key() -> str:
    try:
        from ._embedded_key import UPDATE_PUBLIC_KEY_B64 as embedded  # type: ignore[import-not-found]
    except ImportError:
        embedded = ""
    return (embedded or UPDATE_PUBLIC_KEY_B64 or "").strip()
