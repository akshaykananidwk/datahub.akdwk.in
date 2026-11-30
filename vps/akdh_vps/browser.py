"""BrowserManager: one long-lived Playwright + Chrome process, one isolated
BrowserContext per job session.

Playwright's sync API is bound to the thread that started it, so every
browser operation runs on a dedicated "browser" thread; the public methods
submit work to that thread and wait for the result. Callers only ever get
plain data back (never Playwright objects).

Compliance: the manager only navigates, waits for load, reads the page URL,
HTTP status and title, and takes screenshots. It does not read page DOM
content, does not click / type, does not set a custom user agent, uses no
stealth plugins and no proxies. Main-frame navigations to hosts outside the
allowlist are aborted and reported as a violation.
"""

from __future__ import annotations

import logging
import os
import queue
import shutil
import signal
import struct
import subprocess
import threading
import time
from collections import OrderedDict
from collections.abc import Callable
from concurrent.futures import Future
from concurrent.futures import TimeoutError as FutureTimeout
from dataclasses import dataclass, field
from typing import Any, TypeVar

import psutil

from .workflows import AllowlistViolation, redact_url, url_allowed


SETTLE_IDLE_SECONDS = 15.0
SETTLE_PAINT_MS = 1500

log = logging.getLogger(__name__)

T = TypeVar("T")
MAX_SCREENSHOT_BYTES = 5 * 1024 * 1024
MAX_KEPT_SESSIONS = 3
GOOGLE_CHROME_PATH = "/opt/google/chrome/chrome"
WATCHDOG_INTERVAL = 2.0


# ----------------------------------------------------------------- errors


class BrowserError(Exception):
    """Base class. ``retryable`` tells the server whether to re-queue the job."""

    retryable = True
    code = "browser_error"


class BrowserCrashed(BrowserError):
    code = "browser_crash"


class BrowserUnavailable(BrowserError):
    code = "browser_unavailable"


class NavigationTimeout(BrowserError):
    code = "timeout"


class NavigationFailed(BrowserError):
    code = "network_error"


class BrowserBusy(BrowserError):
    code = "browser_busy"


class SessionMissing(BrowserError):
    code = "session_missing"


# --------------------------------------------------------------- settings


@dataclass
class BrowserSettings:
    headless: bool = True
    channel: str = "chrome"
    sandbox: str = "auto"  # auto | on | off
    timeout_seconds: int = 60
    viewport_width: int = 1366
    viewport_height: int = 768
    auto_restart: bool = True
    session_cleanup: bool = True
    allow_root: bool = False


@dataclass
class _Session:
    session_id: str
    context: Any
    page: Any
    allowed_domains: list[str]
    violations: list[str] = field(default_factory=list)
    nav_chain: list[str] = field(default_factory=list)
    crashed: bool = False
    http_status: int | None = None
    nav_started: float = 0.0


def image_size(data: bytes) -> tuple[int | None, int | None]:
    """Width/height from a PNG or JPEG header (no image library needed)."""
    if data[:8] == b"\x89PNG\r\n\x1a\n" and len(data) >= 24:
        w, h = struct.unpack(">II", data[16:24])
        return int(w), int(h)
    if data[:2] == b"\xff\xd8":
        i = 2
        while i + 9 < len(data):
            if data[i] != 0xFF:
                i += 1
                continue
            marker = data[i + 1]
            if marker in (0xD8, 0x01) or 0xD0 <= marker <= 0xD7:
                i += 2
                continue
            seg_len = struct.unpack(">H", data[i + 2 : i + 4])[0]
            if 0xC0 <= marker <= 0xCF and marker not in (0xC4, 0xC8, 0xCC):
                h, w = struct.unpack(">HH", data[i + 5 : i + 9])
                return int(w), int(h)
            i += 2 + seg_len
    return None, None


# ----------------------------------------------------------------- manager


class BrowserManager:
    def __init__(self, settings_provider: Callable[[], BrowserSettings]) -> None:
        self._settings_provider = settings_provider
        self._queue: queue.Queue[tuple[Callable[[], Any], Future[Any]] | None] = queue.Queue()
        self._thread: threading.Thread | None = None
        self._thread_lock = threading.Lock()
        # browser-thread-only state
        self._pw: Any = None
        self._browser: Any = None
        self._sessions: OrderedDict[str, _Session] = OrderedDict()
        self._xvfb: subprocess.Popen[bytes] | None = None
        self._sandbox_works: bool | None = None
        self._launched_headless: bool | None = None
        # shared, read without the thread
        self._status_lock = threading.Lock()
        self._status = "stopped"
        self._disconnected = False
        self.current_url: str | None = None
        self.browser_version: str | None = None
        self.executable: str | None = None
        self.restart_count = 0
        self.launch_count = 0
        self.sandbox_enabled: bool | None = None
        self.last_error: str | None = None

    # ------------------------------------------------------- thread plumbing

    def _ensure_thread(self) -> None:
        with self._thread_lock:
            if self._thread is None or not self._thread.is_alive():
                self._thread = threading.Thread(target=self._run, name="browser", daemon=True)
                self._thread.start()

    def _run(self) -> None:
        while True:
            try:
                item = self._queue.get(timeout=WATCHDOG_INTERVAL)
            except queue.Empty:
                self._watchdog()
                continue
            if item is None:
                return
            fn, fut = item
            if not fut.set_running_or_notify_cancel():
                continue
            try:
                fut.set_result(fn())
            except BaseException as exc:  # delivered to the caller
                fut.set_exception(exc)

    def _call(self, fn: Callable[[], T], timeout: float | None = None) -> T:
        if threading.current_thread() is self._thread:
            return fn()
        self._ensure_thread()
        fut: Future[T] = Future()
        self._queue.put((fn, fut))
        try:
            return fut.result(timeout=timeout)
        except FutureTimeout as exc:
            if fut.cancel():
                raise BrowserBusy("Browser is busy") from exc
            # the operation is running and hung: kill Chrome so Playwright returns
            log.error("Browser operation exceeded %.0fs; killing Chrome", timeout or 0)
            self.kill_browser_processes()
            try:
                return fut.result(timeout=30)
            except FutureTimeout:
                raise BrowserCrashed("Browser operation hung") from exc

    @property
    def status(self) -> str:
        with self._status_lock:
            return self._status

    def _set_status(self, value: str) -> None:
        with self._status_lock:
            self._status = value

    def settings(self) -> BrowserSettings:
        return self._settings_provider()

    # --------------------------------------------------------------- launch

    def _connected(self) -> bool:
        try:
            return self._browser is not None and self._browser.is_connected() and not self._disconnected
        except Exception:
            return False

    def _start_display(self, s: BrowserSettings) -> dict[str, str] | None:
        if s.headless or os.environ.get("DISPLAY"):
            return None
        if self._xvfb is not None and self._xvfb.poll() is None:
            return {"DISPLAY": self._xvfb_display}
        xvfb = shutil.which("Xvfb")
        if not xvfb:
            raise BrowserUnavailable("Headed mode needs a display: install xvfb or set headless=true")
        display = f":{90 + os.getpid() % 9}"
        # -nolisten tcp: the virtual display is never reachable over the network
        self._xvfb = subprocess.Popen(
            [xvfb, display, "-screen", "0", f"{s.viewport_width}x{s.viewport_height}x24", "-nolisten", "tcp"],
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        self._xvfb_display = display
        time.sleep(0.5)
        if self._xvfb.poll() is not None:
            raise BrowserUnavailable("Xvfb failed to start")
        return {"DISPLAY": display}

    def _launch(self) -> None:
        s = self.settings()
        if os.geteuid() == 0 and not s.allow_root:
            raise BrowserUnavailable("Refusing to run Chrome as root")
        from playwright.sync_api import sync_playwright

        self._set_status("starting")
        if self._pw is None:
            self._pw = sync_playwright().start()
        display_env = self._start_display(s)
        env = None
        if display_env:
            env = {k: v for k, v in os.environ.items()}
            env.update(display_env)
        kwargs: dict[str, Any] = {
            "headless": s.headless,
            "timeout": 60_000,
            "args": ["--disable-dev-shm-usage"],
            "handle_sigint": False,
            "handle_sigterm": False,
            "handle_sighup": False,
        }
        if env:
            kwargs["env"] = env
        if s.channel == "chrome" and os.path.exists(GOOGLE_CHROME_PATH):
            kwargs["channel"] = "chrome"  # Playwright resolves this to /opt/google/chrome/chrome
            self.executable = GOOGLE_CHROME_PATH
        else:
            if s.channel == "chrome":
                log.warning("Google Chrome not found; falling back to Playwright Chromium")
            self.executable = self._pw.chromium.executable_path
            if not self.executable or not os.path.exists(self.executable):
                raise BrowserUnavailable("No browser installed: install Google Chrome or run 'playwright install chromium'")

        sandbox_options: list[bool]
        if os.geteuid() == 0 or s.sandbox == "off":
            sandbox_options = [False]  # Chrome cannot sandbox as root (tests only)
        elif s.sandbox == "on":
            sandbox_options = [True]
        elif self._sandbox_works is False:
            sandbox_options = [False]
        else:
            sandbox_options = [True, False]

        last_exc: Exception | None = None
        for sandbox in sandbox_options:
            try:
                browser = self._pw.chromium.launch(chromium_sandbox=sandbox, **kwargs)
            except Exception as exc:
                last_exc = exc
                if sandbox and len(sandbox_options) > 1:
                    log.warning("Chrome sandbox unavailable on this host; launching without it")
                    self._sandbox_works = False
                continue
            if sandbox:
                self._sandbox_works = True
            self.sandbox_enabled = sandbox
            self._browser = browser
            self._disconnected = False
            browser.on("disconnected", lambda _b: self._on_disconnected())
            self.browser_version = browser.version
            self._launched_headless = s.headless
            self.launch_count += 1
            self._set_status("idle")
            log.info("Browser started (%s %s, headless=%s, sandbox=%s)", kwargs.get("channel", "chromium"), self.browser_version, s.headless, sandbox)
            return
        self._set_status("error")
        self.last_error = f"launch failed: {type(last_exc).__name__}"
        raise BrowserUnavailable(f"Chrome failed to start: {str(last_exc)[:300]}") from last_exc

    def _watchdog(self) -> None:
        """Idle-time crash detection: Playwright only dispatches the 'disconnected'
        event while a call is in flight, so also check the Chrome process directly."""
        if self._browser is None or self.status == "stopped":
            return
        dead = self._disconnected or not self.browser_process_pids()
        if not dead:
            return
        if not self._disconnected:
            self._on_disconnected()
        if self._sessions:
            return  # the running job notices on its next call and fails retryable
        if self.settings().auto_restart:
            log.warning("Browser process died while idle; restarting")
            self._teardown_browser()
            self.restart_count += 1
            try:
                self._launch()
            except BrowserError as exc:
                log.error("Browser restart failed: %s", exc)

    def _on_disconnected(self) -> None:
        self._disconnected = True
        for sess in self._sessions.values():
            sess.crashed = True
        if self.status != "stopped":
            log.error("Browser process disconnected (crash or kill)")
            self._set_status("error")
            self.last_error = "browser disconnected"

    def _teardown_browser(self) -> None:
        for sess in list(self._sessions.values()):
            try:
                sess.context.close()
            except Exception:
                pass
        self._sessions.clear()
        if self._browser is not None:
            try:
                self._browser.close()
            except Exception:
                pass
        self._browser = None
        self.current_url = None

    def _ensure_running(self) -> None:
        s = self.settings()
        if self._connected():
            if self._launched_headless is not None and self._launched_headless != s.headless and not self._sessions:
                log.info("Headless setting changed; restarting browser")
                self._teardown_browser()
            else:
                return
        if self._browser is not None:
            # was running and died
            if not s.auto_restart:
                raise BrowserCrashed("Browser is not running and auto_restart is disabled")
            log.warning("Restarting crashed browser")
            self._teardown_browser()
            self.restart_count += 1
        self._launch()

    # ------------------------------------------------------------ lifecycle

    def start(self) -> None:
        self._call(self._ensure_running, timeout=120)

    def stop(self) -> None:
        def _stop() -> None:
            self._set_status("stopped")
            self._teardown_browser()
            if self._pw is not None:
                try:
                    self._pw.stop()
                except Exception:
                    pass
                self._pw = None
            if self._xvfb is not None:
                self._xvfb.terminate()
                try:
                    self._xvfb.wait(5)
                except subprocess.TimeoutExpired:
                    self._xvfb.kill()
                self._xvfb = None

        if self._thread is None:
            return
        try:
            self._call(_stop, timeout=60)
        except Exception:
            log.exception("Error while stopping browser")

    def shutdown(self) -> None:
        self.stop()
        if self._thread is not None and self._thread.is_alive():
            self._queue.put(None)
            self._thread.join(10)
        self._thread = None

    def restart(self) -> None:
        def _restart() -> None:
            self._teardown_browser()
            self.restart_count += 1
            self._launch()

        self._call(_restart, timeout=120)

    def is_running(self) -> bool:
        return self._browser is not None and not self._disconnected and self.status in ("idle", "running")

    # -------------------------------------------------------------- sessions

    def open_session(self, session_id: str, allowed_domains: list[str]) -> None:
        """New isolated BrowserContext (cookies, storage, cache) + page for a job."""

        def _open() -> None:
            self._ensure_running()
            s = self.settings()
            existing = self._sessions.get(session_id)
            if existing is not None and not existing.crashed:
                existing.allowed_domains = list(allowed_domains)
                existing.violations.clear()
                existing.nav_chain.clear()
                self._sessions.move_to_end(session_id)
                try:
                    if existing.page.is_closed():
                        existing.page = existing.context.new_page()
                        self._wire_page(existing)
                    self._set_status("running")
                    return
                except Exception:
                    self._close_session(session_id)
            try:
                context = self._browser.new_context(
                    viewport={"width": s.viewport_width, "height": s.viewport_height},
                    accept_downloads=False,
                    java_script_enabled=True,
                    service_workers="block",
                )
                context.set_default_timeout(s.timeout_seconds * 1000)
                context.set_default_navigation_timeout(s.timeout_seconds * 1000)
                sess = _Session(session_id=session_id, context=context, page=None, allowed_domains=list(allowed_domains))

                def _guard(route: Any) -> None:
                    req = route.request
                    try:
                        is_main_nav = req.is_navigation_request() and req.frame.parent_frame is None
                    except Exception:
                        is_main_nav = req.is_navigation_request()
                    if is_main_nav and not url_allowed(req.url, sess.allowed_domains):
                        sess.violations.append(req.url)
                        log.warning("Blocked navigation to non-allowlisted URL %s", redact_url(req.url))
                        route.abort("blockedbyclient")
                    else:
                        route.fallback()

                context.route(lambda u: not url_allowed(u, sess.allowed_domains), _guard)
                def _close_popup(p: Any) -> None:
                    # popups are never used by the allowlisted workflows
                    if sess.page is not None and p is not sess.page:
                        try:
                            p.close()
                        except Exception:
                            pass

                context.on("page", _close_popup)
                sess.page = context.new_page()
                self._wire_page(sess)
            except Exception as exc:
                raise self._translate(exc) from exc
            self._sessions[session_id] = sess
            self._set_status("running")

        self._call(_open, timeout=150)

    def _wire_page(self, sess: _Session) -> None:
        page = sess.page

        def _on_request(req: Any) -> None:
            try:
                if not req.is_navigation_request() or req.frame != page.main_frame:
                    return
            except Exception:
                return
            sess.nav_chain.append(req.url)
            if not url_allowed(req.url, sess.allowed_domains):
                sess.violations.append(req.url)

        def _on_crash(_p: Any) -> None:
            sess.crashed = True
            log.error("Page crashed")

        page.on("request", _on_request)
        page.on("crash", _on_crash)

    def _get(self, session_id: str) -> _Session:
        sess = self._sessions.get(session_id)
        if sess is None:
            raise SessionMissing("Browser session is not open")
        if sess.crashed or not self._connected():
            raise BrowserCrashed("Browser crashed during the job")
        return sess

    def _check_violation(self, sess: _Session, where: str) -> None:
        if sess.violations:
            raise AllowlistViolation(sess.violations[0], where)

    def _translate(self, exc: Exception) -> Exception:
        if isinstance(exc, (BrowserError, AllowlistViolation)):
            return exc
        from playwright.sync_api import Error as PwError
        from playwright.sync_api import TimeoutError as PwTimeout

        text = str(exc)
        if isinstance(exc, PwTimeout):
            return NavigationTimeout(text.splitlines()[0][:300] if text else "Timed out")
        if not self._connected() or any(k in text for k in ("Target page, context or browser has been closed", "Target closed", "Browser closed", "browser has disconnected", "Page crashed")):
            return BrowserCrashed("Browser crashed or was closed during the job")
        if isinstance(exc, PwError) and "net::ERR_" in text:
            code = text[text.index("net::ERR_") :].split()[0]
            return NavigationFailed(f"Navigation failed ({code})")
        return BrowserError(text.splitlines()[0][:300] if text else type(exc).__name__)

    def navigate(self, session_id: str, url: str, timeout_seconds: int) -> dict[str, Any]:
        def _nav() -> dict[str, Any]:
            sess = self._get(session_id)
            sess.violations.clear()
            sess.nav_chain.clear()
            if not url_allowed(url, sess.allowed_domains):
                raise AllowlistViolation(url, "start")
            sess.nav_started = time.monotonic()
            try:
                resp = sess.page.goto(url, wait_until="commit", timeout=timeout_seconds * 1000)
            except Exception as exc:
                self._check_violation(sess, "redirect")
                raise self._translate(exc) from exc
            self._check_violation(sess, "redirect")
            final_url = sess.page.url
            if not url_allowed(final_url, sess.allowed_domains):
                raise AllowlistViolation(final_url, "final")
            sess.http_status = resp.status if resp is not None else None
            self.current_url = final_url
            return {
                "url": final_url,
                "http_status": sess.http_status,
                "elapsed_ms": int((time.monotonic() - sess.nav_started) * 1000),
                "redirects": max(0, len(sess.nav_chain) - 1),
            }

        return self._call(_nav, timeout=timeout_seconds + 60)

    def wait_load(self, session_id: str, timeout_seconds: int) -> dict[str, Any]:
        def _wait() -> dict[str, Any]:
            sess = self._get(session_id)
            try:
                sess.page.wait_for_load_state("load", timeout=timeout_seconds * 1000)
            except Exception as exc:
                self._check_violation(sess, "redirect")
                raise self._translate(exc) from exc
            self._check_violation(sess, "redirect")
            load_ms = int((time.monotonic() - sess.nav_started) * 1000)
            # Script-rendered pages (Google Maps) draw after the load event. Give them a bounded,
            # best-effort settle period (network idle, then a short paint delay) so the
            # screenshot shows the rendered page. Never fails the job.
            idle_budget = max(0.0, min(SETTLE_IDLE_SECONDS, timeout_seconds - load_ms / 1000 - 5))
            if idle_budget > 0:
                try:
                    sess.page.wait_for_load_state("networkidle", timeout=int(idle_budget * 1000))
                except Exception:
                    pass  # long-polling pages never go idle; the budget bounds the wait
                try:
                    sess.page.wait_for_timeout(SETTLE_PAINT_MS)
                except Exception as exc:
                    raise self._translate(exc) from exc
            self._check_violation(sess, "redirect")
            final_url = sess.page.url
            if not url_allowed(final_url, sess.allowed_domains):
                raise AllowlistViolation(final_url, "final")
            self.current_url = final_url
            return {"url": final_url, "load_ms": load_ms, "settled_ms": int((time.monotonic() - sess.nav_started) * 1000)}

        return self._call(_wait, timeout=timeout_seconds + 60)

    def page_info(self, session_id: str) -> dict[str, Any]:
        """URL, HTTP status and title only (no DOM content)."""

        def _info() -> dict[str, Any]:
            sess = self._get(session_id)
            self._check_violation(sess, "redirect")
            final_url = sess.page.url
            if not url_allowed(final_url, sess.allowed_domains):
                raise AllowlistViolation(final_url, "final")
            try:
                title = sess.page.title()
            except Exception as exc:
                raise self._translate(exc) from exc
            return {"url": final_url, "http_status": sess.http_status, "title": (title or "")[:500]}

        return self._call(_info, timeout=90)

    def screenshot(self, session_id: str, fmt: str = "png", quality: int = 80, full_page: bool = False) -> dict[str, Any]:
        def _shot() -> dict[str, Any]:
            sess = self._get(session_id)
            self._check_violation(sess, "redirect")
            final_url = sess.page.url
            if not url_allowed(final_url, sess.allowed_domains):
                raise AllowlistViolation(final_url, "final")
            kind = "jpeg" if fmt == "jpeg" else "png"
            try:
                opts: dict[str, Any] = {"type": kind, "full_page": full_page, "timeout": 30_000, "animations": "allow"}
                if kind == "jpeg":
                    opts["quality"] = max(10, min(100, int(quality)))
                data = sess.page.screenshot(**opts)
                if len(data) > MAX_SCREENSHOT_BYTES:
                    # too large: fall back to a viewport JPEG at decreasing quality
                    for q in (70, 50, 30):
                        data = sess.page.screenshot(type="jpeg", quality=q, full_page=False, timeout=30_000)
                        kind = "jpeg"
                        if len(data) <= MAX_SCREENSHOT_BYTES:
                            break
            except Exception as exc:
                raise self._translate(exc) from exc
            if len(data) > MAX_SCREENSHOT_BYTES:
                raise BrowserError("Screenshot exceeds 5 MB")
            w, h = image_size(data)
            return {"data": data, "mime": f"image/{kind}", "width": w, "height": h, "url": final_url}

        return self._call(_shot, timeout=120)

    def close_session(self, session_id: str, force: bool = False) -> None:
        def _close() -> None:
            sess = self._sessions.get(session_id)
            if sess is None:
                return
            if force or self.settings().session_cleanup or sess.crashed:
                self._close_session(session_id)
            else:
                # keep cookies/storage for the same browser_session_id, but no open page
                try:
                    sess.page.goto("about:blank", timeout=10_000)
                except Exception:
                    self._close_session(session_id)
                while len(self._sessions) > MAX_KEPT_SESSIONS:
                    self._close_session(next(iter(self._sessions)))
            self.current_url = None
            if self._connected():
                self._set_status("idle")

        try:
            self._call(_close, timeout=60)
        except Exception:
            log.warning("Could not close browser session cleanly")

    def _close_session(self, session_id: str) -> None:
        sess = self._sessions.pop(session_id, None)
        if sess is not None:
            try:
                sess.context.close()
            except Exception:
                pass

    def open_sessions(self) -> int:
        return len(self._sessions)

    # ---------------------------------------------------------------- health

    def health_check(self, timeout: float = 90.0) -> dict[str, Any]:
        """Launch if needed, open a throwaway context, screenshot about:blank."""

        def _health() -> dict[str, Any]:
            started = time.monotonic()
            self._ensure_running()
            ctx = self._browser.new_context(viewport={"width": 800, "height": 600})
            try:
                page = ctx.new_page()
                page.goto("about:blank", timeout=15_000)
                png = page.screenshot(type="png", timeout=15_000)
            finally:
                ctx.close()
            if not self._sessions:
                self._set_status("idle")
            return {
                "ok": png[:8] == b"\x89PNG\r\n\x1a\n",
                "browser_status": self.status,
                "browser_version": self.browser_version,
                "sandbox": self.sandbox_enabled,
                "headless": self._launched_headless,
                "screenshot_bytes": len(png),
                "ms": int((time.monotonic() - started) * 1000),
            }

        try:
            return self._call(_health, timeout=timeout)
        except BrowserBusy:
            return {"ok": None, "busy": True, "browser_status": self.status, "browser_version": self.browser_version}
        except Exception as exc:
            err = self._translate(exc) if not isinstance(exc, BrowserError) else exc
            self.last_error = str(err)[:200]
            return {"ok": False, "browser_status": self.status, "error": str(err)[:200]}

    # ----------------------------------------------------- process utilities

    def browser_process_pids(self) -> list[int]:
        """PIDs of the main Chrome processes launched by this worker."""
        pids: list[int] = []
        try:
            for child in psutil.Process().children(recursive=True):
                try:
                    cmd = child.cmdline()
                except (psutil.NoSuchProcess, psutil.AccessDenied):
                    continue
                if any("--remote-debugging-pipe" in c for c in cmd) and not any(c.startswith("--type=") for c in cmd):
                    pids.append(child.pid)
        except psutil.Error:
            pass
        return pids

    def kill_browser_processes(self) -> int:
        killed = 0
        for pid in self.browser_process_pids():
            try:
                os.kill(pid, signal.SIGKILL)
                killed += 1
            except OSError:
                pass
        return killed
