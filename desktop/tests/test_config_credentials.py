import json
import sys

import pytest

from akdatahub_agent import paths, startup
from akdatahub_agent.config import AgentConfig, ConfigError, ConfigStore, api_base_url, normalize_server_url
from akdatahub_agent.credentials import CredentialStore, Credentials, CredentialStoreError, MemorySecretBackend
from akdatahub_agent.logging_setup import redact
from akdatahub_agent.single_instance import AlreadyRunningError, SingleInstance


def test_app_data_dir_override(isolated_home):
    assert paths.app_data_dir() == isolated_home
    assert paths.config_file() == isolated_home / "config.json"


def test_app_data_dir_platform_defaults(monkeypatch, tmp_path):
    monkeypatch.delenv("AKDH_HOME", raising=False)
    monkeypatch.setattr(sys, "platform", "win32")
    monkeypatch.setenv("APPDATA", str(tmp_path / "Roaming"))
    assert paths.app_data_dir() == tmp_path / "Roaming" / "AKDataHub"
    monkeypatch.setattr(sys, "platform", "linux")
    monkeypatch.setenv("XDG_CONFIG_HOME", str(tmp_path / "xdg"))
    assert paths.app_data_dir() == tmp_path / "xdg" / "AKDataHub"
    monkeypatch.delenv("XDG_CONFIG_HOME")
    monkeypatch.setenv("HOME", str(tmp_path))
    monkeypatch.setenv("USERPROFILE", str(tmp_path))  # Path.home() on Windows
    assert paths.app_data_dir().parts[-2:] == (".config", "AKDataHub")


def test_config_roundtrip_and_defaults(tmp_path):
    store = ConfigStore(tmp_path / "c" / "config.json")
    cfg = store.load()
    assert cfg.server_url == "https://datahub.akdwk.in" and cfg.heartbeat_interval == 30 and cfg.device_name
    cfg.start_minimized = True
    cfg.device_name = "Office-PC-1"
    store.save(cfg)
    loaded = store.load()
    assert loaded == cfg
    assert set(json.loads(store.path.read_text())) == {f for f in AgentConfig().to_dict()}


def test_corrupt_config_falls_back_to_defaults(tmp_path):
    path = tmp_path / "config.json"
    path.write_text("{not json")
    assert ConfigStore(path).load() == AgentConfig(device_name=ConfigStore(path).load().device_name)
    path.write_text(json.dumps({"heartbeat_interval": "abc", "server_url": "https://x.example", "access_token": "nope"}))
    cfg = ConfigStore(path).load()
    assert cfg.heartbeat_interval == 30 and cfg.server_url == "https://x.example"
    assert not hasattr(cfg, "access_token")


@pytest.mark.parametrize(
    "raw, expected",
    [
        ("datahub.akdwk.in", "https://datahub.akdwk.in"),
        ("https://DataHub.akdwk.in/", "https://datahub.akdwk.in"),
        ("https://datahub.akdwk.in/api/v1", "https://datahub.akdwk.in"),
        ("https://example.com/sub/api/v1/", "https://example.com/sub"),
        ("http://127.0.0.1:8080", "http://127.0.0.1:8080"),
        ("http://localhost", "http://localhost"),
    ],
)
def test_server_url_normalisation(raw, expected):
    assert normalize_server_url(raw) == expected


@pytest.mark.parametrize("raw", ["", "http://datahub.akdwk.in", "ftp://x", "https://x/?a=1", "https://"])
def test_server_url_rejected(raw):
    with pytest.raises(ConfigError):
        normalize_server_url(raw)


def test_api_base():
    assert api_base_url("https://datahub.akdwk.in") == "https://datahub.akdwk.in/api/v1"


def creds(**kw):
    import base64

    base = dict(device_id="dev-1", access_token="acc", refresh_token="ref", signing_secret=base64.b64encode(b"s" * 32).decode())
    base.update(kw)
    return Credentials(**base)


def test_credential_store_roundtrip_and_wipe():
    backend = MemorySecretBackend()
    store = CredentialStore(backend)
    assert store.load() is None
    store.save(creds())
    assert CredentialStore(backend).load() == creds()  # persisted in backend, not just cache
    store.update_tokens("acc2", "ref2", "2030-01-01T00:00:00Z")
    fresh = CredentialStore(backend).load()
    assert (fresh.access_token, fresh.refresh_token) == ("acc2", "ref2")
    store.wipe()
    assert store.load() is None and backend.snapshot() == {}


def test_credentials_repr_hides_secrets():
    text = repr(creds(access_token="TOPSECRET", refresh_token="R-SECRET"))
    assert "TOPSECRET" not in text and "R-SECRET" not in text


def test_invalid_signing_secret_rejected():
    with pytest.raises(CredentialStoreError):
        CredentialStore(MemorySecretBackend()).save(creds(signing_secret="***not-base64***"))


def test_keyring_backend_uses_keyring(monkeypatch):
    import keyring
    from keyring.backend import KeyringBackend

    class FakeKeyring(KeyringBackend):
        priority = 1
        data = {}

        def get_password(self, service, username):
            return self.data.get((service, username))

        def set_password(self, service, username, password):
            self.data[(service, username)] = password

        def delete_password(self, service, username):
            from keyring.errors import PasswordDeleteError

            if (service, username) not in self.data:
                raise PasswordDeleteError()
            del self.data[(service, username)]

    previous = keyring.get_keyring()
    keyring.set_keyring(FakeKeyring())
    try:
        from akdatahub_agent.credentials import KeyringSecretBackend

        store = CredentialStore(KeyringSecretBackend())
        store.save(creds())
        assert ("AKDataHub Desktop Agent/access_token", "agent") in FakeKeyring.data
        assert CredentialStore(KeyringSecretBackend()).load() == creds()
        store.wipe()
        store.wipe()  # idempotent
        assert FakeKeyring.data == {}
    finally:
        keyring.set_keyring(previous)


def test_startup_noop_off_windows():
    if sys.platform != "win32":
        assert not startup.is_enabled()
        startup.set_enabled(True)
        startup.disable()
        assert not startup.is_enabled()
    assert "--minimized" in startup.startup_command()


def test_single_instance(tmp_path):
    lock = tmp_path / "agent.lock"
    first = SingleInstance(lock)
    first.acquire()
    try:
        with pytest.raises(AlreadyRunningError):
            SingleInstance(lock).acquire()
    finally:
        first.release()
    with SingleInstance(lock):
        pass


def test_log_redaction():
    assert redact("Authorization: Bearer abc.def-123") == "Authorization: Bearer ***"
    assert "s3cr3t" not in redact("refresh_token=s3cr3t")
    assert "***" in redact("token " + "A" * 48)
    assert redact("Job 12 batch submitted: ok=24") == "Job 12 batch submitted: ok=24"


def test_cli_wipe_credentials(monkeypatch, capsys):
    from akdatahub_agent import main as main_mod

    backend = MemorySecretBackend()
    CredentialStore(backend).save(creds())
    monkeypatch.setattr("akdatahub_agent.credentials.KeyringSecretBackend", lambda: backend)
    assert main_mod.main(["--wipe-credentials"]) == 0
    assert backend.snapshot() == {}


def test_cli_headless_requires_pairing(monkeypatch, capsys):
    from akdatahub_agent import main as main_mod

    backend = MemorySecretBackend()
    monkeypatch.setattr("akdatahub_agent.credentials.KeyringSecretBackend", lambda: backend)
    assert main_mod.main(["--headless"]) == 2
    assert "not paired" in capsys.readouterr().out


def test_cli_pair_then_exit(server, monkeypatch, capsys):
    from akdatahub_agent import main as main_mod

    backend = MemorySecretBackend()
    monkeypatch.setattr("akdatahub_agent.credentials.KeyringSecretBackend", lambda: backend)
    server.state.add_pairing_code("ABCD-EFGH")
    code = main_mod.main(["--pair", "ABCD-EFGH", "--server", server.url, "--name", "CLI-PC"])
    assert code == 0
    assert "Paired as 'CLI-PC'" in capsys.readouterr().out
    assert backend.snapshot()["device_id"] == server.state.device().device_id
    cfg = json.loads(paths.config_file().read_text())
    assert cfg["device_name"] == "CLI-PC" and cfg["server_url"] == server.url
