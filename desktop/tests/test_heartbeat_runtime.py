"""Heartbeat, commands and runtime orchestration against the mock server."""

import json

import pytest

from akdatahub_agent.api_client import ApiClient
from akdatahub_agent.heartbeat import CommandResult, Heartbeat
from akdatahub_agent.status import AgentStatus, ConnectionState, WorkerState
from akdatahub_agent.sysinfo import Metrics
from tests.conftest import wait_until
from tests.mock_server import make_items


def pair_runtime(server, runtime):
    server.state.add_pairing_code("ABCD-EFGH")
    return runtime.pair("abcd-efgh", server.url, "Office-PC-1")


def test_pair_starts_agent_and_heartbeats(server, runtime, tmp_path):
    result = pair_runtime(server, runtime)
    assert result.device_id
    assert wait_until(lambda: runtime.status.snapshot().connection == ConnectionState.CONNECTED)
    device = server.state.device()
    assert wait_until(lambda: device.heartbeats)
    beat = device.heartbeats[0]
    assert set(beat) == {"agent_version", "worker_status", "cpu_percent", "ram_percent", "ram_used_mb",
                         "current_job_id", "uptime_seconds", "last_error"}
    assert beat["agent_version"] == "1.0.0"
    assert beat["worker_status"] in {"idle", "busy", "paused", "error", "stopped"}
    snap = runtime.status.snapshot()
    assert snap.device_name == "Office-PC-1" and snap.last_heartbeat
    # config written without secrets
    cfg = json.loads((tmp_path / "config.json").read_text())
    assert cfg["server_url"] == server.url and cfg["device_name"] == "Office-PC-1"
    text = json.dumps(cfg)
    creds = runtime.credentials.load()
    for secret in (creds.access_token, creds.refresh_token, creds.signing_secret):
        assert secret not in text
    assert set(cfg) == {"server_url", "device_name", "run_at_startup", "start_minimized", "minimize_to_tray", "heartbeat_interval"}


def _send_commands(server, runtime, *commands):
    device = server.state.device()
    with server.state.lock:
        device.commands.extend(commands)
    runtime.heartbeat.poke()
    ids = {c["id"] for c in commands}
    assert wait_until(lambda: ids <= {a["id"] for a in device.acks})
    return {a["id"]: a for a in device.acks}


def test_pause_resume_restart_commands(server, runtime):
    pair_runtime(server, runtime)
    assert wait_until(lambda: runtime.status.snapshot().connection == ConnectionState.CONNECTED)
    acks = _send_commands(server, runtime, {"id": 6, "type": "pause_worker", "payload": {}})
    assert acks[6]["status"] == "done"
    assert wait_until(lambda: runtime.status.snapshot().worker == WorkerState.PAUSED)
    job = server.state.add_job("While paused", make_items(10), batch_size=5)
    runtime.heartbeat.poke()
    assert wait_until(lambda: server.state.device().heartbeats[-1]["worker_status"] == "paused")
    assert job.status == "queued"
    acks = _send_commands(server, runtime, {"id": 7, "type": "resume_worker", "payload": {}})
    assert acks[7]["status"] == "done"
    assert wait_until(lambda: job.status == "completed")
    acks = _send_commands(server, runtime, {"id": 5, "type": "restart_worker", "payload": {}})
    assert acks[5]["status"] == "done"
    assert wait_until(lambda: runtime.worker.is_running)


def test_unknown_command_is_failed(server, runtime):
    pair_runtime(server, runtime)
    acks = _send_commands(server, runtime, {"id": 11, "type": "format_disk", "payload": {}})
    assert acks[11]["status"] == "failed"


def test_check_update_command_up_to_date(server, runtime):
    pair_runtime(server, runtime)
    server.state.update = {"available": False}
    acks = _send_commands(server, runtime, {"id": 9, "type": "check_update", "payload": {}})
    assert acks[9]["status"] == "done" and "Up to date" in acks[9]["message"]


def test_disconnect_command_acks_then_wipes(server, runtime):
    pair_runtime(server, runtime)
    acks = _send_commands(server, runtime, {"id": 8, "type": "disconnect", "payload": {}})
    assert acks[8]["status"] == "done"
    assert wait_until(lambda: not runtime.is_paired)
    assert wait_until(lambda: runtime.status.snapshot().connection == ConnectionState.NOT_PAIRED)
    assert wait_until(lambda: not runtime.is_running)


def test_revoked_device_requires_repair(server, runtime):
    pair_runtime(server, runtime)
    assert wait_until(lambda: runtime.status.snapshot().connection == ConnectionState.CONNECTED)
    server.state.device().revoked = True
    runtime.heartbeat.poke()
    assert wait_until(lambda: runtime.status.snapshot().connection == ConnectionState.REPAIR_REQUIRED)
    assert wait_until(lambda: not runtime.is_running and not runtime.worker.is_running)
    assert runtime.credentials.load() is None
    assert any("Re-pair" in e.message for e in runtime.status.snapshot().errors)


def test_unpair_wipes_credentials(server, runtime):
    pair_runtime(server, runtime)
    runtime.unpair()
    assert runtime.credentials.load() is None
    assert runtime.status.snapshot().connection == ConnectionState.NOT_PAIRED
    assert not runtime.start()


def test_full_job_through_runtime(server, runtime):
    pair_runtime(server, runtime)
    job = server.state.add_job("Hotels in Dwarka", make_items(100), batch_size=25)
    assert wait_until(lambda: job.status == "completed", timeout=15)
    assert job.processed == 100
    runtime.heartbeat.poke()
    assert wait_until(lambda: server.state.device().heartbeats[-1]["current_job_id"] is None)


# ------------------------------------------------------- heartbeat unit level


def _metrics():
    return Metrics(12.5, 41.2, 6521)


def test_duplicate_command_is_not_reexecuted(server, paired):
    executed = []
    hb = Heartbeat(paired, AgentStatus(), worker_info=lambda: ("idle", None),
                   command_handler=lambda t, p: executed.append(t) or CommandResult("done"), metrics=_metrics)
    device = server.state.device()
    device.commands.append({"id": 42, "type": "pause_worker", "payload": {}})
    hb.beat_once()
    device.commands.append({"id": 42, "type": "pause_worker", "payload": {}})
    hb.beat_once()
    assert executed == ["pause_worker"]
    assert [a["id"] for a in device.acks] == [42, 42]
    assert device.heartbeats[0]["cpu_percent"] == 12.5 and device.heartbeats[0]["ram_used_mb"] == 6521


def test_ack_deferred_while_offline_then_flushed(server, paired):
    hb = Heartbeat(paired, AgentStatus(), worker_info=lambda: ("idle", None),
                   command_handler=lambda t, p: CommandResult("done", "ok"), metrics=_metrics)
    paired.max_retries = 0
    device = server.state.device()
    device.commands.append({"id": 3, "type": "resume_worker", "payload": {}})
    server.state.inject("/devices/commands/3/ack", 503, times=1)
    hb.beat_once()
    assert device.acks == []
    hb.beat_once()
    assert [a["id"] for a in device.acks] == [3]


def test_heartbeat_reconnects_after_outage(server, paired):
    paired.max_retries = 0
    status = AgentStatus()
    hb = Heartbeat(paired, status, interval=5, worker_info=lambda: ("idle", None),
                   command_handler=lambda t, p: CommandResult("done"), metrics=_metrics,
                   reconnect_min=0.02, reconnect_max=0.05)
    server.state.inject("/devices/heartbeat", 503, times=4)
    states = []
    hb.start()
    try:
        assert wait_until(lambda: states.append(status.snapshot().connection) or status.snapshot().connection == ConnectionState.CONNECTED)
        assert ConnectionState.RECONNECTING in states
        assert hb.beats == 1
    finally:
        hb.stop(5)


def test_heartbeat_unreachable_server_keeps_credentials(store):
    import socket

    from akdatahub_agent.credentials import Credentials
    import base64

    s = socket.socket()
    s.bind(("127.0.0.1", 0))
    port = s.getsockname()[1]
    s.close()
    store.save(Credentials("d", "a", "r", base64.b64encode(b"x" * 32).decode()))
    client = ApiClient(f"http://127.0.0.1:{port}", store, max_retries=0, timeout=(0.5, 0.5))
    status = AgentStatus()
    hb = Heartbeat(client, status, worker_info=lambda: ("idle", None),
                   command_handler=lambda t, p: CommandResult("done"), metrics=_metrics, reconnect_min=0.02, reconnect_max=0.05)
    hb.start()
    try:
        assert wait_until(lambda: status.snapshot().connection == ConnectionState.RECONNECTING)
    finally:
        hb.stop(5)
    assert store.load() is not None


def test_server_controls_heartbeat_interval(server, runtime):
    server.state.next_heartbeat_seconds = 45
    pair_runtime(server, runtime)
    assert wait_until(lambda: runtime.heartbeat.interval == 45)
    assert runtime.config.heartbeat_interval == 45


@pytest.mark.parametrize("value, expected", [(1, 5), (30, 30), (999999, 3600), ("x", 30)])
def test_interval_clamped(value, expected):
    from akdatahub_agent.config import clamp_heartbeat

    assert clamp_heartbeat(value) == expected


def test_last_error_reported_once(server, paired):
    status = AgentStatus()
    hb = Heartbeat(paired, status, worker_info=lambda: ("error", None),
                   command_handler=lambda t, p: CommandResult("done"), metrics=_metrics)
    status.add_error("Job 'x' failed: boom")
    hb.beat_once()
    hb.beat_once()
    beats = server.state.device().heartbeats
    assert beats[0]["last_error"] == "Job 'x' failed: boom"
    assert beats[1]["last_error"] is None
    assert len(status.snapshot().errors) == 1  # UI notification list unchanged


def test_check_update_command_refused_without_key(server, runtime, tmp_path):
    import base64
    import hashlib

    from akdatahub_agent.updater_client import UpdaterClient

    pair_runtime(server, runtime)
    sha = hashlib.sha256(b"x").hexdigest()
    server.state.update = {"available": True, "version": "9.0.0", "download_url": f"{server.url}/files/x.exe",
                           "sha256": sha, "signature": base64.b64encode(b"\0" * 64).decode()}
    runtime._updater_factory = lambda client: UpdaterClient(client, public_key_b64="", launcher=lambda a: None)
    acks = _send_commands(server, runtime, {"id": 21, "type": "check_update", "payload": {}})
    assert acks[21]["status"] == "failed" and "signing key" in acks[21]["message"]
    assert runtime.is_running
