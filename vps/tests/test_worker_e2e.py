"""End-to-end: real worker + REAL browser (Google Chrome, else Playwright Chromium)
against the mock website (signed protocol) and local test pages."""

from __future__ import annotations

import json
import struct
import threading
import time
import zlib

import pytest

from akdh_vps import EXIT_RESTART
from akdh_vps.config import get_paths
from conftest import requires_browser, wait_for
from mock_server import DropConnection

pytestmark = requires_browser


def assert_valid_png(data: bytes) -> tuple[int, int]:
    assert data[:8] == b"\x89PNG\r\n\x1a\n"
    pos, idat, width, height = 8, b"", 0, 0
    while pos < len(data):
        (length,) = struct.unpack(">I", data[pos : pos + 4])
        ctype = data[pos + 4 : pos + 8]
        chunk = data[pos + 8 : pos + 8 + length]
        (crc,) = struct.unpack(">I", data[pos + 8 + length : pos + 12 + length])
        assert zlib.crc32(ctype + chunk) & 0xFFFFFFFF == crc, f"bad CRC in {ctype!r}"
        if ctype == b"IHDR":
            width, height = struct.unpack(">II", chunk[:8])
        elif ctype == b"IDAT":
            idat += chunk
        pos += 12 + length
        if ctype == b"IEND":
            break
    raw = zlib.decompress(idat)
    assert len(raw) >= height * (width * 3 + 1)  # RGB(A) scanlines decoded
    return width, height


def job_done(job) -> bool:
    return job.status in ("completed", "failed")


# ----------------------------------------------------------------- happy path


def test_claim_navigate_screenshot_complete(paired, mock, pages, make_worker):
    job = mock.state.add_job("open_url", pages.url("/redirect"))
    runner = make_worker()
    wait_for(lambda: job_done(job), 60, what="job completion")
    assert job.status == "completed", job.fails
    assert job.complete_calls == 1 and job.complete_accepted == 1
    assert [p["step"] for p in job.progress] == job.steps
    assert [p["step_index"] for p in job.progress] == list(range(1, len(job.steps) + 1))
    assert all(p["steps_total"] == len(job.steps) for p in job.progress)
    r = job.result
    assert r["final_url"] == pages.url("/index.html")  # redirect followed
    assert r["http_status"] == 200 and r["title"] == "Test Page"
    assert isinstance(r["load_ms"], int) and r["load_ms"] >= 0
    assert r["page_state"] == "ok"
    assert len(job.screenshots) == 1
    shot = job.screenshots[0]
    assert shot["mime"] == "image/png" and shot["url"] == pages.url("/index.html")
    w, h = assert_valid_png(shot["data"])
    assert (w, h) == (shot["width"], shot["height"]) == (1366, 768)
    assert r["screenshot_ids"] == [shot["id"]]
    # heartbeats carry the VPS telemetry
    hb = mock.state.only_device().heartbeats[-1]
    assert hb["vps"]["browser_status"] in ("idle", "running", "starting")
    assert hb["vps"]["chrome_version"] and hb["vps"]["python_version"] and hb["vps"]["playwright_version"]
    for key in ("cpu_percent", "ram_percent", "ram_used_mb", "disk_percent", "uptime_seconds"):
        assert key in hb
    assert {"cpu_count", "ram_total_mb", "disk_total_gb"} <= set(hb["vps"])
    # claims always declare the active job ids
    assert all("active_job_ids" in c for c in mock.state.claims)
    # session cleaned up, state file removed
    wait_for(lambda: runner.worker.browser.open_sessions() == 0, 10, what="session closed")
    wait_for(lambda: not get_paths().current_job_file.exists(), 10, what="state cleared")
    assert runner.stop() == 0


def test_google_maps_search_jpeg_and_context(paired, mock, pages, make_worker):
    url = pages.url("/maps/search/hotels+in+dwarka/@22.2442,68.9685,14z")
    job = mock.state.add_job(
        "google_maps_search",
        url,
        command="hotels in dwarka",
        steps=["launch", "navigate", "wait_load", "screenshot", "context", "finish"],
        screenshot={"full_page": False, "quality": 55},
    )
    make_worker(screenshot_format="jpeg")
    wait_for(lambda: job_done(job), 60, what="job completion")
    assert job.status == "completed", job.fails
    assert job.result["search_context"] == {
        "query": "hotels in dwarka",
        "keyword": "hotels",
        "location": "dwarka",
        "latitude": 22.2442,
        "longitude": 68.9685,
    }
    shot = job.screenshots[0]
    assert shot["mime"] == "image/jpeg" and shot["data"][:2] == b"\xff\xd8"
    assert (shot["width"], shot["height"]) == (1366, 768)


def test_screenshot_waits_for_script_rendered_content(paired, mock, pages, make_worker):
    """Regression: Google Maps draws after the load event; a screenshot taken right at 'load'
    showed only the empty tile grid. The worker must let the page settle first."""
    job = mock.state.add_job("open_url", pages.url("/late-render"))
    make_worker()
    wait_for(lambda: job_done(job), 60, what="job completion")
    assert job.status == "completed", job.fails
    data = job.screenshots[0]["data"]
    w, h = assert_valid_png(data)
    # decode the first scanline's first pixel (filter byte, then RGB[A])
    pos, idat, color_type = 8, b"", 2
    while pos < len(data):
        (length,) = struct.unpack(">I", data[pos : pos + 4])
        ctype = data[pos + 4 : pos + 8]
        if ctype == b"IHDR":
            color_type = data[pos + 8 + 9]
        if ctype == b"IDAT":
            idat += data[pos + 8 : pos + 8 + length]
        pos += 12 + length
    raw = zlib.decompress(idat)
    bpp = 4 if color_type == 6 else 3
    # the first pixel of the first scanline is stored raw under every PNG filter type
    assert bpp in (3, 4) and h > 0
    r, g, b = raw[1], raw[2], raw[3]
    assert r > 180 and g < 80 and b < 80, f"late-rendered content missing from screenshot: rgb({r},{g},{b})"


def test_captcha_page_is_reported_not_bypassed(paired, mock, pages, make_worker):
    job = mock.state.add_job("page_check", pages.url("/sorry/index?continue=x"))
    make_worker()
    wait_for(lambda: job_done(job), 60, what="job completion")
    assert job.status == "completed"
    assert job.result["page_state"] == "captcha"
    assert job.result["http_status"] == 429
    assert len(job.screenshots) == 1  # reported with a screenshot, no interaction
    assert any("captcha" in json.dumps(p.get("log") or []) for p in job.progress)


# ------------------------------------------------------- pause / resume / cancel


def test_pause_then_resume(paired, mock, pages, make_worker):
    job = mock.state.add_job("open_url", pages.url("/index.html"))
    waits = []

    def on_progress(j, body):
        if body["step"] == "navigate" and not waits:
            j.status = "paused"
        if body["step"] == "waiting":
            waits.append(time.monotonic())
            if len(waits) >= 3:
                j.status = "running"

    mock.state.on_progress = on_progress
    runner = make_worker()
    wait_for(lambda: job.status == "paused", 30, what="pause")
    wait_for(lambda: runner.worker.effective_status() == "paused", 10, what="worker paused status")
    wait_for(lambda: job_done(job), 60, what="job completion")
    assert job.status == "completed"
    steps = [p["step"] for p in job.progress]
    assert steps.count("waiting") >= 3
    # nothing ran while paused: the step after navigate only comes after the waiting polls
    nav = steps.index("navigate")
    assert steps[nav + 1] == "waiting"
    assert [s for s in steps if s != "waiting"] == job.steps
    # polling interval honoured (0.2 s in tests, 10 s in production)
    assert waits[1] - waits[0] >= 0.15


def test_job_handed_out_paused_waits_before_first_step(paired, mock, pages, make_worker):
    job = mock.state.add_job("open_url", pages.url("/index.html"))
    polls = []

    def on_progress(j, body):
        if body["step"] == "waiting":
            polls.append(1)
            if len(polls) >= 2:
                j.status = "running"

    orig = job.payload

    def payload():
        data = orig()
        if j_first[0]:
            data["status"] = "paused"
            job.status = "paused"
            j_first[0] = False
        return data

    j_first = [True]
    job.payload = payload  # type: ignore[method-assign]
    mock.state.on_progress = on_progress
    make_worker()
    wait_for(lambda: job_done(job), 60, what="job completion")
    assert job.status == "completed"
    assert job.progress[0]["step"] == "waiting" and job.progress[1]["step"] == "waiting"


def test_cancel_stops_and_closes_session(paired, mock, pages, make_worker):
    job = mock.state.add_job("open_url", pages.url("/index.html"))
    job2 = mock.state.add_job("open_url", pages.url("/index.html"))

    def on_progress(j, body):
        if j.id == job.id and body["step"] == "navigate":
            j.status = "cancelled"

    mock.state.on_progress = on_progress
    runner = make_worker()
    wait_for(lambda: job_done(job2), 60, what="second job")  # worker went idle and took the next job
    assert job.status == "cancelled"
    assert job.complete_calls == 0 and not job.fails and not job.screenshots
    assert [p["step"] for p in job.progress] == ["launch", "navigate"]
    assert job2.status == "completed"
    wait_for(lambda: runner.worker.browser.open_sessions() == 0, 10, what="session closed")
    wait_for(lambda: not get_paths().current_job_file.exists(), 10, what="state cleared")


# ------------------------------------------------------------- offline / resume


def _stop_later(mock, delay=0.05):
    threading.Timer(delay, mock.stop).start()


def test_offline_mid_job_resumes_after_reconnect(paired, mock, pages, make_worker):
    job = mock.state.add_job("open_url", pages.url("/slowload?ms=1500"))

    def on_progress(j, body):
        if body["step"] == "navigate" and mock.running:
            _stop_later(mock)  # site goes down right after this response

    mock.state.on_progress = on_progress
    runner = make_worker()
    wait_for(lambda: not mock.running, 30, what="server down")
    wait_for(lambda: runner.worker.api is not None and runner.worker.api.online is False, 30, what="offline detected")
    state = json.loads(get_paths().current_job_file.read_text())
    assert state["job"]["id"] == job.id and state["last_step"] in ("navigate", "wait_load")
    time.sleep(1.0)
    mock.state.on_progress = None
    mock.start()
    wait_for(lambda: job_done(job), 60, what="job completion after reconnect")
    assert job.status == "completed"
    assert job.complete_calls == 1
    assert len(job.screenshots) == 1
    assert [p["step"] for p in job.progress] == job.steps  # each step reported once, in order
    wait_for(lambda: not get_paths().current_job_file.exists(), 10, what="state cleared")


def test_offline_then_worker_restart_resumes_persisted_job(paired, mock, pages, make_worker):
    job = mock.state.add_job("open_url", pages.url("/index.html"))

    def on_progress(j, body):
        if body["step"] == "screenshot" and mock.running:
            _stop_later(mock)

    mock.state.on_progress = on_progress
    first = make_worker()
    wait_for(lambda: not mock.running, 30, what="server down")
    wait_for(lambda: first.worker.api.online is False, 30, what="offline detected")
    assert first.stop() == 0  # process "restarts" while offline
    state = json.loads(get_paths().current_job_file.read_text())
    assert state["job"]["id"] == job.id
    assert "screenshot" in state["screenshots"]  # upload already acknowledged before going down
    mock.state.on_progress = None
    mock.start()
    second = make_worker()
    wait_for(lambda: job_done(job), 60, what="job completion after restart")
    assert job.status == "completed"
    assert job.complete_calls == 1 and job.complete_accepted == 1
    assert len(job.screenshots) == 1  # not uploaded twice
    wait_for(lambda: not get_paths().current_job_file.exists(), 10, what="state cleared")
    second.stop()


def test_lost_complete_response_is_not_double_completed(paired, mock, pages, make_worker):
    job = mock.state.add_job("open_url", pages.url("/index.html"))
    job2 = mock.state.add_job("open_url", pages.url("/index.html"))
    dropped = []

    def on_complete(j, body):
        if not dropped:
            dropped.append(j.id)
            raise DropConnection()  # server committed, but the response never arrives

    mock.state.on_complete = on_complete
    make_worker()
    wait_for(lambda: job_done(job2), 60, what="both jobs")
    assert job.status == "completed"
    assert job.complete_accepted == 1  # the retry got 409 not_claimed and was dropped
    assert job.complete_calls == 2
    assert job2.complete_calls == 1


def test_server_released_job_is_dropped(paired, mock, pages, make_worker):
    job = mock.state.add_job("open_url", pages.url("/index.html"))

    def on_progress(j, body):
        if body["step"] == "navigate":
            j.status = "queued"  # stale release: no longer assigned to us
            j.device_id = None
            mock.state.on_progress = None

    mock.state.on_progress = on_progress
    make_worker()
    # the worker drops it (409) and re-claims it as a fresh attempt
    wait_for(lambda: job_done(job), 60, what="job")
    assert job.status == "completed" and job.attempt == 2
    assert job.complete_accepted == 1


# ------------------------------------------------------------------ browser crash


def test_browser_crash_between_jobs_restarts(paired, mock, pages, make_worker):
    job1 = mock.state.add_job("open_url", pages.url("/index.html"))
    runner = make_worker()
    wait_for(lambda: job_done(job1), 60, what="job1")
    browser = runner.worker.browser
    assert browser.kill_browser_processes() >= 1
    # idle watchdog notices the dead process and relaunches (auto_restart=true)
    wait_for(lambda: browser.restart_count >= 1 and browser.status == "idle", 20, what="crash detected + restarted")
    assert browser.browser_process_pids()
    job2 = mock.state.add_job("open_url", pages.url("/index.html"))
    wait_for(lambda: job_done(job2), 60, what="job2")
    assert job2.status == "completed", job2.fails
    assert browser.restart_count >= 1 and browser.launch_count == 2


def test_browser_crash_mid_job_fails_retryable_then_succeeds(paired, mock, pages, make_worker):
    job = mock.state.add_job("open_url", pages.url("/slow?ms=3000"))
    holder = {}

    def on_progress(j, body):
        if body["step"] == "launch" and j.attempt == 1:
            # kill Chrome while navigate is waiting for the slow page
            threading.Timer(0.8, lambda: holder["w"].browser.kill_browser_processes()).start()

    mock.state.on_progress = on_progress
    runner = make_worker(start=False)
    holder["w"] = runner.worker
    runner.start()
    wait_for(lambda: job_done(job), 90, what="job")
    assert job.fails and job.fails[0]["retryable"] is True
    assert "browser_crash" in job.fails[0]["error"]
    assert job.status == "completed" and job.attempt == 2
    assert runner.worker.browser.restart_count >= 1


# ---------------------------------------------------------------- allowlist


def test_disallowed_start_url_refused_without_browsing(paired, mock, pages, make_worker):
    job = mock.state.add_job("open_url", f"http://localhost:{pages.port}/index.html")
    hits_before = len(pages.hits)
    make_worker()
    wait_for(lambda: job_done(job), 30, what="job")
    assert job.status == "failed"
    assert job.fails[0]["retryable"] is False and "domain_not_allowed" in job.fails[0]["error"]
    assert not job.progress and not job.screenshots
    assert len(pages.hits) == hits_before


@pytest.mark.parametrize("path", ["/redirect-out", "/redirect-trick", "/js-redirect-out"])
def test_redirect_off_allowlist_stops_job(paired, mock, pages, make_worker, path):
    job = mock.state.add_job("open_url", pages.url(path))
    make_worker()
    wait_for(lambda: job_done(job), 60, what="job")
    assert job.status == "failed"
    assert job.fails[0]["retryable"] is False
    assert "domain_not_allowed" in job.fails[0]["error"]
    assert not job.screenshots and job.complete_calls == 0
    for p in job.progress:
        assert p["current_url"] == "about:blank" or p["current_url"].startswith(pages.url("/"))


def test_unknown_workflow_and_step_rejected(paired, mock, pages, make_worker):
    j1 = mock.state.add_job("extract_listings", pages.url("/index.html"))
    j2 = mock.state.add_job("open_url", pages.url("/index.html"), steps=["launch", "navigate", "click", "finish"])
    make_worker()
    wait_for(lambda: job_done(j1) and job_done(j2), 30, what="jobs")
    assert j1.status == j2.status == "failed"
    assert "unsupported_workflow" in j1.fails[0]["error"] and j1.fails[0]["retryable"] is False
    assert "invalid_steps" in j2.fails[0]["error"]


# ------------------------------------------------------------------- commands


def _ack(mock, cid):
    for a in mock.state.only_device().acks:
        if a["id"] == cid:
            return a
    return None


def test_health_check_command_ack(paired, mock, make_worker):
    runner = make_worker()
    dev = mock.state.only_device()
    wait_for(lambda: dev.heartbeats, 20, what="heartbeat")
    cid = mock.state.add_command(dev.device_id, "health_check")
    ack = wait_for(lambda: _ack(mock, cid), 60, what="ack")
    assert ack["status"] == "done", ack
    assert len(ack["message"]) <= 500
    summary = json.loads(ack["message"])
    assert summary["ok"] is True and summary["browser_ok"] is True
    assert summary["chrome"] and summary["pw"] and summary["py"]
    assert summary["worker"] == "idle"
    for k in ("cpu", "ram", "disk", "browser", "net"):
        assert k in summary
    runner.stop()


def test_update_browser_writes_flag(paired, mock, make_worker):
    make_worker()
    dev = mock.state.only_device()
    wait_for(lambda: dev.heartbeats, 20, what="heartbeat")
    cid = mock.state.add_command(dev.device_id, "update_browser")
    ack = wait_for(lambda: _ack(mock, cid), 30, what="ack")
    assert ack["status"] == "done"
    flag = get_paths().update_browser_flag
    assert flag.name == "update-browser.request" and flag.exists()
    assert "requested_at" in json.loads(flag.read_text())


def _release(version: str, sig_char: str = "A") -> dict:
    return {"version": version, "download_url": "https://example.com/akdh-vps-worker.zip", "sha256": "ab" * 32, "signature": sig_char * 86 + "=="}


def test_signed_worker_release_is_requested_once_when_newer(paired, mock, make_worker):
    from akdh_vps import __version__

    major, minor, patch = (int(x) for x in __version__.split("."))
    newer = f"{major}.{minor}.{patch + 1}"
    flag = get_paths().update_worker_flag
    # an older or equal release is never requested
    mock.state.config["worker_release"] = _release(__version__)
    make_worker()
    dev = mock.state.only_device()
    wait_for(lambda: len(dev.heartbeats) >= 2, 20, what="heartbeats")
    assert not flag.exists()
    # a newer release is requested (shape-checked only; the root helper verifies the signature)
    mock.state.config["worker_release"] = _release(newer)
    wait_for(flag.exists, 20, what="update request")
    req = json.loads(flag.read_text())
    assert req["version"] == newer and req["from_version"] == __version__ and req["sha256"] == "ab" * 32
    flag.unlink()
    n = len(dev.heartbeats)
    wait_for(lambda: len(dev.heartbeats) >= n + 2, 20, what="more heartbeats")
    assert not flag.exists(), "same release must not be re-requested every heartbeat"
    # malformed releases are ignored entirely
    mock.state.config["worker_release"] = {**_release(f"{major}.{minor}.{patch + 2}"), "download_url": "ftp://evil/x.zip"}
    n = len(dev.heartbeats)
    wait_for(lambda: len(dev.heartbeats) >= n + 2, 20, what="more heartbeats")
    assert not flag.exists()


def test_failed_release_not_retried_but_update_worker_command_forces_it(paired, mock, make_worker):
    from akdh_vps import __version__

    major, minor, patch = (int(x) for x in __version__.split("."))
    newer = f"{major}.{minor}.{patch + 1}"
    paths = get_paths()
    paths.state_dir.mkdir(parents=True, exist_ok=True)
    paths.update_worker_result.write_text(json.dumps({"version": newer, "ok": False, "error": "signature verification FAILED", "signature": "B" * 86 + "=="}))
    mock.state.config["worker_release"] = _release(newer, "B")
    make_worker()
    dev = mock.state.only_device()
    wait_for(lambda: len(dev.heartbeats) >= 3, 20, what="heartbeats")
    assert not paths.update_worker_flag.exists(), "a release that failed must not loop"
    cid = mock.state.add_command(dev.device_id, "update_worker")
    ack = wait_for(lambda: _ack(mock, cid), 30, what="ack")
    assert ack["status"] == "done" and newer in ack["message"]
    assert paths.update_worker_flag.exists()
    # a re-published release (new signature) is tried again automatically
    paths.update_worker_flag.unlink()
    mock.state.config["worker_release"] = _release(newer, "C")
    wait_for(paths.update_worker_flag.exists, 20, what="re-published release requested")


def test_restart_worker_exits_75(paired, mock, make_worker):
    runner = make_worker()
    dev = mock.state.only_device()
    wait_for(lambda: dev.heartbeats, 20, what="heartbeat")
    cid = mock.state.add_command(dev.device_id, "restart_worker")
    assert runner.join(60) == EXIT_RESTART == 75
    assert _ack(mock, cid)["status"] == "done"  # acked before exiting


def test_stop_start_worker_keeps_heartbeat(paired, mock, pages, make_worker):
    runner = make_worker()
    dev = mock.state.only_device()
    wait_for(lambda: dev.heartbeats, 20, what="heartbeat")
    c1 = mock.state.add_command(dev.device_id, "stop_worker")
    wait_for(lambda: _ack(mock, c1), 20, what="ack")
    job = mock.state.add_job("open_url", pages.url("/index.html"))
    n = len(dev.heartbeats)
    wait_for(lambda: len(dev.heartbeats) >= n + 2, 20, what="heartbeats while stopped")
    assert job.status == "queued"  # job loop paused
    assert dev.heartbeats[-1]["worker_status"] == "stopped"
    c2 = mock.state.add_command(dev.device_id, "start_worker")
    wait_for(lambda: job_done(job), 60, what="job after start")
    assert job.status == "completed"
    assert _ack(mock, c2)["status"] == "done"
    runner.stop()


def test_restart_browser_command(paired, mock, make_worker):
    runner = make_worker()
    dev = mock.state.only_device()
    wait_for(lambda: dev.heartbeats, 20, what="heartbeat")
    cid = mock.state.add_command(dev.device_id, "restart_browser")
    ack = wait_for(lambda: _ack(mock, cid), 60, what="ack")
    assert ack["status"] == "done" and "restarted" in ack["message"]
    assert runner.worker.browser.is_running()


def test_unknown_command_rejected(paired, mock, make_worker):
    make_worker()
    dev = mock.state.only_device()
    wait_for(lambda: dev.heartbeats, 20, what="heartbeat")
    cid = mock.state.add_command(dev.device_id, "run_shell", {"cmd": "id"})
    ack = wait_for(lambda: _ack(mock, cid), 30, what="ack")
    assert ack["status"] == "failed" and "unsupported" in ack["message"]


def test_disconnect_wipes_credentials_and_stops(paired, mock, pages, make_worker):
    runner = make_worker()
    dev = mock.state.only_device()
    wait_for(lambda: dev.heartbeats, 20, what="heartbeat")
    cid = mock.state.add_command(dev.device_id, "disconnect")
    assert runner.join(60) == 0
    assert _ack(mock, cid)["status"] == "done"
    assert paired.load() is None and not get_paths().credentials_file.exists()


def test_revoked_device_wipes_and_waits(paired, mock, make_worker):
    runner = make_worker()
    dev = mock.state.only_device()
    wait_for(lambda: dev.heartbeats, 20, what="heartbeat")
    dev.revoked = True
    wait_for(lambda: paired.load() is None, 30, what="credentials wiped")
    wait_for(lambda: runner.worker.effective_status() == "stopped", 30, what="stopped")
    assert runner.thread.is_alive()  # waits for a new pairing instead of crash-looping
    runner.stop()
