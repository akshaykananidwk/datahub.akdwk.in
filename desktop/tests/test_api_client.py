import base64
import socket
import threading
import time

import pytest
import requests

from akdatahub_agent import signing
from akdatahub_agent.api_client import (
    ApiClient,
    ApiError,
    AuthError,
    DeviceRevokedError,
    NetworkError,
    NotPairedError,
    OperationCancelled,
    RateLimitedError,
    ServerError,
    backoff_delay,
    normalize_pairing_code,
    parse_retry_after,
)
from akdatahub_agent.credentials import CredentialStore, MemorySecretBackend
from tests.conftest import make_client


# ------------------------------------------------------------------ pairing


def test_pair_stores_credentials_only_in_store(server, client, store, backend, isolated_home):
    server.state.add_pairing_code("WXYZ-2345")
    result = client.pair("wxyz 2345", "Office-PC-1", "DESKTOP-1", "Windows 11 Pro", "a" * 64)
    device = server.state.device()
    assert result.device_id == device.device_id
    assert result.heartbeat_interval == 30
    creds = store.load()
    assert creds.device_id == device.device_id
    assert creds.access_token == device.access_token
    assert creds.refresh_token == device.refresh_token
    assert base64.b64decode(creds.signing_secret) == device.secret
    assert set(backend.snapshot()) >= {"device_id", "access_token", "refresh_token", "signing_secret"}
    # nothing was written to the app data dir by pairing
    assert not isolated_home.exists() or not any(isolated_home.rglob("*"))
    # pairing request is unsigned and has the documented body
    req = server.state.requests[-1]
    assert req["path"] == "/devices/pair"
    assert "X-Signature" not in req["headers"] and "Authorization" not in req["headers"]


def test_pair_invalid_code(server, client, store):
    with pytest.raises(ApiError) as exc:
        client.pair("AAAA-BBBB", "pc", "h", "os", "f" * 64)
    assert exc.value.code == "invalid_pairing_code"
    assert store.load() is None


@pytest.mark.parametrize("code", ["ABCD-EFG", "ABCD-EFG1", "abcd_efgh", ""])
def test_pairing_code_validation(code):
    with pytest.raises(ValueError):
        normalize_pairing_code(code)


def test_pairing_code_normalisation():
    assert normalize_pairing_code("abcd efgh") == "ABCD-EFGH"
    assert normalize_pairing_code("ABCDEFGH") == "ABCD-EFGH"


def test_requires_pairing(client):
    with pytest.raises(NotPairedError):
        client.device_status()


# ----------------------------------------------------------------- signing


def test_signed_request_headers_and_signature(server, paired, store):
    paired.device_status()
    req = server.state.requests[-1]
    h = req["headers"]
    creds = store.load()
    assert h["Authorization"] == f"Bearer {creds.access_token}"
    assert h["X-Device-Id"] == creds.device_id
    assert h["Content-Type"] == "application/json"
    assert len(h["X-Nonce"]) == 32
    assert abs(int(h["X-Timestamp"]) - time.time()) < 5
    expected = signing.sign(creds.signing_key(), "GET", "/devices/status", h["X-Timestamp"], h["X-Nonce"], b"")
    assert h["X-Signature"] == expected


def test_query_string_is_signed(server, paired):
    server.state.update = {"available": False}
    assert paired.latest_update("1.0.0") == {"available": False}
    req = server.state.requests[-1]
    assert req["signed_path"] == "/agent/updates/latest?current=1.0.0"


def test_signature_covers_exact_body_bytes(server, paired):
    job = server.state.add_job("j", [])
    assert paired.claim_job()["id"] == job.id
    assert server.state.requests[-1]["body"] == b"{}"
    # non-ASCII body: the server recomputes the hash over the raw UTF-8 bytes
    paired.job_log(job.id, "info", "Dwarka – ünïcode ✓")
    req = server.state.requests[-1]
    assert "ünïcode".encode() in req["body"]
    assert job.logs[-1]["message"] == "Dwarka – ünïcode ✓"


def test_nonces_never_reused(server, paired):
    for _ in range(30):
        paired.device_status()
    nonces = [r["headers"]["X-Nonce"] for r in server.state.requests if "X-Nonce" in r["headers"]]
    assert len(nonces) == 30 and len(set(nonces)) == 30


def test_server_rejects_replayed_request(server, paired, store):
    paired.device_status()
    req = server.state.requests[-1]
    replay = requests.get(server.url + "/api/v1/devices/status", headers=req["headers"], timeout=5)
    assert replay.status_code == 401
    assert replay.json()["error"]["code"] == "replay_detected"


def test_tampered_signature_rejected(server, paired, store):
    creds = store.load()
    ts = str(int(time.time()))
    nonce = signing.new_nonce()
    sig = signing.sign(creds.signing_key(), "GET", "/devices/status", ts, nonce, b"")
    headers = {"Authorization": f"Bearer {creds.access_token}", "X-Device-Id": creds.device_id, "X-Timestamp": ts,
               "X-Nonce": nonce, "X-Signature": sig[:-1] + ("0" if sig[-1] != "0" else "1"), "Content-Type": "application/json"}
    resp = requests.get(server.url + "/api/v1/devices/status", headers=headers, timeout=5)
    assert resp.json()["error"]["code"] == "invalid_signature"


def test_clock_skew_is_compensated(server, paired):
    server.state.clock_offset = 1000  # server clock runs 1000 s ahead
    paired._clock_offset = 0
    data = paired.device_status()
    assert data["device_id"]
    codes = [r for r in server.state.requests if r["path"] == "/devices/status"]
    assert len(codes) == 2  # first rejected with clock_skew, then retried with corrected clock


# ----------------------------------------------------------------- refresh


def test_token_expired_triggers_refresh_and_retry(server, paired, store):
    old = store.load()
    server.state.expire_access_token()
    paired.device_status()
    new = store.load()
    assert server.state.refresh_calls == 1
    assert new.access_token != old.access_token
    assert new.refresh_token != old.refresh_token  # rotation
    assert new.signing_secret == old.signing_secret and new.device_id == old.device_id
    refresh_req = next(r for r in server.state.requests if r["path"] == "/devices/refresh")
    assert "Authorization" not in refresh_req["headers"]
    assert "X-Signature" in refresh_req["headers"]


def test_refresh_rotation_old_token_reuse_revokes(server, paired, store):
    old_refresh = store.load().refresh_token
    paired.refresh_tokens()
    assert store.load().refresh_token != old_refresh
    # an attacker replays the old refresh token -> server revokes the device
    backend = MemorySecretBackend()
    thief_store = CredentialStore(backend)
    thief_store.save(store.load().__class__(**{**store.load().__dict__, "refresh_token": old_refresh}))
    thief = make_client(server.url, thief_store)
    with pytest.raises(AuthError):
        thief.refresh_tokens()
    assert thief_store.load() is None  # thief's creds wiped locally too
    assert server.state.device().revoked
    with pytest.raises(DeviceRevokedError):
        paired.device_status()
    assert store.load() is None


def test_proactive_refresh_when_expiry_passed(server, paired, store):
    creds = store.load()
    store.update_tokens(creds.access_token, creds.refresh_token, "2000-01-01T00:00:00Z")
    paired.device_status()
    assert server.state.refresh_calls == 1
    assert [r["path"] for r in server.state.requests].count("/devices/status") == 1


def test_concurrent_token_expired_refreshes_once(server, paired, store):
    server.state.expire_access_token()
    errors = []

    def call():
        try:
            paired.device_status()
        except Exception as exc:  # pragma: no cover - reported below
            errors.append(exc)

    threads = [threading.Thread(target=call) for _ in range(6)]
    for t in threads:
        t.start()
    for t in threads:
        t.join(10)
    assert not errors
    assert server.state.refresh_calls == 1
    assert not server.state.device().revoked


def test_refresh_rejected_wipes_and_requires_repair(server, paired, store):
    lost = []
    paired.on_auth_lost = lost.append
    server.state.device().refresh_token = "server-side-changed"
    server.state.expire_access_token()
    with pytest.raises(AuthError):
        paired.device_status()
    assert store.load() is None
    assert lost and lost[0].code == "invalid_refresh_token"


# ----------------------------------------------------------------- revoked


def test_device_revoked_wipes_credentials(server, paired, store):
    lost = []
    paired.on_auth_lost = lost.append
    server.state.device().revoked = True
    with pytest.raises(DeviceRevokedError) as exc:
        paired.heartbeat({"agent_version": "1.0.0"})
    assert exc.value.http_status == 403
    assert store.load() is None
    assert isinstance(lost[0], DeviceRevokedError)
    with pytest.raises(NotPairedError):
        paired.device_status()


# ---------------------------------------------------- rate limit / retries


def test_429_honours_retry_after(server, paired, sleeps):
    server.state.inject("/devices/status", 429, {"Retry-After": "7"}, times=2)
    assert paired.device_status()["device_id"]
    assert sleeps.calls[:2] == [7.0, 7.0]


def test_429_gives_up_after_limit(server, paired, sleeps):
    paired.max_rate_limit_retries = 2
    server.state.inject("/devices/status", 429, {"Retry-After": "1"}, times=5)
    with pytest.raises(RateLimitedError):
        paired.device_status()
    assert sleeps.calls == [1.0, 1.0]


def test_5xx_retried_with_backoff(server, paired, sleeps):
    server.state.inject("/devices/status", 503, times=2)
    assert paired.device_status()["device_id"]
    assert len(sleeps.calls) == 2
    assert all(0 <= s <= paired.backoff_cap for s in sleeps.calls)


def test_5xx_exhausted(server, paired, sleeps):
    paired.max_retries = 2
    server.state.inject("/devices/status", 500, times=10)
    with pytest.raises(ServerError):
        paired.device_status()
    assert len(sleeps.calls) == 2


def _closed_port() -> int:
    s = socket.socket()
    s.bind(("127.0.0.1", 0))
    port = s.getsockname()[1]
    s.close()
    return port


def test_network_errors_backoff_then_raise(store, sleeps):
    store.save(_fake_creds())
    client = make_client(f"http://127.0.0.1:{_closed_port()}", store, sleeps, max_retries=3)
    with pytest.raises(NetworkError):
        client.device_status()
    assert len(sleeps.calls) == 3
    assert store.load() is not None  # network errors never wipe credentials


def test_stop_event_cancels_retry_wait(store):
    store.save(_fake_creds())
    stop = threading.Event()
    stop.set()
    client = ApiClient(f"http://127.0.0.1:{_closed_port()}", store, stop_event=stop, backoff_base=0.01)
    with pytest.raises(OperationCancelled):
        client.device_status()


def test_backoff_has_jitter_and_cap():
    assert backoff_delay(1, 1, 60, rng=lambda: 1.0) == 1
    assert backoff_delay(4, 1, 60, rng=lambda: 1.0) == 8
    assert backoff_delay(10, 1, 60, rng=lambda: 1.0) == 60
    assert backoff_delay(3, 1, 60, rng=lambda: 0.5) == 2


def test_parse_retry_after():
    assert parse_retry_after("12") == 12
    assert parse_retry_after(None) is None
    assert parse_retry_after("Wed, 21 Oct 2015 07:28:00 GMT", now=1445412470) == 10


def test_https_required():
    with pytest.raises(ValueError):
        ApiClient("http://example.com", CredentialStore(MemorySecretBackend()))


def test_tls_verification_always_on(server, paired, monkeypatch):
    seen = []
    original = requests.Session.request

    def spy(self, method, url, **kw):
        seen.append(kw.get("verify"))
        return original(self, method, url, **kw)

    monkeypatch.setattr(requests.Session, "request", spy)
    paired.device_status()
    assert seen and all(v is True for v in seen)


def _fake_creds():
    from akdatahub_agent.credentials import Credentials

    return Credentials("dev", "acc", "ref", base64.b64encode(b"k" * 32).decode())
