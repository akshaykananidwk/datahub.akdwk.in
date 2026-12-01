"""Health check reports a Playwright driver that cannot start (real case: libatomic1 missing on a
minimal Contabo Ubuntu 24.04 image surfaced only as 'Browser crashed')."""

from __future__ import annotations

import os
import stat

from akdh_vps import telemetry


def test_driver_check_ok_on_this_host():
    r = telemetry.playwright_driver_check()
    assert r["driver_ok"] is True and r["node"].startswith("v")


def test_driver_check_reports_missing_library(tmp_path, monkeypatch):
    fake = tmp_path / "node"
    fake.write_text("#!/bin/sh\necho \"node: error while loading shared libraries: libatomic.so.1: cannot open shared object file\" >&2\nexit 127\n")
    fake.chmod(fake.stat().st_mode | stat.S_IEXEC)
    import playwright._impl._driver as drv

    monkeypatch.setattr(drv, "compute_driver_executable", lambda: (str(fake), "cli.js"))
    r = telemetry.playwright_driver_check()
    assert r["driver_ok"] is False
    assert "libatomic.so.1" in r["driver_error"] and "apt-get install -y libatomic1" in r["driver_error"]
    assert os.path.exists(fake)
