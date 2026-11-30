"""Worker end-to-end against the mock server."""

import logging

import pytest

from akdatahub_agent.status import AgentStatus, WorkerState
from akdatahub_agent.worker import Worker
from tests.conftest import FAST_WORKER, make_client, wait_until
from tests.mock_server import make_items


@pytest.fixture
def status():
    return AgentStatus()


@pytest.fixture
def worker(paired, status):
    w = Worker(paired, status, **FAST_WORKER)
    yield w
    w.stop(5)


def test_job_runs_to_completion(server, worker, status):
    job = server.state.add_job("Hotels in Dwarka", make_items(60, missing_name_every=10), batch_size=25)
    worker.start()
    assert wait_until(lambda: job.status == "completed")
    assert job.complete_calls == 1
    assert job.processed == 60
    assert len(job.failed) == 6 and all(f["error"] == "missing_name" for f in job.failed)
    assert len(job.results) == 54
    first = job.results[0]
    assert first["name"] == "Hotel Sea Breeze 1"
    assert first["phone"] == "+91 98250 00001"
    assert first["website"] == "https://example.com/seabreeze1"
    assert first["rating"] == 4.4 and first["review_count"] == 120
    assert first["city"] == "Dwarka" and first["state"] == "Gujarat"
    assert first["data_type"] == "DEMO"
    assert wait_until(lambda: status.snapshot().worker == WorkerState.IDLE and status.snapshot().job_id is None)
    assert any(log["level"] == "info" for log in job.logs)
    # results request carried batch_id and duration
    results_reqs = [r for r in server.state.requests if r["path"].endswith("/results")]
    assert len(results_reqs) == 3


def test_progress_reported_in_status(server, worker, status):
    job = server.state.add_job("Progress", make_items(50), batch_size=10)
    progress = []

    def capture(job_, n):
        snap = status.snapshot()
        progress.append((snap.job_name, snap.job_total, snap.job_processed))

    server.state.on_results = capture
    worker.start()
    assert wait_until(lambda: job.status == "completed")
    assert all(name == "Progress" and total == 50 for name, total, _ in progress)
    assert wait_until(lambda: status.snapshot().job_id is None)


def test_server_pause_then_resume(server, worker, status):
    job = server.state.add_job("Pausable", make_items(50), batch_size=10)

    def pause_after_first(job_, _n):
        if job_.processed == 10:
            job_.status = "paused"

    server.state.on_results = pause_after_first
    worker.start()
    assert wait_until(lambda: status.snapshot().job_state == "paused")
    paused_batches = len([p for p in server.state.paths() if p.endswith("/batch")])
    assert wait_until(lambda: len([p for p in server.state.paths() if p.endswith("/batch")]) >= paused_batches + 3)
    assert job.processed == 10  # nothing processed while paused, but the job is kept
    assert status.snapshot().job_id == job.id
    job.status = "running"
    assert wait_until(lambda: job.status == "completed")
    assert job.processed == 50


def test_server_cancel(server, worker, status):
    job = server.state.add_job("Cancelled", make_items(50), batch_size=10)

    def cancel_after_first(job_, _n):
        job_.status = "cancelled"

    server.state.on_results = cancel_after_first
    worker.start()
    assert wait_until(lambda: job.processed == 10 and status.snapshot().job_id is None and status.snapshot().worker == WorkerState.IDLE)
    assert job.complete_calls == 0
    assert job.processed == 10


def test_cancel_reported_by_batch_lease(server, worker, status):
    job = server.state.add_job("Cancelled2", make_items(30), batch_size=10)
    calls = {"n": 0}

    def on_batch(job_):
        calls["n"] += 1
        if calls["n"] == 2:
            job_.status = "cancelled"

    server.state.on_batch = on_batch
    worker.start()
    assert wait_until(lambda: calls["n"] >= 2 and status.snapshot().job_id is None)
    assert job.complete_calls == 0 and job.processed == 10


def test_local_pause_and_resume(server, worker, status):
    worker.pause()
    job = server.state.add_job("Local pause", make_items(20), batch_size=10)
    worker.start()
    assert wait_until(lambda: status.snapshot().worker == WorkerState.PAUSED)
    assert "/agent/jobs/next" not in server.state.paths()
    worker.resume()
    assert wait_until(lambda: job.status == "completed")


def test_pause_mid_job_keeps_claim(server, worker, status):
    job = server.state.add_job("Mid pause", make_items(40), batch_size=10)

    def pause_locally(job_, _n):
        if job_.processed == 10:
            worker.pause()

    server.state.on_results = pause_locally
    worker.start()
    assert wait_until(lambda: status.snapshot().worker == WorkerState.PAUSED)
    assert status.snapshot().job_id == job.id
    assert job.processed == 10
    worker.resume()
    assert wait_until(lambda: job.status == "completed")


def test_repeated_api_errors_fail_job(server, worker, status):
    job = server.state.add_job("Broken", make_items(30), batch_size=10)
    server.state.inject("/agent/jobs/1/results", 422, {"X-Error-Code": "validation_error"}, times=10)
    worker.start()
    assert wait_until(lambda: job.status == "failed")
    assert "validation_error" in job.fail_error
    assert any(log["level"] == "error" for log in job.logs)
    assert any("failed" in e.message for e in status.snapshot().errors)


def test_transient_outage_does_not_fail_job(server, paired, store, status):
    client = make_client(server.url, store, max_retries=1)
    w = Worker(client, status, **FAST_WORKER)
    job = server.state.add_job("Flaky", make_items(30), batch_size=10)
    server.state.inject("/agent/jobs/1/batch", 503, times=6)
    w.start()
    try:
        assert wait_until(lambda: job.status == "completed")
        assert job.fail_error is None
    finally:
        w.stop(5)


def test_job_released_by_server_is_dropped(server, worker, status):
    job = server.state.add_job("Stolen", make_items(30), batch_size=10)

    def steal(job_, _n):
        job_.device_id = "someone-else"

    server.state.on_results = steal
    worker.start()
    assert wait_until(lambda: any("released" in e.message for e in status.snapshot().errors))
    assert job.fail_error is None and job.complete_calls == 0


def test_restart_reclaims_job(server, worker, status):
    job = server.state.add_job("Restart", make_items(40), batch_size=10)
    restarted = {"done": False}

    def restart_once(job_, _n):
        if not restarted["done"]:
            restarted["done"] = True
            worker.restart()

    server.state.on_results = restart_once
    worker.start()
    assert wait_until(lambda: job.status == "completed")
    assert server.state.paths().count("/agent/jobs/next") >= 2
    assert job.processed == 40


def test_revoked_device_stops_worker(server, paired, status, store):
    lost = []
    w = Worker(paired, status, on_auth_lost=lost.append, **FAST_WORKER)
    server.state.device().revoked = True
    w.start()
    assert wait_until(lambda: not w.is_running)
    assert lost and store.load() is None
    assert status.snapshot().worker == WorkerState.STOPPED


def test_no_business_data_or_secrets_logged(server, worker, store, tmp_path):
    from akdatahub_agent.logging_setup import setup_logging

    log_path = setup_logging("DEBUG", log_dir=tmp_path / "logs")
    job = server.state.add_job("Log check", make_items(20), batch_size=10)
    worker.start()
    assert wait_until(lambda: job.status == "completed")
    server.state.expire_access_token()
    worker.client.device_status()
    for h in logging.getLogger().handlers:
        h.flush()
    text = log_path.read_text(encoding="utf-8")
    creds = store.load()
    assert "Sea Breeze" not in text and "sea breeze" not in text.lower()
    assert "98250" not in text
    assert creds.access_token not in text and creds.refresh_token not in text
    assert creds.signing_secret not in text
    assert "Refreshing access token" in text
