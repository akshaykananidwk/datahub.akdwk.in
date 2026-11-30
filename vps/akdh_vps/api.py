"""Signed HTTP client for the AK DataHub device + VPS API.

Implements docs/AGENT_PROTOCOL.md (pairing, signing, refresh rotation,
heartbeat, command acks, revocation) and the ``/vps/jobs/*`` endpoints of
docs/VPS_PROTOCOL.md.

* HMAC-SHA256 signature with a fresh timestamp + nonce on every attempt
* access-token refresh on expiry / ``token_expired`` - single-flight, so two
  threads never rotate the refresh token concurrently
* ``device_revoked`` (or a rejected refresh) wipes credentials and raises
* 429 honours ``Retry-After``; network errors / 5xx use exponential backoff
  with full jitter; after ``max_retries`` a :class:`NetworkError` is raised and
  the client reports itself offline until the next successful request
* TLS is always verified; redirects are never followed

Nothing in this module logs tokens, secrets or request / response bodies.
"""

from __future__ import annotations

import email.utils
import hashlib
import json
import logging
import platform
import random
import socket
import threading
import time
from collections.abc import Callable
from dataclasses import dataclass
from datetime import datetime, timezone
from pathlib import Path
from typing import Any
from urllib.parse import urlencode, urlsplit

import requests

from . import __version__, signing
from .config import LOOPBACK_HOSTS, CredentialStore, CredentialStoreError, Credentials, api_base_url

log = logging.getLogger(__name__)

PAIR_PATH = "/devices/pair"
REFRESH_PATH = "/devices/refresh"
SIGNATURE_ERRORS = frozenset({"invalid_signature", "clock_skew", "replay_detected", "invalid_nonce", "unknown_device"})
PAIRING_ALPHABET = frozenset("ABCDEFGHIJKLMNOPQRSTUVWXYZ23456789")


# ---------------------------------------------------------------------- errors


class ApiError(Exception):
    """Server returned ``success: false`` or an unusable response."""

    def __init__(self, code: str, message: str = "", http_status: int | None = None) -> None:
        super().__init__(f"{code}: {message}" if message else code)
        self.code = code
        self.message = message
        self.http_status = http_status


class NetworkError(ApiError):
    """Server unreachable after all retries (DNS, TCP, TLS, timeout)."""

    def __init__(self, message: str) -> None:
        super().__init__("network_error", message)


class ServerError(ApiError):
    """5xx persisted after all retries."""


class RateLimitedError(ApiError):
    """429 persisted after all retries."""


class AuthError(ApiError):
    """Authentication failed; the device usually has to be re-paired."""


class NotPairedError(AuthError):
    def __init__(self) -> None:
        super().__init__("not_paired", "Device is not paired")


class DeviceRevokedError(AuthError):
    """Device revoked on the server. Local credentials have been wiped."""


class OperationCancelled(Exception):
    """The client's stop event was set while waiting to retry."""


def is_offline_error(exc: BaseException) -> bool:
    """Errors after which the worker should keep its state and retry later."""
    return isinstance(exc, (NetworkError, ServerError, RateLimitedError))


@dataclass(frozen=True)
class PairResult:
    device_id: str
    heartbeat_interval: int
    server_time: int | None


# --------------------------------------------------------------------- helpers


def parse_retry_after(value: str | None, now: float | None = None) -> float | None:
    if not value:
        return None
    value = value.strip()
    try:
        return max(0.0, float(value))
    except ValueError:
        pass
    try:
        dt = email.utils.parsedate_to_datetime(value)
    except (TypeError, ValueError):
        return None
    if dt.tzinfo is None:
        dt = dt.replace(tzinfo=timezone.utc)
    current = now if now is not None else time.time()
    return max(0.0, dt.timestamp() - current)


def parse_iso8601(value: str) -> float | None:
    if not value:
        return None
    try:
        dt = datetime.fromisoformat(value.strip().replace("Z", "+00:00"))
    except ValueError:
        return None
    if dt.tzinfo is None:
        dt = dt.replace(tzinfo=timezone.utc)
    return dt.timestamp()


def backoff_delay(attempt: int, base: float, cap: float, rng: Callable[[], float] = random.random) -> float:
    """Full-jitter exponential backoff: uniform(0, min(cap, base * 2**(attempt-1)))."""
    ceiling = min(cap, base * (2 ** max(0, attempt - 1)))
    return ceiling * rng()


def check_transport_url(url: str) -> None:
    parts = urlsplit(url)
    host = (parts.hostname or "").lower()
    if parts.scheme == "https" and host:
        return
    if parts.scheme == "http" and host in LOOPBACK_HOSTS:
        return
    raise ApiError("insecure_url", "Only https:// URLs are allowed")


def normalize_pairing_code(code: str) -> str:
    """Upper-case, drop spaces/hyphens, validate, and format as XXXX-XXXX."""
    compact = "".join(ch for ch in (code or "").upper() if ch not in " -\t")
    if len(compact) != 8 or any(ch not in PAIRING_ALPHABET for ch in compact):
        raise ValueError("Pairing code must be 8 characters (A-Z, 2-9), e.g. ABCD-EFGH")
    return f"{compact[:4]}-{compact[4:]}"


def machine_fingerprint() -> str:
    """sha256 of stable machine identifiers (machine-id + hostname)."""
    parts = [socket.gethostname()]
    for candidate in ("/etc/machine-id", "/var/lib/dbus/machine-id"):
        try:
            parts.append(Path(candidate).read_text(encoding="utf-8").strip())
            break
        except OSError:
            continue
    return hashlib.sha256("|".join(parts).encode("utf-8")).hexdigest()


def default_user_agent() -> str:
    # This is the API client's own UA (worker -> website), not the browser's.
    return f"AKDataHubVPSWorker/{__version__} ({platform.system()} {platform.release()})"


# ---------------------------------------------------------------------- client


class ApiClient:
    def __init__(
        self,
        server_url: str,
        store: CredentialStore,
        *,
        session: requests.Session | None = None,
        timeout: tuple[float, float] = (10.0, 30.0),
        max_retries: int = 4,
        max_rate_limit_retries: int = 5,
        backoff_base: float = 1.0,
        backoff_cap: float = 60.0,
        max_retry_after: float = 300.0,
        stop_event: threading.Event | None = None,
        clock: Callable[[], float] = time.time,
        on_auth_lost: Callable[[AuthError], None] | None = None,
    ) -> None:
        self.server_url = server_url
        self.base_url = api_base_url(server_url)
        self.store = store
        self.session = session or requests.Session()
        self.session.headers["User-Agent"] = default_user_agent()
        self.timeout = timeout
        self.max_retries = max_retries
        self.max_rate_limit_retries = max_rate_limit_retries
        self.backoff_base = backoff_base
        self.backoff_cap = backoff_cap
        self.max_retry_after = max_retry_after
        self.stop_event = stop_event or threading.Event()
        self._clock = clock
        self.on_auth_lost = on_auth_lost
        self._refresh_lock = threading.Lock()
        self._offset_lock = threading.Lock()
        self._clock_offset = 0.0
        self._state_lock = threading.Lock()
        self._online: bool | None = None
        self.last_success_at: float | None = None
        self.refresh_count = 0

    # ------------------------------------------------------------ status

    @property
    def online(self) -> bool | None:
        """``None`` before the first request, then whether the last one reached the server."""
        with self._state_lock:
            return self._online

    def _set_online(self, value: bool) -> None:
        with self._state_lock:
            if self._online is not value:
                if value:
                    log.info("Server reachable (online)")
                else:
                    log.warning("Server unreachable (offline)")
            self._online = value
            if value:
                self.last_success_at = time.time()

    # -------------------------------------------------------------- time

    def now(self) -> int:
        with self._offset_lock:
            return int(self._clock() + self._clock_offset)

    def note_server_time(self, server_time: Any) -> None:
        """Track the server clock so signed timestamps stay within +-300 s."""
        try:
            st = float(server_time)
        except (TypeError, ValueError):
            return
        drift = st - self._clock()
        with self._offset_lock:
            if abs(drift - self._clock_offset) > 2:
                self._clock_offset = drift
                if abs(drift) > 60:
                    log.warning("Local clock differs from server by %.0f s; compensating", drift)

    def _sleep(self, seconds: float) -> None:
        if seconds > 0:
            self.stop_event.wait(seconds)
        if self.stop_event.is_set():
            raise OperationCancelled()

    # ------------------------------------------------------------ pairing

    def pair(self, pairing_code: str, device_name: str, hostname: str, os_name: str, fingerprint: str) -> PairResult:
        body = {
            "pairing_code": normalize_pairing_code(pairing_code),
            "device_name": device_name.strip()[:100],
            "hostname": hostname,
            "os": os_name,
            "agent_version": __version__,
            "machine_fingerprint": fingerprint,
        }
        data = self._send("POST", PAIR_PATH, body, mode="unsigned")
        try:
            creds = Credentials(
                device_id=str(data["device_id"]),
                access_token=str(data["access_token"]),
                refresh_token=str(data["refresh_token"]),
                signing_secret=str(data["signing_secret"]),
                access_expires_at=str(data.get("access_expires_at") or ""),
                server_url=self.server_url,
            )
        except KeyError as exc:
            raise ApiError("bad_response", f"Pairing response missing {exc.args[0]}") from exc
        creds.signing_key()  # validate base64 before persisting
        self.store.save(creds)
        self.note_server_time(data.get("server_time"))
        log.info("Paired successfully as device %s", creds.device_id)
        try:
            interval = int(data.get("heartbeat_interval") or 30)
        except (TypeError, ValueError):
            interval = 30
        st = data.get("server_time")
        return PairResult(creds.device_id, interval, int(st) if isinstance(st, (int, float)) else None)

    # -------------------------------------------------------- device API

    def request(
        self,
        method: str,
        path: str,
        body: dict[str, Any] | None = None,
        query: dict[str, Any] | None = None,
        *,
        retries: int | None = None,
    ) -> dict[str, Any]:
        """Signed + authenticated request. Returns the envelope's ``data``.

        ``retries`` overrides ``max_retries`` (network / 5xx) for this call.
        """
        return self._send(method, path, body, query=query, mode="auth", retries=retries)

    def heartbeat(self, payload: dict[str, Any], retries: int | None = None) -> dict[str, Any]:
        data = self.request("POST", "/devices/heartbeat", payload, retries=retries)
        self.note_server_time(data.get("server_time"))
        return data

    def ack_command(self, command_id: int | str, status: str, message: str | None = None) -> dict[str, Any]:
        body: dict[str, Any] = {"status": status}
        if message:
            body["message"] = message[:500]
        return self.request("POST", f"/devices/commands/{command_id}/ack", body)

    def device_status(self) -> dict[str, Any]:
        return self.request("GET", "/devices/status")

    def refresh_tokens(self) -> None:
        creds = self.store.load()
        if creds is None:
            raise NotPairedError()
        self._refresh(creds.access_token)

    # ----------------------------------------------------------- VPS API

    def claim_job(self, active_job_ids: list[int | str] | None = None, retries: int | None = None) -> dict[str, Any] | None:
        """``active_job_ids``: jobs this worker process is running right now ([] when idle).
        The server first re-hands any job it holds for this VPS that is not in the list."""
        body = {"active_job_ids": list(active_job_ids or [])}
        data = self.request("POST", "/vps/jobs/next", body, retries=retries)
        job = data.get("job")
        return job if isinstance(job, dict) else None

    def get_config(self, retries: int | None = None) -> dict[str, Any]:
        """``GET /vps/config`` -> the same config object the heartbeat returns."""
        data = self.request("GET", "/vps/config", retries=retries)
        cfg = data.get("config")
        return cfg if isinstance(cfg, dict) else {}

    def progress(self, job_id: int | str, payload: dict[str, Any], retries: int | None = None) -> dict[str, Any]:
        return self.request("POST", f"/vps/jobs/{job_id}/progress", payload, retries=retries)

    def upload_screenshot(self, job_id: int | str, payload: dict[str, Any], retries: int | None = None) -> dict[str, Any]:
        return self.request("POST", f"/vps/jobs/{job_id}/screenshot", payload, retries=retries)

    def complete_job(self, job_id: int | str, result: dict[str, Any], duration_ms: int, retries: int | None = None) -> dict[str, Any]:
        body = {"result": result, "duration_ms": int(duration_ms)}
        return self.request("POST", f"/vps/jobs/{job_id}/complete", body, retries=retries)

    def fail_job(self, job_id: int | str, error: str, retryable: bool, retries: int | None = None) -> dict[str, Any]:
        body = {"error": error[:1000], "retryable": bool(retryable)}
        return self.request("POST", f"/vps/jobs/{job_id}/fail", body, retries=retries)

    # --------------------------------------------------------- internals

    def _auth_lost(self, err: AuthError) -> AuthError:
        if self.on_auth_lost is not None:
            try:
                self.on_auth_lost(err)
            except Exception:  # pragma: no cover - callback must never break the client
                log.exception("on_auth_lost callback failed")
        return err

    def _wipe(self) -> None:
        try:
            self.store.wipe()
        except CredentialStoreError:
            log.exception("Failed to wipe credentials")

    def _build_headers(self, creds: Credentials | None, method: str, path: str, body: bytes, mode: str) -> dict[str, str]:
        headers = {"Content-Type": "application/json", "Accept": "application/json"}
        if mode == "unsigned":
            return headers
        assert creds is not None
        ts = self.now()
        nonce = signing.new_nonce()
        headers.update(
            {
                "X-Device-Id": creds.device_id,
                "X-Timestamp": str(ts),
                "X-Nonce": nonce,
                "X-Signature": signing.sign(creds.signing_key(), method, path, ts, nonce, body),
            }
        )
        if mode == "auth":
            headers["Authorization"] = f"Bearer {creds.access_token}"
        return headers

    def _token_needs_refresh(self, creds: Credentials) -> bool:
        exp = parse_iso8601(creds.access_expires_at)
        return exp is not None and self.now() >= exp - 30

    def _send(
        self,
        method: str,
        path: str,
        body: dict[str, Any] | None,
        *,
        query: dict[str, Any] | None = None,
        mode: str,  # "auth" | "refresh" (signed, no bearer) | "unsigned"
        retries: int | None = None,
    ) -> dict[str, Any]:
        method = method.upper()
        max_retries = self.max_retries if retries is None else max(0, retries)
        if query:
            path = f"{path}?{urlencode(query)}"
        raw = b"" if body is None else json.dumps(body, separators=(",", ":"), ensure_ascii=False).encode("utf-8")
        url = self.base_url + path
        check_transport_url(url)
        short_path = path.split("?")[0]

        net_attempts = 0
        rate_attempts = 0
        refreshed = False
        skew_retried = False
        replay_retried = False

        while True:
            if self.stop_event.is_set():
                raise OperationCancelled()
            creds: Credentials | None = None
            if mode != "unsigned":
                creds = self.store.load()
                if creds is None:
                    raise NotPairedError()
                if mode == "auth" and not refreshed and self._token_needs_refresh(creds):
                    self._refresh(creds.access_token)
                    refreshed = True
                    continue
            headers = self._build_headers(creds, method, path, raw, mode)
            try:
                resp = self.session.request(
                    method,
                    url,
                    data=raw if body is not None else None,
                    headers=headers,
                    timeout=self.timeout,
                    verify=True,
                    allow_redirects=False,
                )
            except (requests.ConnectionError, requests.Timeout) as exc:
                net_attempts += 1
                if net_attempts > max_retries:
                    self._set_online(False)
                    raise NetworkError(f"{method} {short_path} failed: {type(exc).__name__}") from exc
                delay = backoff_delay(net_attempts, self.backoff_base, self.backoff_cap)
                log.info("Network error on %s (%s); retry %d in %.1fs", short_path, type(exc).__name__, net_attempts, delay)
                self._sleep(delay)
                continue

            status = resp.status_code
            payload = _parse_envelope(resp)
            error = payload.get("error") if isinstance(payload.get("error"), dict) else {}
            code = str(error.get("code") or "") if error else ""
            message = str(error.get("message") or "") if error else ""

            if status == 429:
                self._set_online(True)
                rate_attempts += 1
                if rate_attempts > self.max_rate_limit_retries:
                    raise RateLimitedError(code or "rate_limited", message, status)
                wait = parse_retry_after(resp.headers.get("Retry-After"))
                if wait is None:
                    wait = backoff_delay(rate_attempts, self.backoff_base * 2, self.backoff_cap) + 1
                wait = min(wait, self.max_retry_after)
                log.warning("Rate limited by server; waiting %.0fs", wait)
                self._sleep(wait)
                continue

            if status >= 500:
                net_attempts += 1
                if net_attempts > max_retries:
                    self._set_online(False)
                    raise ServerError(code or "server_error", message or f"HTTP {status}", status)
                delay = backoff_delay(net_attempts, self.backoff_base, self.backoff_cap)
                log.info("Server error HTTP %d on %s; retry %d in %.1fs", status, short_path, net_attempts, delay)
                self._sleep(delay)
                continue

            self._set_online(True)

            if payload.get("success") is True and 200 <= status < 300:
                data = payload.get("data")
                return data if isinstance(data, dict) else {}

            if not code:
                code = "bad_response" if 200 <= status < 300 else f"http_{status}"

            if code == "device_revoked":
                log.error("Server reports device revoked; wiping credentials")
                self._wipe()
                raise self._auth_lost(DeviceRevokedError(code, message or "Re-pair required", status))

            if (
                mode == "auth"
                and not refreshed
                and creds is not None
                and (code == "token_expired" or (status == 401 and code not in SIGNATURE_ERRORS))
            ):
                # token_expired -> rotate. Other 401s usually mean a request raced
                # another thread's rotation; the single-flight refresh then no-ops.
                self._refresh(creds.access_token)
                refreshed = True
                continue

            if code == "clock_skew" and not skew_retried:
                skew_retried = True
                server_time = _server_time_hint(payload, resp)
                if server_time is not None:
                    self.note_server_time(server_time)
                    continue

            if code == "replay_detected" and not replay_retried:
                replay_retried = True  # the next attempt uses a new nonce
                continue

            if status in (401, 403):
                raise AuthError(code, message, status)
            raise ApiError(code, message, status)

    def _refresh(self, stale_access_token: str) -> None:
        """Rotate tokens. Single-flight: if another thread already rotated
        (the stored access token changed) its result is reused."""
        with self._refresh_lock:
            creds = self.store.load()
            if creds is None:
                raise NotPairedError()
            if creds.access_token != stale_access_token:
                return
            log.info("Refreshing access token")
            try:
                data = self._send("POST", REFRESH_PATH, {"refresh_token": creds.refresh_token}, mode="refresh")
            except DeviceRevokedError:
                raise
            except AuthError as exc:
                log.error("Token refresh rejected (%s); re-pair required", exc.code)
                self._wipe()
                raise self._auth_lost(AuthError(exc.code, "Token refresh rejected; re-pair required", exc.http_status)) from exc
            except ApiError as exc:
                if exc.http_status is not None and 400 <= exc.http_status < 500:
                    log.error("Token refresh rejected (%s); re-pair required", exc.code)
                    self._wipe()
                    raise self._auth_lost(AuthError(exc.code, "Token refresh rejected; re-pair required", exc.http_status)) from exc
                raise
            access = data.get("access_token")
            refresh = data.get("refresh_token")
            if not access or not refresh:
                raise ApiError("bad_response", "Refresh response missing tokens")
            self.store.update_tokens(str(access), str(refresh), str(data.get("access_expires_at") or ""))
            self.note_server_time(data.get("server_time"))
            self.refresh_count += 1


def _parse_envelope(resp: requests.Response) -> dict[str, Any]:
    try:
        payload = resp.json()
    except ValueError:
        return {}
    return payload if isinstance(payload, dict) else {}


def _server_time_hint(payload: dict[str, Any], resp: requests.Response) -> float | None:
    for container in (payload.get("error"), payload.get("data")):
        if isinstance(container, dict) and isinstance(container.get("server_time"), (int, float)):
            return float(container["server_time"])
    date_header = resp.headers.get("Date")
    if date_header:
        try:
            dt = email.utils.parsedate_to_datetime(date_header)
            if dt.tzinfo is None:
                dt = dt.replace(tzinfo=timezone.utc)
            return dt.timestamp()
        except (TypeError, ValueError):
            return None
    return None
