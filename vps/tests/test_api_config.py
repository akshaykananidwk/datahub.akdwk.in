import os
import stat
import threading
import time

import pytest

from akdh_vps import config as cfgmod
from akdh_vps.api import ApiError, DeviceRevokedError, NetworkError, backoff_delay, normalize_pairing_code
from akdh_vps.config import CredentialStore, get_paths
from akdh_vps.logsetup import redact
from conftest import fast_api_factory


def test_paths_default_and_overrides(monkeypatch, tmp_path):
    for v in ("AKDH_VPS_HOME", "AKDH_VPS_CONFIG_DIR", "AKDH_VPS_STATE_DIR", "AKDH_VPS_LOG_DIR"):
        monkeypatch.delenv(v, raising=False)
    p = get_paths()
    assert str(p.credentials_file) == "/etc/akdh-vps/credentials.json"
    assert str(p.current_job_file) == "/var/lib/akdh-vps/current_job.json"
    assert str(p.update_browser_flag) == "/var/lib/akdh-vps/update-browser.request"
    assert str(p.log_file) == "/var/log/akdh-vps/worker.log"
    monkeypatch.setenv("AKDH_VPS_HOME", str(tmp_path))
    p = get_paths()
    assert p.config_file == tmp_path / "etc" / "config.json"
    monkeypatch.setenv("AKDH_VPS_STATE_DIR", str(tmp_path / "s2"))
    assert get_paths().state_dir == tmp_path / "s2"


def test_server_url_normalisation():
    assert cfgmod.normalize_server_url("https://datahub.akdwk.in/") == "https://datahub.akdwk.in"
    assert cfgmod.normalize_server_url("https://datahub.akdwk.in/api/v1") == "https://datahub.akdwk.in"
    assert cfgmod.api_base_url("http://127.0.0.1:8080") == "http://127.0.0.1:8080/api/v1"
    for bad in ("http://datahub.akdwk.in", "ftp://x", "https://u:p@x.com", "https://x.com/?a=1", ""):
        with pytest.raises(ValueError):
            cfgmod.normalize_server_url(bad)


def test_pairing_code_normalisation():
    assert normalize_pairing_code("abcd efgh") == "ABCD-EFGH"
    with pytest.raises(ValueError):
        normalize_pairing_code("ABCD-EFG1")  # 1 is ambiguous / not in alphabet


def test_pair_stores_credentials_mode_600(paired, home):
    path = get_paths().credentials_file
    mode = stat.S_IMODE(os.stat(path).st_mode)
    assert mode == 0o600
    creds = paired.load()
    assert creds is not None and len(creds.signing_key()) == 32
    assert "access" not in repr(creds) and creds.access_token not in repr(creds)


def test_signed_requests_and_refresh_rotation(paired, mock):
    api = fast_api_factory(mock.url, paired, threading.Event(), lambda e: None)
    api.heartbeat({"agent_version": "1.0.0"})
    dev = mock.state.only_device()
    assert mock.state.signature_failures == 0
    # expire the access token server-side -> token_expired -> refresh -> retry
    old_refresh = dev.refresh_token
    dev.access_exp = time.time() - 1
    api.heartbeat({"agent_version": "1.0.0"})
    assert mock.state.refresh_calls == 1 and dev.refresh_token != old_refresh
    assert paired.load().refresh_token == dev.refresh_token


def test_refresh_is_single_flight(paired, mock):
    api = fast_api_factory(mock.url, paired, threading.Event(), lambda e: None)
    dev = mock.state.only_device()
    dev.access_exp = time.time() - 1
    errors = []

    def hb():
        try:
            api.heartbeat({"agent_version": "1.0.0"})
        except Exception as exc:  # pragma: no cover
            errors.append(exc)

    threads = [threading.Thread(target=hb) for _ in range(8)]
    for t in threads:
        t.start()
    for t in threads:
        t.join()
    assert not errors
    assert mock.state.refresh_calls == 1  # concurrent threads never rotate twice
    assert not dev.revoked


def test_revocation_wipes_credentials(paired, mock):
    lost = []
    api = fast_api_factory(mock.url, paired, threading.Event(), lost.append)
    mock.state.only_device().revoked = True
    with pytest.raises(DeviceRevokedError):
        api.heartbeat({})
    assert paired.load() is None
    assert not get_paths().credentials_file.exists()
    assert lost and lost[0].code == "device_revoked"


def test_offline_detection_and_backoff(paired, mock):
    api = fast_api_factory(mock.url, paired, threading.Event(), lambda e: None)
    api.heartbeat({})
    assert api.online is True
    mock.stop()
    t0 = time.monotonic()
    with pytest.raises(NetworkError):
        api.heartbeat({}, retries=2)
    assert api.online is False
    assert time.monotonic() - t0 < 5
    mock.start()
    api.heartbeat({})
    assert api.online is True


def test_backoff_jitter_bounds():
    vals = [backoff_delay(5, 1.0, 10.0) for _ in range(200)]
    assert all(0 <= v <= 10.0 for v in vals) and len(set(vals)) > 100
    assert backoff_delay(3, 1.0, 60.0, rng=lambda: 1.0) == 4.0


def test_api_error_codes(paired, mock):
    api = fast_api_factory(mock.url, paired, threading.Event(), lambda e: None)
    with pytest.raises(ApiError) as ei:
        api.progress(999, {"step": "launch"})
    assert ei.value.http_status == 404
    assert api.get_config()["allowed_domains"] == ["127.0.0.1"]


def test_credential_wipe_and_atomic_write(home):
    store = CredentialStore(get_paths().credentials_file)
    store.save(cfgmod.Credentials("d", "a" * 10, "r" * 10, "AAAA", ""))
    store.update_tokens("b" * 10, "s" * 10, "2030-01-01T00:00:00Z")
    assert store.load().access_token == "b" * 10
    assert stat.S_IMODE(os.stat(store.path).st_mode) == 0o600
    store.wipe()
    assert not store.path.exists()
    store.wipe()  # idempotent


def test_log_redaction():
    text = redact('Authorization: Bearer abc.DEF-123 {"refresh_token": "xyz", "signing_secret":"q"} code ABCD-EFGH')
    assert "abc.DEF" not in text and "xyz" not in text and '"q"' not in text and "ABCD-EFGH" not in text
