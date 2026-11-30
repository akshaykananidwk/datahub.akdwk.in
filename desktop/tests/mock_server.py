"""In-process mock of the AK DataHub website implementing AGENT_PROTOCOL.md.

Verifies signatures, timestamps (+-300 s), nonce uniqueness, bearer tokens
and expiry, refresh-token rotation with reuse detection, revocation, and a
small job engine. Fault injection hooks let tests simulate 5xx/429 errors.
"""

from __future__ import annotations

import base64
import hashlib
import hmac
import json
import secrets
import threading
import time
import uuid
from collections.abc import Callable
from dataclasses import dataclass, field
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Any
from urllib.parse import urlsplit

API_PREFIX = "/api/v1"


def make_items(n: int, start: int = 0, missing_name_every: int = 0) -> list[dict[str, Any]]:
    items = []
    for i in range(start, start + n):
        name = "" if missing_name_every and i % missing_name_every == 0 else f"  hotel  sea breeze {i} "
        items.append(
            {
                "source_ref": f"mock:{i:06d}",
                "name": name,
                "category": " Hotels ",
                "address": " 12,  Beach   Road ",
                "phone": f"98250 {i % 100000:05d}",
                "website": f"Example.COM/seabreeze{i}",
                "rating": "4.35",
                "review_count": "120",
                "city": "dwarka",
                "state": "gujarat",
                "country": "India",
                "postal_code": "361335",
                "latitude": 22.24,
                "longitude": 68.96,
                "business_status": "OPERATIONAL",
                "data_type": "DEMO",
            }
        )
    return items


@dataclass
class Device:
    device_id: str
    name: str
    secret: bytes
    access_token: str
    access_exp: float
    refresh_token: str
    old_refresh: set[str] = field(default_factory=set)
    revoked: bool = False
    commands: list[dict[str, Any]] = field(default_factory=list)
    acks: list[dict[str, Any]] = field(default_factory=list)
    heartbeats: list[dict[str, Any]] = field(default_factory=list)


@dataclass
class Job:
    id: int
    name: str
    items: list[dict[str, Any]]
    batch_size: int = 25
    status: str = "queued"  # queued | running | paused | cancelled | completed | failed
    cursor: int = 0
    processed: int = 0
    outstanding: dict[str, int] = field(default_factory=dict)
    results: list[dict[str, Any]] = field(default_factory=list)
    failed: list[dict[str, Any]] = field(default_factory=list)
    logs: list[dict[str, Any]] = field(default_factory=list)
    fail_error: str | None = None
    complete_calls: int = 0
    device_id: str | None = None

    @property
    def total(self) -> int:
        return len(self.items)


class MockState:
    def __init__(self) -> None:
        self.lock = threading.RLock()
        self.pairing_codes: set[str] = set()
        self.devices: dict[str, Device] = {}
        self.nonces: set[str] = set()
        self.requests: list[dict[str, Any]] = []
        self.jobs: dict[int, Job] = {}
        self.job_order: list[int] = []
        self.access_ttl = 3600.0
        self.heartbeat_interval = 30
        self.next_heartbeat_seconds = 30
        self.update: dict[str, Any] = {"available": False}
        self.files: dict[str, bytes] = {}
        self.faults: dict[str, list[tuple[int, dict[str, str]]]] = {}
        self.on_results: Callable[[Job, int], None] | None = None
        self.on_batch: Callable[[Job], None] | None = None
        self.refresh_calls = 0
        self.clock_offset = 0.0

    # helpers for tests
    def add_pairing_code(self, code: str = "ABCD-EFGH") -> str:
        with self.lock:
            self.pairing_codes.add(code.replace("-", ""))
        return code

    def add_job(self, name: str, items: list[dict[str, Any]], batch_size: int = 25) -> Job:
        with self.lock:
            job_id = len(self.jobs) + 1
            job = Job(job_id, name, items, batch_size)
            self.jobs[job_id] = job
            self.job_order.append(job_id)
            return job

    def device(self) -> Device:
        with self.lock:
            return next(iter(self.devices.values()))

    def expire_access_token(self) -> None:
        with self.lock:
            for d in self.devices.values():
                d.access_exp = time.time() - 1

    def inject(self, path_prefix: str, status: int, headers: dict[str, str] | None = None, times: int = 1) -> None:
        with self.lock:
            self.faults.setdefault(path_prefix, []).extend([(status, dict(headers or {})) for _ in range(times)])

    def paths(self) -> list[str]:
        with self.lock:
            return [r["path"] for r in self.requests]

    def now(self) -> float:
        return time.time() + self.clock_offset


class _Reject(Exception):
    def __init__(self, status: int, code: str, message: str = "", extra: dict[str, Any] | None = None) -> None:
        super().__init__(code)
        self.status = status
        self.code = code
        self.message = message or code
        self.extra = extra or {}


def _make_handler(state: MockState) -> type[BaseHTTPRequestHandler]:
    class Handler(BaseHTTPRequestHandler):
        protocol_version = "HTTP/1.1"
        disable_nagle_algorithm = True

        def log_message(self, *args: Any) -> None:  # silence
            pass

        def do_GET(self) -> None:  # noqa: N802
            self._dispatch("GET")

        def do_POST(self) -> None:  # noqa: N802
            self._dispatch("POST")

        # ------------------------------------------------------- plumbing

        def _send(self, status: int, payload: dict[str, Any] | None = None, headers: dict[str, str] | None = None, raw: bytes | None = None) -> None:
            body = raw if raw is not None else json.dumps(payload).encode()
            self.send_response(status)
            self.send_header("Content-Type", "application/octet-stream" if raw is not None else "application/json")
            self.send_header("Content-Length", str(len(body)))
            for k, v in (headers or {}).items():
                self.send_header(k, v)
            self.end_headers()
            self.wfile.write(body)

        def _ok(self, data: dict[str, Any], status: int = 200) -> None:
            self._send(status, {"success": True, "data": data})

        def _dispatch(self, method: str) -> None:
            length = int(self.headers.get("Content-Length") or 0)
            body = self.rfile.read(length) if length else b""
            parts = urlsplit(self.path)
            if parts.path.startswith("/files/"):
                blob = state.files.get(parts.path[len("/files/"):])
                if blob is None:
                    self._send(404, {"success": False, "error": {"code": "not_found"}})
                else:
                    self._send(200, raw=blob)
                return
            if not parts.path.startswith(API_PREFIX):
                self._send(404, {"success": False, "error": {"code": "not_found", "message": "no route"}})
                return
            rel = parts.path[len(API_PREFIX):]
            signed_path = rel + (f"?{parts.query}" if parts.query else "")
            with state.lock:
                state.requests.append({"method": method, "path": rel, "signed_path": signed_path, "headers": dict(self.headers), "body": body})
                fault = None
                for prefix, queue in state.faults.items():
                    if rel.startswith(prefix) and queue:
                        fault = queue.pop(0)
                        break
            if fault:
                status, hdrs = fault
                code = hdrs.pop("X-Error-Code", None) or ("rate_limited" if status == 429 else "server_error" if status >= 500 else "validation_error")
                self._send(status, {"success": False, "error": {"code": code, "message": "injected"}}, hdrs)
                return
            try:
                data, status = self._route(method, rel, signed_path, body)
                self._ok(data, status)
            except _Reject as rej:
                err = {"code": rej.code, "message": rej.message, **rej.extra}
                self._send(rej.status, {"success": False, "error": err})

        def _json(self, body: bytes) -> dict[str, Any]:
            try:
                data = json.loads(body or b"{}")
            except ValueError:
                raise _Reject(400, "invalid_json") from None
            if not isinstance(data, dict):
                raise _Reject(400, "invalid_json")
            return data

        # ------------------------------------------------------------ auth

        def _verify(self, method: str, signed_path: str, body: bytes, bearer: bool) -> Device:
            h = self.headers
            if h.get("Content-Type") != "application/json":
                raise _Reject(400, "bad_content_type")
            device_id = h.get("X-Device-Id") or ""
            with state.lock:
                device = state.devices.get(device_id)
            if device is None:
                raise _Reject(401, "unknown_device")
            if device.revoked:
                raise _Reject(403, "device_revoked", "Device revoked")
            ts = h.get("X-Timestamp") or ""
            nonce = h.get("X-Nonce") or ""
            sig = h.get("X-Signature") or ""
            if not ts.isdigit() or abs(int(ts) - state.now()) > 300:
                raise _Reject(401, "clock_skew", extra={"server_time": int(state.now())})
            if len(nonce) != 32 or any(c not in "0123456789abcdef" for c in nonce):
                raise _Reject(401, "invalid_nonce")
            sts = "\n".join([method, signed_path, ts, nonce, hashlib.sha256(body).hexdigest()])
            expected = hmac.new(device.secret, sts.encode(), hashlib.sha256).hexdigest()
            if not hmac.compare_digest(expected, sig):
                raise _Reject(401, "invalid_signature")
            with state.lock:
                if nonce in state.nonces:
                    raise _Reject(401, "replay_detected")
                state.nonces.add(nonce)
            auth = h.get("Authorization")
            if bearer:
                if auth != f"Bearer {device.access_token}":
                    raise _Reject(401, "invalid_token")
                if time.time() >= device.access_exp:
                    raise _Reject(401, "token_expired")
            elif auth is not None:
                raise _Reject(400, "unexpected_authorization")
            return device

        def _issue(self, device: Device) -> dict[str, Any]:
            device.access_token = secrets.token_urlsafe(24)
            device.access_exp = time.time() + state.access_ttl
            device.refresh_token = secrets.token_urlsafe(32)
            return {
                "access_token": device.access_token,
                "access_expires_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(device.access_exp)),
                "refresh_token": device.refresh_token,
                "heartbeat_interval": state.heartbeat_interval,
                "server_time": int(state.now()),
            }

        # ----------------------------------------------------------- routes

        def _route(self, method: str, rel: str, signed_path: str, body: bytes) -> tuple[dict[str, Any], int]:
            if method == "POST" and rel == "/devices/pair":
                return self._pair(self._json(body)), 201
            if method == "POST" and rel == "/devices/refresh":
                device = self._verify(method, signed_path, body, bearer=False)
                return self._refresh(device, self._json(body)), 200
            device = self._verify(method, signed_path, body, bearer=True)
            seg = rel.strip("/").split("/")
            if method == "POST" and rel == "/devices/heartbeat":
                return self._heartbeat(device, self._json(body)), 200
            if method == "POST" and len(seg) == 4 and seg[:2] == ["devices", "commands"] and seg[3] == "ack":
                payload = self._json(body)
                with state.lock:
                    device.acks.append({"id": int(seg[2]), **payload})
                return {"ok": True}, 200
            if method == "GET" and rel == "/devices/status":
                return {"device_id": device.device_id, "name": device.name, "status": "online", "agent_version": "1.0.0", "last_heartbeat_at": None, "revoked": device.revoked}, 200
            if method == "GET" and rel == "/agent/updates/latest":
                return dict(state.update), 200
            if method == "POST" and rel == "/agent/jobs/next":
                self._json(body)
                return {"job": self._claim(device)}, 200
            if method == "POST" and len(seg) == 4 and seg[:2] == ["agent", "jobs"]:
                job = state.jobs.get(int(seg[2]))
                if job is None or job.device_id != device.device_id:
                    raise _Reject(404, "job_not_found")
                action = seg[3]
                payload = self._json(body)
                if action == "batch":
                    return self._batch(job), 200
                if action == "results":
                    return self._results(job, payload), 200
                if action == "complete":
                    with state.lock:
                        job.status = "completed"
                        job.complete_calls += 1
                    return {"job_status": "completed"}, 200
                if action == "fail":
                    with state.lock:
                        job.status = "failed"
                        job.fail_error = str(payload.get("error"))
                    return {"job_status": "failed"}, 200
                if action == "log":
                    with state.lock:
                        job.logs.append(payload)
                    return {"ok": True}, 200
            raise _Reject(404, "not_found")

        def _pair(self, data: dict[str, Any]) -> dict[str, Any]:
            code = str(data.get("pairing_code") or "").replace("-", "").upper()
            for key in ("device_name", "hostname", "os", "agent_version", "machine_fingerprint"):
                if not data.get(key):
                    raise _Reject(422, "validation_error", f"{key} required")
            with state.lock:
                if code not in state.pairing_codes:
                    raise _Reject(400, "invalid_pairing_code", "Invalid or expired pairing code")
                state.pairing_codes.discard(code)
                secret = secrets.token_bytes(32)
                device = Device(str(uuid.uuid4()), str(data["device_name"]), secret, "", 0, "")
                state.devices[device.device_id] = device
                issued = self._issue(device)
            return {"device_id": device.device_id, "signing_secret": base64.b64encode(secret).decode(), **issued}

        def _refresh(self, device: Device, data: dict[str, Any]) -> dict[str, Any]:
            token = data.get("refresh_token")
            with state.lock:
                state.refresh_calls += 1
                if token in device.old_refresh:
                    device.revoked = True  # theft detection
                    raise _Reject(401, "refresh_token_reused", "Refresh token reuse detected")
                if token != device.refresh_token:
                    raise _Reject(401, "invalid_refresh_token")
                device.old_refresh.add(device.refresh_token)
                issued = self._issue(device)
            issued.pop("heartbeat_interval", None)
            return issued

        def _heartbeat(self, device: Device, data: dict[str, Any]) -> dict[str, Any]:
            with state.lock:
                device.heartbeats.append(data)
                commands, device.commands = device.commands, []
            return {
                "server_time": int(state.now()),
                "next_heartbeat_seconds": state.next_heartbeat_seconds,
                "device_name": device.name,
                "commands": commands,
            }

        def _claim(self, device: Device) -> dict[str, Any] | None:
            with state.lock:
                for job_id in state.job_order:
                    job = state.jobs[job_id]
                    if job.device_id == device.device_id and job.status in ("running", "paused"):
                        break
                else:
                    job = None
                    for job_id in state.job_order:
                        candidate = state.jobs[job_id]
                        if candidate.status == "queued":
                            job = candidate
                            job.status = "running"
                            job.device_id = device.device_id
                            break
                if job is None:
                    return None
                return {"id": job.id, "uuid": str(uuid.uuid5(uuid.NAMESPACE_URL, str(job.id))), "name": job.name, "mode": "demo", "provider": "mock",
                        "params": {"category": "Hotels", "city": "Dwarka", "limit": job.total}, "total": job.total, "batch_size": job.batch_size}

        def _batch(self, job: Job) -> dict[str, Any]:
            with state.lock:
                if state.on_batch:
                    state.on_batch(job)
                remaining = job.total - job.cursor
                if job.status in ("paused", "cancelled"):
                    return {"status": job.status, "batch_id": None, "items": [], "remaining": remaining}
                if job.status == "completed" or (job.cursor >= job.total and not job.outstanding):
                    return {"status": "completed", "batch_id": None, "items": [], "remaining": 0}
                if job.status != "running":
                    raise _Reject(409, "job_not_running")
                items = job.items[job.cursor : job.cursor + job.batch_size]
                job.cursor += len(items)
                batch_id = str(uuid.uuid4())
                job.outstanding[batch_id] = len(items)
                return {"status": "running", "batch_id": batch_id, "items": items, "remaining": job.total - job.cursor}

        def _results(self, job: Job, data: dict[str, Any]) -> dict[str, Any]:
            with state.lock:
                batch_id = data.get("batch_id")
                if batch_id not in job.outstanding:
                    raise _Reject(409, "unknown_batch")
                results = data.get("results") or []
                failed = data.get("failed") or []
                job.outstanding.pop(batch_id)
                job.results.extend(results)
                job.failed.extend(failed)
                job.processed += len(results) + len(failed)
                if state.on_results:
                    state.on_results(job, len(results))
                return {"accepted": len(results), "duplicates": 0, "failed": len(failed), "processed": job.processed,
                        "total": job.total, "job_status": job.status}

    return Handler


class MockServer:
    def __init__(self) -> None:
        self.state = MockState()
        self.httpd = ThreadingHTTPServer(("127.0.0.1", 0), _make_handler(self.state))
        self.httpd.daemon_threads = True
        self.thread = threading.Thread(target=self.httpd.serve_forever, kwargs={"poll_interval": 0.05}, daemon=True)

    @property
    def url(self) -> str:
        return f"http://127.0.0.1:{self.httpd.server_address[1]}"

    def start(self) -> "MockServer":
        self.thread.start()
        return self

    def stop(self) -> None:
        self.httpd.shutdown()
        self.httpd.server_close()
