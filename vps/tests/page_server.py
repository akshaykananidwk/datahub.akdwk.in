"""Local test web pages served on 127.0.0.1 (the browser visits these, never the internet)."""

from __future__ import annotations

import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Any
from urllib.parse import parse_qs, urlsplit


def _html(title: str, body: str = "") -> bytes:
    return (
        "<!doctype html><html><head><meta charset='utf-8'>"
        f"<title>{title}</title>"
        "<style>body{font-family:sans-serif;background:#f4f6fb;margin:40px}</style></head>"
        f"<body><h1>{title}</h1>{body}</body></html>"
    ).encode()


class _Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *args: Any) -> None:
        pass

    def _reply(self, status: int, body: bytes, ctype: str = "text/html; charset=utf-8", headers: dict[str, str] | None = None) -> None:
        self.send_response(status)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        for k, v in (headers or {}).items():
            self.send_header(k, v)
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self) -> None:
        parts = urlsplit(self.path)
        qs = parse_qs(parts.query)
        path = parts.path
        self.server.hits.append(path)  # type: ignore[attr-defined]
        port = self.server.server_address[1]
        if path in ("/", "/index.html"):
            self._reply(200, _html("Test Page", "<p>Hello from the local test server.</p>"))
        elif path == "/redirect":
            self._reply(302, b"", headers={"Location": "/index.html"})
        elif path == "/redirect-out":
            # 'localhost' is a different host from the allowlisted 127.0.0.1
            self._reply(302, b"", headers={"Location": f"http://localhost:{port}/index.html"})
        elif path == "/redirect-trick":
            self._reply(302, b"", headers={"Location": f"http://127.0.0.1.evil.example:{port}/index.html"})
        elif path == "/js-redirect-out":
            self._reply(200, _html("Leaving", f"<script>location.href='http://localhost:{port}/index.html'</script>"))
        elif path == "/slow":
            time.sleep(int(qs.get("ms", ["2000"])[0]) / 1000)
            self._reply(200, _html("Slow Page"))
        elif path == "/slowload":
            ms = qs.get("ms", ["2000"])[0]
            self._reply(200, _html("Slow Load", f"<img src='/slowimg?ms={ms}'>"))
        elif path == "/slowimg":
            time.sleep(int(qs.get("ms", ["2000"])[0]) / 1000)
            png = bytes.fromhex(
                "89504e470d0a1a0a0000000d4948445200000001000000010806000000"
                "1f15c4890000000d49444154789c6360000002000154a24f5d0000000049454e44ae426082"
            )
            self._reply(200, png, "image/png")
        elif path == "/late-render":
            # draws itself 800 ms AFTER the load event, like Google Maps tiles
            self._reply(200, _html("Late Render", "<script>window.addEventListener('load',()=>setTimeout(()=>{document.body.style.background='rgb(220,20,20)';document.body.innerHTML='';},800))</script>"))
        elif path.startswith("/maps/search/"):
            self._reply(200, _html("Maps Test", "<p>Map placeholder</p>"))
        elif path.startswith("/sorry/"):
            self._reply(429, _html("Unusual traffic from your computer network"))
        elif path == "/missing":
            self._reply(404, _html("Not Found"))
        else:
            self._reply(404, _html("Not Found"))


class _Server(ThreadingHTTPServer):
    daemon_threads = True
    allow_reuse_address = True


class PageServer:
    def __init__(self) -> None:
        self._httpd = _Server(("127.0.0.1", 0), _Handler)
        self._httpd.hits = []  # type: ignore[attr-defined]
        self.port = self._httpd.server_address[1]
        self._thread = threading.Thread(target=self._httpd.serve_forever, kwargs={"poll_interval": 0.05}, daemon=True)

    @property
    def hits(self) -> list[str]:
        return self._httpd.hits  # type: ignore[attr-defined]

    def url(self, path: str) -> str:
        return f"http://127.0.0.1:{self.port}{path}"

    def start(self) -> PageServer:
        self._thread.start()
        return self

    def stop(self) -> None:
        self._httpd.shutdown()
        self._httpd.server_close()
