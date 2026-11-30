"""In-process mock of the AK DataHub website implementing docs/VPS_PROTOCOL.md.

Independent re-implementation (does not use akdh_vps.signing): verifies HMAC
signatures, timestamps (+-300 s), nonce uniqueness, bearer tokens + expiry,
refresh-token rotation (reuse -> revoke), revocation, heartbeats + commands
and a small VPS job engine (claim / progress / screenshot / complete / fail).

State lives in :class:`MockState`, separate from the HTTP listener, so a test
can stop the listener (server "offline") and start it again on the same port.
"""

from __future__ import annotations

import base64
import binascii
import hashlib
import hmac
import json
import re
import secrets
import threading
import time
import uuid
from collections.abc import Callable
from dataclasses import dataclass, field
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Any
from urllib.parse import urlsplit

API = "/api/v1"


def host_allowed(url: str, domains: list[str]) -> bool:
    try:
        p = urlsplit(url)
    except ValueError:
        return False
    if p.scheme not in ("http", "https"):
        return False
    host = (p.hostname or "").lower()
    return any(host == d or host.endswith("." + d) for d in domains)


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
    workflow: str
    command: str
    url: str
    steps: list[str]
    status: str = "queued"  # queued | running | paused | cancelled | completed | failed
    device_id: str | None = None
    attempt: int = 0
    session_id: str = field(default_factory=lambda: str(uuid.uuid4()))
    progress: list[dict[str, Any]] = field(default_factory=list)
    screenshots: list[dict[str, Any]] = field(default_factory=list)
    result: dict[str, Any] | None = None
    duration_ms: int | None = None
    fails: list[dict[str, Any]] = field(default_factory=list)
    complete_calls: int = 0
    complete_accepted: int = 0
    timeout_seconds: int = 30
    screenshot: dict[str, Any] | None = None

    def payload(self) -> dict[str, Any]:
        data = {
            "id": self.id,
            "uuid": f"job-{self.id}",
            "workflow": self.workflow,
            "command": self.command,
            "url": self.url,
            "steps": list(self.steps),
            "browser_session_id": self.session_id,
            "timeout_seconds": self.timeout_seconds,
            "attempt": self.attempt,
            "status": "paused" if self.status == "paused" else "running",
        }
        if self.screenshot is not None:
            data["screenshot"] = self.screenshot
        return data


class ApiFault(Exception):
    def __init__(self, status: int, code: str, message: str = "", extra: dict[str, Any] | None = None) -> None:
        super().__init__(code)
        self.status = status
        self.code = code
        self.message = message
        self.extra = extra or {}


class DropConnection(Exception):
    """Handler hook: close the socket without sending a response."""


class MockState:
    def __init__(self) -> None:
        self.lock = threading.RLock()
        self.pairing_codes: set[str] = {"ABCDEFGH"}
        self.devices: dict[str, Device] = {}
        self.nonces: set[str] = set()
        self.jobs: dict[int, Job] = {}
        self.next_job_id = 1
        self.access_ttl = 3600.0
        self.config: dict[str, Any] = {
            "headless": True,
            "browser_timeout_seconds": 30,
            "max_concurrent_jobs": 1,
            "heartbeat_interval": 1,
            "retry_count": 2,
            "screenshot_full_page": False,
            "screenshot_quality": 70,
            "session_cleanup": True,
            "auto_restart": True,
            "allowed_domains": ["127.0.0.1"],
            "auto_update_browser": False,
        }
        self.requests: list[tuple[str, str]] = []
        self.signature_failures = 0
        self.refresh_calls = 0
        # hooks: called with (job, body) inside the request; may mutate job / raise DropConnection
        self.on_progress: Callable[[Job, dict[str, Any]], None] | None = None
        self.on_complete: Callable[[Job, dict[str, Any]], None] | None = None
        self.claims: list[dict[str, Any]] = []

    # ------------------------------------------------------------ helpers
    def add_job(self, workflow: str, url: str, command: str = "", steps: list[str] | None = None, **kw: Any) -> Job:
        with self.lock:
            job = Job(
                id=self.next_job_id,
                workflow=workflow,
                command=command or url,
                url=url,
                steps=steps or ["launch", "navigate", "wait_load", "check", "screenshot", "context", "finish"],
                **kw,
            )
            self.jobs[job.id] = job
            self.next_job_id += 1
            return job

    def add_command(self, device_id: str, ctype: str, payload: dict[str, Any] | None = None) -> int:
        with self.lock:
            cid = 1000 + sum(len(d.commands) + len(d.acks) for d in self.devices.values()) + secrets.randbelow(1000)
            self.devices[device_id].commands.append({"id": cid, "type": ctype, "payload": payload or {}})
            return cid

    def only_device(self) -> Device:
        assert len(self.devices) == 1
        return next(iter(self.devices.values()))


def _sign(key: bytes, method: str, path: str, ts: str, nonce: str, body: bytes) -> str:
    sts = "\n".join([method, path, ts, nonce, hashlib.sha256(body).hexdigest()])
    return hmac.new(key, sts.encode(), hashlib.sha256).hexdigest()


class _Handler(BaseHTTPRequestHandler):
    server_version = "MockDataHub/1.0"
    protocol_version = "HTTP/1.1"

    def log_message(self, *args: Any) -> None:  # silence
        pass

    def setup(self) -> None:
        super().setup()
        with self.server.conn_lock:  # type: ignore[attr-defined]
            self.server.conns.add(self.connection)  # type: ignore[attr-defined]

    def finish(self) -> None:
        try:
            super().finish()
        finally:
            with self.server.conn_lock:  # type: ignore[attr-defined]
                self.server.conns.discard(self.connection)  # type: ignore[attr-defined]

    @property
    def state(self) -> MockState:
        return self.server.state  # type: ignore[attr-defined]

    def do_HEAD(self) -> None:
        self.send_response(200)
        self.send_header("Content-Length", "0")
        self.end_headers()

    def do_GET(self) -> None:
        self._dispatch("GET")

    def do_POST(self) -> None:
        self._dispatch("POST")

    def _send(self, status: int, payload: dict[str, Any]) -> None:
        raw = json.dumps(payload).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def _dispatch(self, method: str) -> None:
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length) if length else b""
        if not self.path.startswith(API):
            self._send(404, {"success": False, "error": {"code": "not_found", "message": ""}})
            return
        path = self.path[len(API) :]
        with self.state.lock:
            self.state.requests.append((method, path))
        try:
            data = self._route(method, path, body)
        except DropConnection:
            self.close_connection = True
            try:
                self.connection.shutdown(2)
            except OSError:
                pass
            return
        except ApiFault as f:
            err = {"code": f.code, "message": f.message, **f.extra}
            self._send(f.status, {"success": False, "error": err})
            return
        self._send(201 if path == "/devices/pair" else 200, {"success": True, "data": data})

    # ---------------------------------------------------------------- auth
    def _verify(self, method: str, path: str, body: bytes, bearer: bool) -> Device:
        st = self.state
        h = self.headers
        dev_id, ts, nonce, sig = h.get("X-Device-Id"), h.get("X-Timestamp"), h.get("X-Nonce"), h.get("X-Signature")
        if not (dev_id and ts and nonce and sig):
            raise ApiFault(401, "invalid_signature", "missing headers")
        dev = st.devices.get(dev_id)
        if dev is None:
            raise ApiFault(401, "unknown_device")
        if dev.revoked:
            raise ApiFault(403, "device_revoked", "revoked")
        if not re.fullmatch(r"[0-9a-f]{32}", nonce):
            raise ApiFault(401, "invalid_nonce")
        if abs(time.time() - int(ts)) > 300:
            raise ApiFault(401, "clock_skew", extra={"server_time": int(time.time())})
        expected = _sign(dev.secret, method, path, ts, nonce, body)
        if not hmac.compare_digest(expected, sig):
            st.signature_failures += 1
            raise ApiFault(401, "invalid_signature")
        if nonce in st.nonces:
            raise ApiFault(401, "replay_detected")
        st.nonces.add(nonce)
        if bearer:
            auth = h.get("Authorization") or ""
            if auth != f"Bearer {dev.access_token}":
                raise ApiFault(401, "invalid_token")
            if time.time() > dev.access_exp:
                raise ApiFault(401, "token_expired")
        elif h.get("Authorization"):
            raise ApiFault(400, "unexpected_authorization")
        return dev

    # -------------------------------------------------------------- routes
    def _route(self, method: str, path: str, body: bytes) -> dict[str, Any]:
        st = self.state
        try:
            payload = json.loads(body) if body else {}
        except ValueError:
            raise ApiFault(400, "invalid_json")
        with st.lock:
            if method == "POST" and path == "/devices/pair":
                code = str(payload.get("pairing_code", "")).replace("-", "")
                if code not in st.pairing_codes:
                    raise ApiFault(422, "invalid_pairing_code", "bad code")
                st.pairing_codes.discard(code)
                dev = Device(
                    device_id=str(uuid.uuid4()),
                    name=payload.get("device_name", ""),
                    secret=secrets.token_bytes(32),
                    access_token=secrets.token_urlsafe(24),
                    access_exp=time.time() + st.access_ttl,
                    refresh_token=secrets.token_urlsafe(24),
                )
                st.devices[dev.device_id] = dev
                return {
                    "device_id": dev.device_id,
                    "access_token": dev.access_token,
                    "access_expires_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(dev.access_exp)),
                    "refresh_token": dev.refresh_token,
                    "signing_secret": base64.b64encode(dev.secret).decode(),
                    "heartbeat_interval": 1,
                    "server_time": int(time.time()),
                }
            if method == "POST" and path == "/devices/refresh":
                dev = self._verify(method, path, body, bearer=False)
                st.refresh_calls += 1
                token = payload.get("refresh_token")
                if token in dev.old_refresh:
                    dev.revoked = True
                    raise ApiFault(403, "device_revoked", "refresh token reuse")
                if token != dev.refresh_token:
                    raise ApiFault(401, "invalid_refresh_token")
                dev.old_refresh.add(dev.refresh_token)
                dev.refresh_token = secrets.token_urlsafe(24)
                dev.access_token = secrets.token_urlsafe(24)
                dev.access_exp = time.time() + st.access_ttl
                return {
                    "access_token": dev.access_token,
                    "access_expires_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(dev.access_exp)),
                    "refresh_token": dev.refresh_token,
                    "server_time": int(time.time()),
                }

            dev = self._verify(method, path, body, bearer=True)

            if method == "POST" and path == "/devices/heartbeat":
                dev.heartbeats.append(payload)
                cmds, dev.commands = dev.commands, []
                return {
                    "server_time": int(time.time()),
                    "next_heartbeat_seconds": st.config.get("heartbeat_interval", 1),
                    "device_name": dev.name,
                    "commands": cmds,
                    "config": dict(st.config),
                }
            m = re.fullmatch(r"/devices/commands/(\d+)/ack", path)
            if method == "POST" and m:
                dev.acks.append({"id": int(m.group(1)), **payload})
                return {"ok": True}
            if method == "GET" and path == "/devices/status":
                return {"device_id": dev.device_id, "name": dev.name, "status": "online", "revoked": dev.revoked}
            if method == "GET" and path == "/vps/config":
                return {"config": dict(st.config)}
            if method == "POST" and path == "/vps/jobs/next":
                active = set(payload.get("active_job_ids") or [])
                st.claims.append(payload)
                for job in st.jobs.values():
                    if job.device_id == dev.device_id and job.status in ("running", "paused") and job.id not in active:
                        return {"job": job.payload()}
                for job in st.jobs.values():
                    if job.status == "queued":
                        job.status = "running"
                        job.device_id = dev.device_id
                        job.attempt += 1
                        return {"job": job.payload()}
                return {"job": None}
            m = re.fullmatch(r"/vps/jobs/(\d+)/(progress|screenshot|complete|fail)", path)
            if method == "POST" and m:
                job = st.jobs.get(int(m.group(1)))
                action = m.group(2)
                if job is None:
                    raise ApiFault(404, "not_found")
                if action == "complete":
                    job.complete_calls += 1
                if job.device_id != dev.device_id or job.status not in ("running", "paused"):
                    if job.status == "cancelled" and action == "progress":
                        return {"job_status": "cancelled", "continue": False}
                    raise ApiFault(409, "not_claimed", f"job is {job.status}")
                return getattr(self, f"_job_{action}")(job, payload)
        raise ApiFault(404, "not_found")

    def _job_progress(self, job: Job, body: dict[str, Any]) -> dict[str, Any]:
        st = self.state
        job.progress.append(body)
        cur = body.get("current_url")
        if cur and cur != "about:blank" and not host_allowed(cur, st.config["allowed_domains"]):
            job.status = "failed"
            return {"job_status": "failed", "continue": False}
        if st.on_progress is not None:
            st.on_progress(job, body)
        return {"job_status": job.status, "continue": job.status == "running"}

    def _job_screenshot(self, job: Job, body: dict[str, Any]) -> dict[str, Any]:
        try:
            data = base64.b64decode(body.get("image_base64", ""), validate=True)
        except (binascii.Error, ValueError):
            raise ApiFault(422, "invalid_image")
        if len(data) > 5 * 1024 * 1024:
            raise ApiFault(422, "image_too_large")
        if body.get("mime") not in ("image/png", "image/jpeg"):
            raise ApiFault(422, "invalid_mime")
        if len(job.screenshots) >= 30:
            raise ApiFault(422, "too_many_screenshots")
        sid = str(uuid.uuid4())
        job.screenshots.append({**{k: v for k, v in body.items() if k != "image_base64"}, "data": data, "id": sid})
        return {"screenshot_id": sid}

    def _job_complete(self, job: Job, body: dict[str, Any]) -> dict[str, Any]:
        st = self.state
        result = body.get("result") or {}
        if not host_allowed(str(result.get("final_url") or ""), st.config["allowed_domains"]):
            job.status = "failed"
            raise ApiFault(422, "invalid_url", "final_url not allowed")
        job.status = "completed"
        job.result = result
        job.duration_ms = body.get("duration_ms")
        job.complete_accepted += 1
        if st.on_complete is not None:
            st.on_complete(job, body)
        return {"job_status": "completed"}

    def _job_fail(self, job: Job, body: dict[str, Any]) -> dict[str, Any]:
        st = self.state
        job.fails.append(body)
        if body.get("retryable") and job.attempt <= st.config["retry_count"]:
            job.status = "queued"
            job.device_id = None
            return {"job_status": "queued", "retry": True}
        job.status = "failed"
        return {"job_status": "failed", "retry": False}


class _Server(ThreadingHTTPServer):
    daemon_threads = True
    allow_reuse_address = True

    def __init__(self, *a: Any, **kw: Any) -> None:
        super().__init__(*a, **kw)
        self.conns: set[Any] = set()
        self.conn_lock = threading.Lock()

    def drop_connections(self) -> None:
        import socket as _s

        with self.conn_lock:
            conns = list(self.conns)
        for c in conns:
            try:
                c.shutdown(_s.SHUT_RDWR)
            except OSError:
                pass


class MockWebsite:
    """HTTP listener around a MockState; can go offline and come back on the same port."""

    def __init__(self, state: MockState | None = None, port: int = 0) -> None:
        self.state = state or MockState()
        self.port = port
        self._httpd: _Server | None = None
        self._thread: threading.Thread | None = None

    @property
    def url(self) -> str:
        return f"http://127.0.0.1:{self.port}"

    def start(self) -> MockWebsite:
        httpd = _Server(("127.0.0.1", self.port), _Handler)
        httpd.state = self.state  # type: ignore[attr-defined]
        self.port = httpd.server_address[1]
        self._httpd = httpd
        self._thread = threading.Thread(target=httpd.serve_forever, kwargs={"poll_interval": 0.05}, daemon=True)
        self._thread.start()
        return self

    def stop(self) -> None:
        if self._httpd is not None:
            self._httpd.shutdown()
            self._httpd.server_close()
            self._httpd.drop_connections()  # keep-alive sockets too: the site is really "down"
            self._httpd = None

    @property
    def running(self) -> bool:
        return self._httpd is not None
