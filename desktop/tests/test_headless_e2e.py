"""Run the real CLI in a subprocess: --pair + --headless, process a job, stop on SIGTERM."""

import json
import os
import signal
import subprocess
import sys
from pathlib import Path

import pytest

from tests.conftest import wait_until
from tests.mock_server import make_items

ROOT = Path(__file__).resolve().parent.parent


@pytest.mark.skipif(sys.platform == "win32", reason="uses POSIX signals")
def test_headless_pair_process_and_stop(server, tmp_path, isolated_home):
    keyring_file = tmp_path / "keyring.json"
    env = dict(os.environ, AKDH_HOME=str(isolated_home), PYTHONPATH=str(ROOT),
               PYTHON_KEYRING_BACKEND="tests.fake_keyring.TestFileKeyring", AKDH_TEST_KEYRING_FILE=str(keyring_file))
    server.state.add_pairing_code("ABCD-EFGH")
    server.state.heartbeat_interval = 5
    job = server.state.add_job("Headless job", make_items(30), batch_size=10)
    proc = subprocess.Popen(
        [sys.executable, "-m", "akdatahub_agent", "--pair", "ABCD-EFGH", "--server", server.url, "--name", "Headless-PC", "--headless"],
        cwd=str(ROOT), env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True,
    )
    try:
        assert wait_until(lambda: job.status == "completed", timeout=30)
        assert wait_until(lambda: bool(server.state.devices) and server.state.device().heartbeats, timeout=10)
    finally:
        proc.send_signal(signal.SIGTERM)
        out, _ = proc.communicate(timeout=20)
    assert proc.returncode == 0, out
    assert "Paired as 'Headless-PC'" in out
    stored = json.loads(keyring_file.read_text())
    assert any(k.startswith("AKDataHub Desktop Agent/refresh_token") for k in stored)
    # nothing but settings + logs on disk, and no record data / secrets in them
    files = sorted(p.relative_to(isolated_home).as_posix() for p in isolated_home.rglob("*") if p.is_file())
    assert set(files) <= {"config.json", "agent.lock", "logs/agent.log"}, files
    disk = "".join((isolated_home / f).read_text(errors="ignore") for f in files)
    assert "sea breeze" not in disk.lower()
    for key, secret in stored.items():
        if key.split("|")[0].rsplit("/", 1)[1] in ("access_token", "refresh_token", "signing_secret"):
            assert secret not in disk  # device_id is an identifier, not a secret
