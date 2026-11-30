import json
import os
import subprocess
import sys
from pathlib import Path

import pytest

from akdh_vps import EXIT_REFUSED
from akdh_vps.browser import BrowserManager, BrowserSettings, BrowserUnavailable, image_size
from akdh_vps.config import LocalConfig, get_paths

PKG_ROOT = Path(__file__).resolve().parents[1]


def _env(home: Path) -> dict:
    env = dict(os.environ)
    env["AKDH_VPS_HOME"] = str(home)
    env["PYTHONPATH"] = str(PKG_ROOT)
    return env


def test_worker_refuses_root(home, monkeypatch):
    from akdh_vps import worker as wmod

    monkeypatch.setattr(wmod.os, "geteuid", lambda: 0)
    w = wmod.Worker(get_paths(), LocalConfig(), allow_root=False)
    assert w.run() == EXIT_REFUSED == 2


def test_browser_refuses_root(monkeypatch):
    from akdh_vps import browser as bmod

    monkeypatch.setattr(bmod.os, "geteuid", lambda: 0)
    bm = BrowserManager(lambda: BrowserSettings(allow_root=False))
    try:
        with pytest.raises(BrowserUnavailable, match="root"):
            bm.start()
    finally:
        bm.shutdown()


@pytest.mark.skipif(os.geteuid() != 0, reason="needs root to exercise the real uid check")
@pytest.mark.parametrize("cmd", [["run"], ["pair", "--server", "https://x.example", "--code", "ABCD-EFGH"]])
def test_cli_refuses_root(home, cmd):
    p = subprocess.run([sys.executable, "-m", "akdh_vps", *cmd], env=_env(home), capture_output=True, text=True, timeout=60)
    assert p.returncode == EXIT_REFUSED
    assert "refusing" in p.stderr and "root" in p.stderr


def test_cli_pair_status_unpair(home, mock):
    env = _env(home)
    args = [sys.executable, "-m", "akdh_vps", "pair", "--server", mock.url, "--code", "abcd-efgh", "--name", "VPS 1", "--allow-root-for-tests"]
    p = subprocess.run(args, env=env, capture_output=True, text=True, timeout=60)
    assert p.returncode == 0, p.stderr
    assert "Paired as device" in p.stdout
    creds = home / "etc" / "credentials.json"
    assert oct(creds.stat().st_mode & 0o777) == "0o600"
    cfg = json.loads((home / "etc" / "config.json").read_text())
    assert cfg["server_url"] == mock.url and cfg["device_name"] == "VPS 1"
    # pairing code is never written to the log
    log = (home / "log" / "worker.log").read_text() if (home / "log" / "worker.log").exists() else ""
    assert "ABCD-EFGH" not in log and "ABCDEFGH" not in log
    p = subprocess.run([sys.executable, "-m", "akdh_vps", "status", "--json"], env=env, capture_output=True, text=True, timeout=60)
    st = json.loads(p.stdout)
    assert st["paired"] is True and st["device_id"]
    p = subprocess.run([sys.executable, "-m", "akdh_vps", "unpair"], env=env, capture_output=True, text=True, timeout=60)
    assert p.returncode == 0 and not creds.exists()


def test_cli_health_json(home, mock):
    from conftest import browser_available

    env = _env(home)
    (home / "etc").mkdir(parents=True, exist_ok=True)
    (home / "etc" / "config.json").write_text(json.dumps({"server_url": mock.url}))
    args = [sys.executable, "-m", "akdh_vps", "health", "--json", "--allow-root-for-tests"]
    if not browser_available():
        args.append("--no-browser")
    p = subprocess.run(args, env=env, capture_output=True, text=True, timeout=180)
    report = json.loads(p.stdout)
    assert report["checks"]["server"]["ok"] is True
    assert report["checks"]["credentials"]["ok"] is False
    if browser_available():
        assert report["checks"]["browser_launch"]["ok"] is True
        assert report["ok"] is True and p.returncode == 0
    p = subprocess.run(args + ["--require-paired"], env=env, capture_output=True, text=True, timeout=180)
    assert p.returncode == 1


def test_image_size_png_and_jpeg():
    png = bytes.fromhex("89504e470d0a1a0a0000000d49484452000005560000030008060000")
    assert image_size(png) == (1366, 768)
    jpeg = b"\xff\xd8\xff\xe0\x00\x10" + b"\x00" * 14 + b"\xff\xc0\x00\x11\x08\x03\x00\x05\x56\x03"
    assert image_size(jpeg) == (1366, 768)
    assert image_size(b"garbage") == (None, None)
