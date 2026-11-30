from __future__ import annotations

import os
import sys
import threading
import time
from collections.abc import Callable, Iterator
from pathlib import Path
from typing import Any

import pytest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))
sys.path.insert(0, str(Path(__file__).resolve().parent))

from akdh_vps.api import ApiClient  # noqa: E402
from akdh_vps.config import CredentialStore, LocalConfig, get_paths  # noqa: E402
from mock_server import MockState, MockWebsite  # noqa: E402
from page_server import PageServer  # noqa: E402


def wait_for(pred: Callable[[], Any], timeout: float = 30.0, interval: float = 0.05, what: str = "condition") -> Any:
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        value = pred()
        if value:
            return value
        time.sleep(interval)
    raise AssertionError(f"timed out after {timeout}s waiting for {what}")


def browser_available() -> bool:
    if os.path.exists("/opt/google/chrome/chrome"):
        return True
    try:
        from playwright.sync_api import sync_playwright

        with sync_playwright() as p:
            return os.path.exists(p.chromium.executable_path)
    except Exception:
        return False


requires_browser = pytest.mark.skipif(not browser_available(), reason="no Chrome / Playwright Chromium installed")


@pytest.fixture
def home(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    monkeypatch.setenv("AKDH_VPS_HOME", str(tmp_path))
    for var in ("AKDH_VPS_CONFIG_DIR", "AKDH_VPS_STATE_DIR", "AKDH_VPS_LOG_DIR"):
        monkeypatch.delenv(var, raising=False)
    return tmp_path


@pytest.fixture
def mock() -> Iterator[MockWebsite]:
    site = MockWebsite(MockState()).start()
    yield site
    site.stop()


@pytest.fixture(scope="session")
def pages() -> Iterator[PageServer]:
    srv = PageServer().start()
    yield srv
    srv.stop()


def fast_api_factory(server: str, store: CredentialStore, stop: threading.Event, on_lost: Callable[..., None]) -> ApiClient:
    return ApiClient(
        server,
        store,
        stop_event=stop,
        on_auth_lost=on_lost,
        backoff_base=0.05,
        backoff_cap=0.3,
        timeout=(2.0, 15.0),
        max_retries=2,
    )


@pytest.fixture
def paired(home: Path, mock: MockWebsite) -> CredentialStore:
    paths = get_paths()
    store = CredentialStore(paths.credentials_file)
    ApiClient(mock.url, store).pair("ABCD-EFGH", "test-vps", "host", "Ubuntu 24.04", "f" * 64)
    return store


class WorkerRunner:
    def __init__(self, worker: Any) -> None:
        self.worker = worker
        self.code: int | None = None
        self.thread = threading.Thread(target=self._run, name="worker-main", daemon=True)

    def _run(self) -> None:
        self.code = self.worker.run()

    def start(self) -> WorkerRunner:
        self.thread.start()
        return self

    def stop(self, timeout: float = 60) -> int | None:
        self.worker.request_exit(0)
        self.thread.join(timeout)
        assert not self.thread.is_alive(), "worker did not stop"
        return self.code

    def join(self, timeout: float = 60) -> int | None:
        self.thread.join(timeout)
        return self.code


@pytest.fixture
def make_worker(home: Path, mock: MockWebsite) -> Iterator[Callable[..., Any]]:
    from akdh_vps.worker import Worker

    runners: list[WorkerRunner] = []

    def _make(start: bool = True, **overrides: Any) -> Any:
        cfg = LocalConfig(
            server_url=mock.url,
            pause_poll_seconds=0.2,
            job_poll_seconds=0.1,
            offline_backoff_cap=0.5,
            screenshot_format="png",
            browser_timeout_seconds=20,
        )
        for k, v in overrides.items():
            setattr(cfg, k, v)
        cfg.validate()
        worker = Worker(get_paths(), cfg, allow_root=True, api_factory=fast_api_factory)
        runner = WorkerRunner(worker)
        runners.append(runner)
        if start:
            runner.start()
        return runner

    yield _make
    for r in runners:
        if r.thread.is_alive():
            r.stop()
