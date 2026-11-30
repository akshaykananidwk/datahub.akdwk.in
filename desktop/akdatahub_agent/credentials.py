"""Device credentials, stored only in the OS credential store.

On Windows ``keyring`` uses the Windows Credential Manager, whose secrets
are protected with DPAPI for the logged-in user. Each secret is kept in its
own entry (``AKDataHub Desktop Agent/<name>``) so no single blob gets near
the Credential Manager size limit.

:class:`MemorySecretBackend` exists for tests only and is never chosen
automatically.
"""

from __future__ import annotations

import base64
import binascii
import logging
import threading
from dataclasses import dataclass, replace
from typing import Protocol

log = logging.getLogger(__name__)

SERVICE_PREFIX = "AKDataHub Desktop Agent"
ACCOUNT = "agent"
SECRET_KEYS = ("device_id", "access_token", "refresh_token", "signing_secret", "access_expires_at")


class CredentialStoreError(RuntimeError):
    """The OS credential store is unavailable or failed."""


class SecretBackend(Protocol):
    def get(self, key: str) -> str | None: ...

    def set(self, key: str, value: str) -> None: ...

    def delete(self, key: str) -> None: ...


class KeyringSecretBackend:
    """Backend using :mod:`keyring` (Windows Credential Manager on Windows)."""

    def __init__(self, service_prefix: str = SERVICE_PREFIX) -> None:
        import keyring  # local import: keeps tests free of backend probing
        from keyring.errors import KeyringError, PasswordDeleteError

        self._keyring = keyring
        self._errors = (KeyringError, RuntimeError, OSError)
        self._delete_error = PasswordDeleteError
        self._prefix = service_prefix

    def _service(self, key: str) -> str:
        return f"{self._prefix}/{key}"

    def get(self, key: str) -> str | None:
        try:
            return self._keyring.get_password(self._service(key), ACCOUNT)
        except self._errors as exc:
            raise CredentialStoreError(f"Credential store read failed: {type(exc).__name__}") from exc

    def set(self, key: str, value: str) -> None:
        try:
            self._keyring.set_password(self._service(key), ACCOUNT, value)
        except self._errors as exc:
            raise CredentialStoreError(f"Credential store write failed: {type(exc).__name__}") from exc

    def delete(self, key: str) -> None:
        try:
            self._keyring.delete_password(self._service(key), ACCOUNT)
        except self._delete_error:
            pass  # not present
        except self._errors as exc:
            raise CredentialStoreError(f"Credential store delete failed: {type(exc).__name__}") from exc


class MemorySecretBackend:
    """In-process store. FOR TESTS ONLY - nothing survives a restart."""

    def __init__(self) -> None:
        self._data: dict[str, str] = {}
        self._lock = threading.Lock()

    def get(self, key: str) -> str | None:
        with self._lock:
            return self._data.get(key)

    def set(self, key: str, value: str) -> None:
        with self._lock:
            self._data[key] = value

    def delete(self, key: str) -> None:
        with self._lock:
            self._data.pop(key, None)

    def snapshot(self) -> dict[str, str]:
        with self._lock:
            return dict(self._data)


@dataclass(frozen=True)
class Credentials:
    device_id: str
    access_token: str
    refresh_token: str
    signing_secret: str  # base64 of 32 raw bytes, as delivered by the server
    access_expires_at: str = ""

    def signing_key(self) -> bytes:
        try:
            return base64.b64decode(self.signing_secret, validate=True)
        except (binascii.Error, ValueError) as exc:
            raise CredentialStoreError("Stored signing secret is not valid base64") from exc

    def __repr__(self) -> str:  # never leak secrets through repr/logging
        return f"Credentials(device_id={self.device_id!r}, access_token=***, refresh_token=***, signing_secret=***)"


class CredentialStore:
    """Thread-safe facade with an in-memory cache over a :class:`SecretBackend`."""

    def __init__(self, backend: SecretBackend | None = None) -> None:
        self._backend: SecretBackend = backend if backend is not None else KeyringSecretBackend()
        self._lock = threading.RLock()
        self._cache: Credentials | None = None
        self._loaded = False

    def load(self) -> Credentials | None:
        with self._lock:
            if self._loaded:
                return self._cache
            values = {k: self._backend.get(k) for k in SECRET_KEYS}
            required = ("device_id", "access_token", "refresh_token", "signing_secret")
            if all(values.get(k) for k in required):
                self._cache = Credentials(
                    device_id=values["device_id"] or "",
                    access_token=values["access_token"] or "",
                    refresh_token=values["refresh_token"] or "",
                    signing_secret=values["signing_secret"] or "",
                    access_expires_at=values.get("access_expires_at") or "",
                )
            else:
                self._cache = None
            self._loaded = True
            return self._cache

    def is_paired(self) -> bool:
        return self.load() is not None

    def save(self, creds: Credentials) -> None:
        creds.signing_key()  # validate before persisting
        with self._lock:
            # refresh_token first: after rotation the old one is already dead
            self._backend.set("refresh_token", creds.refresh_token)
            self._backend.set("access_token", creds.access_token)
            self._backend.set("access_expires_at", creds.access_expires_at or "")
            self._backend.set("signing_secret", creds.signing_secret)
            self._backend.set("device_id", creds.device_id)
            self._cache = creds
            self._loaded = True

    def update_tokens(self, access_token: str, refresh_token: str, access_expires_at: str = "") -> Credentials:
        with self._lock:
            current = self.load()
            if current is None:
                raise CredentialStoreError("Device is not paired")
            updated = replace(
                current,
                access_token=access_token,
                refresh_token=refresh_token,
                access_expires_at=access_expires_at or "",
            )
            self._backend.set("refresh_token", updated.refresh_token)
            self._backend.set("access_token", updated.access_token)
            self._backend.set("access_expires_at", updated.access_expires_at)
            self._cache = updated
            return updated

    def wipe(self) -> None:
        with self._lock:
            errors: list[Exception] = []
            for key in SECRET_KEYS:
                try:
                    self._backend.delete(key)
                except CredentialStoreError as exc:
                    errors.append(exc)
            self._cache = None
            self._loaded = True
            log.info("Device credentials wiped from credential store")
            if errors:
                raise errors[0]
