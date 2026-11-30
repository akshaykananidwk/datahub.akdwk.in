from __future__ import annotations

import os
import sys
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT))
os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")

from akdatahub_agent.api_client import ApiClient  # noqa: E402
from akdatahub_agent.credentials import CredentialStore, MemorySecretBackend  # noqa: E402
from tests.mock_server import MockServer  # noqa: E402


@pytest.fixture(autouse=True)
def isolated_home(tmp_path, monkeypatch):
    home = tmp_path / "akdh-home"
    monkeypatch.setenv("AKDH_HOME", str(home))
    return home


@pytest.fixture(autouse=True)
def reset_logging():
    yield
    import logging

    root = logging.getLogger()
    for handler in list(root.handlers):
        if getattr(handler, "_akdh", False):
            root.removeHandler(handler)
            handler.close()


@pytest.fixture
def server():
    srv = MockServer().start()
    yield srv
    srv.stop()


@pytest.fixture
def backend():
    return MemorySecretBackend()


@pytest.fixture
def store(backend):
    return CredentialStore(backend)


class SleepRecorder:
    def __init__(self) -> None:
        self.calls: list[float] = []

    def __call__(self, seconds: float) -> None:
        self.calls.append(seconds)


@pytest.fixture
def sleeps():
    return SleepRecorder()


def make_client(url: str, store: CredentialStore, sleeps=None, **kw) -> ApiClient:
    kw.setdefault("timeout", (2.0, 5.0))
    kw.setdefault("backoff_base", 0.01)
    kw.setdefault("backoff_cap", 0.05)
    return ApiClient(url, store, sleep=sleeps, **kw)


@pytest.fixture
def client(server, store, sleeps):
    return make_client(server.url, store, sleeps)


@pytest.fixture
def paired(server, client):
    code = server.state.add_pairing_code("ABCD-EFGH")
    client.pair(code, "Test-PC", "host", "Linux", "f" * 64)
    return client


def wait_until(predicate, timeout: float = 10.0, interval: float = 0.01) -> bool:
    import time

    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        if predicate():
            return True
        time.sleep(interval)
    return bool(predicate())


FAST_WORKER = dict(idle_poll=0.05, paused_poll=0.05, empty_batch_poll=0.05, error_retry_delay=0.01, network_retry_delay=0.05)
FAST_HEARTBEAT = dict(reconnect_min=0.02, reconnect_max=0.05)


def fast_client_factory(url, store, stop, on_auth_lost):
    return ApiClient(url, store, stop_event=stop, on_auth_lost=on_auth_lost, backoff_base=0.01, backoff_cap=0.02,
                     max_retries=1, timeout=(2.0, 5.0))


@pytest.fixture
def runtime(server, tmp_path, store):
    from akdatahub_agent.config import ConfigStore
    from akdatahub_agent.runtime import AgentRuntime

    rt = AgentRuntime(ConfigStore(tmp_path / "config.json"), store, client_factory=fast_client_factory,
                      worker_options=FAST_WORKER, heartbeat_options=FAST_HEARTBEAT, manage_startup=False)
    yield rt
    rt.stop(timeout=5)
