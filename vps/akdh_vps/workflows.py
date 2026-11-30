"""Allowlisted browser workflows, URL builder, domain allowlist and URL-context parser.

Only three workflows exist. Each is a fixed list of step names; the server's
``steps`` list must be a subset (in order) of the workflow's allowed steps.
Nothing here reads page content: the search context is parsed from the URL.
"""

from __future__ import annotations

import ipaddress
import re
from dataclasses import dataclass
from typing import Any
from urllib.parse import parse_qs, quote_plus, unquote_plus, urlsplit

MAPS_SEARCH_BASE = "https://www.google.com/maps/search/"
MAX_QUERY_LENGTH = 300

# step name -> human description (also the only step names the worker executes)
STEP_NAMES: dict[str, str] = {
    "launch": "Start an isolated browser session",
    "navigate": "Open the start URL",
    "wait_load": "Wait for the page load event",
    "check": "Record page status (HTTP status, title, timing)",
    "screenshot": "Capture a screenshot",
    "context": "Parse the search context from the URL",
    "finish": "Close the session and report",
}

WORKFLOWS: dict[str, tuple[str, ...]] = {
    "open_url": ("launch", "navigate", "wait_load", "check", "screenshot", "context", "finish"),
    "google_maps_search": ("launch", "navigate", "wait_load", "check", "screenshot", "context", "finish"),
    "page_check": ("launch", "navigate", "wait_load", "check", "screenshot", "context", "finish"),
}

DEFAULT_STEPS: dict[str, list[str]] = {
    "open_url": ["launch", "navigate", "wait_load", "screenshot", "finish"],
    "google_maps_search": ["launch", "navigate", "wait_load", "screenshot", "context", "finish"],
    "page_check": ["launch", "navigate", "wait_load", "check", "screenshot", "finish"],
}

MANDATORY_STEPS = ("launch", "navigate", "finish")  # launch first, navigate second, finish last


class WorkflowError(Exception):
    """Job definition rejected by the worker (never retryable)."""

    def __init__(self, code: str, message: str) -> None:
        super().__init__(f"{code}: {message}")
        self.code = code
        self.message = message


class AllowlistViolation(WorkflowError):
    def __init__(self, url: str, where: str) -> None:
        super().__init__("domain_not_allowed", f"{where} URL host is not in allowed_domains: {redact_url(url)}")
        self.url = url
        self.where = where


# ------------------------------------------------------------------ allowlist


def _normalize_host(host: str) -> str:
    host = (host or "").strip().lower().rstrip(".")
    if host.startswith("[") and host.endswith("]"):
        host = host[1:-1]
    try:
        host = host.encode("idna").decode("ascii") if host and not _is_ip(host) else host
    except UnicodeError:
        return ""
    return host


def _is_ip(host: str) -> bool:
    try:
        ipaddress.ip_address(host)
        return True
    except ValueError:
        return False


def normalize_domains(domains: list[str] | tuple[str, ...]) -> list[str]:
    out: list[str] = []
    for d in domains or []:
        d = str(d).strip().lower()
        if "://" in d:
            d = urlsplit(d).hostname or ""
        d = d.split("/")[0]
        if d.startswith("*."):
            d = d[2:]
        d = d.lstrip(".")
        if d.count(":") == 1 and not d.startswith("["):  # strip a port ("127.0.0.1:8080")
            d = d.split(":")[0]
        d = _normalize_host(d)
        if d and d not in out:
            out.append(d)
    return out


def host_allowed(host: str, allowed_domains: list[str] | tuple[str, ...]) -> bool:
    """Exact match or a true subdomain (``maps.google.com`` for ``google.com``).

    ``google.com.evil.example`` / ``evilgoogle.com`` do not match. IP addresses
    and ``localhost`` only match an identical entry.
    """
    host = _normalize_host(host)
    if not host:
        return False
    for domain in normalize_domains(list(allowed_domains)):
        if host == domain:
            return True
        if _is_ip(host) or _is_ip(domain) or host == "localhost" or domain == "localhost":
            continue
        if "." not in domain:  # never allow a bare TLD such as "com"
            continue
        if host.endswith("." + domain):
            return True
    return False


def url_allowed(url: str, allowed_domains: list[str] | tuple[str, ...]) -> bool:
    try:
        parts = urlsplit(url)
    except ValueError:
        return False
    if parts.scheme not in ("http", "https"):
        return False
    if parts.username is not None or parts.password is not None:
        return False
    try:
        host = parts.hostname or ""
        _ = parts.port  # raises on garbage ports
    except ValueError:
        return False
    return host_allowed(host, allowed_domains)


def check_url(url: str, allowed_domains: list[str] | tuple[str, ...], where: str = "start") -> None:
    if not url_allowed(url, allowed_domains):
        raise AllowlistViolation(url, where)


def redact_url(url: str, limit: int = 200) -> str:
    """URL for logs: drop userinfo, keep it short."""
    try:
        p = urlsplit(url)
        netloc = p.hostname or ""
        if p.port:
            netloc += f":{p.port}"
        text = f"{p.scheme}://{netloc}{p.path}"
        if p.query:
            text += "?" + p.query
    except ValueError:
        text = "<invalid url>"
    return text[:limit]


# ------------------------------------------------------------ maps URL + context


def build_maps_search_url(query: str) -> str:
    query = " ".join((query or "").split())
    if not query:
        raise WorkflowError("invalid_command", "Search query is empty")
    if len(query) > MAX_QUERY_LENGTH:
        raise WorkflowError("invalid_command", "Search query is too long")
    return MAPS_SEARCH_BASE + quote_plus(query, safe="")


_COORD_RE = re.compile(r"^@(-?\d{1,3}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)(?:,.*)?$")
_SPLIT_RE = re.compile(r"\s+(?:in|near|at|around)\s+", re.IGNORECASE)


def split_query(query: str) -> tuple[str | None, str | None]:
    """``"hotels in dwarka"`` -> ``("hotels", "dwarka")``."""
    query = " ".join((query or "").split())
    if not query:
        return None, None
    parts = _SPLIT_RE.split(query, maxsplit=1)
    if len(parts) == 2 and parts[0] and parts[1]:
        return parts[0], parts[1]
    return query, None


def parse_search_context(url: str, fallback_query: str | None = None) -> dict[str, Any]:
    """Search context from a Google Maps URL (path ``/maps/search/<q>/@lat,lng,zoom``
    or ``?q=`` / ``?query=``). Never looks at page content."""
    query: str | None = None
    lat: float | None = None
    lng: float | None = None
    try:
        parts = urlsplit(url or "")
    except ValueError:
        parts = None
    if parts is not None:
        segments = [s for s in parts.path.split("/") if s]
        if "search" in segments:
            idx = segments.index("search")
            if idx + 1 < len(segments) and not segments[idx + 1].startswith("@"):
                query = unquote_plus(segments[idx + 1])
        for seg in segments:
            m = _COORD_RE.match(seg)
            if m:
                lat_v, lng_v = float(m.group(1)), float(m.group(2))
                if -90 <= lat_v <= 90 and -180 <= lng_v <= 180:
                    lat, lng = lat_v, lng_v
                break
        if not query and parts.query:
            qs = parse_qs(parts.query)
            for key in ("query", "q"):
                if qs.get(key):
                    query = qs[key][0]
                    break
    if not query and fallback_query:
        query = fallback_query
    query = " ".join(query.split())[:MAX_QUERY_LENGTH] if query else None
    keyword, location = split_query(query or "")
    return {"query": query, "keyword": keyword, "location": location, "latitude": lat, "longitude": lng}


# --------------------------------------------------------------- job definition


@dataclass(frozen=True)
class JobSpec:
    id: int | str
    uuid: str
    workflow: str
    command: str
    url: str
    steps: tuple[str, ...]
    browser_session_id: str
    timeout_seconds: int
    attempt: int

    def to_dict(self) -> dict[str, Any]:
        return {
            "id": self.id,
            "uuid": self.uuid,
            "workflow": self.workflow,
            "command": self.command,
            "url": self.url,
            "steps": list(self.steps),
            "browser_session_id": self.browser_session_id,
            "timeout_seconds": self.timeout_seconds,
            "attempt": self.attempt,
        }


def validate_steps(workflow: str, steps: list[Any] | None) -> tuple[str, ...]:
    allowed = WORKFLOWS[workflow]
    if not steps:
        steps = list(DEFAULT_STEPS[workflow])
    clean: list[str] = []
    for s in steps:
        if not isinstance(s, str) or s not in allowed:
            raise WorkflowError("invalid_steps", f"Step {str(s)[:40]!r} is not allowed for {workflow}")
        if s in clean:
            raise WorkflowError("invalid_steps", f"Step {s!r} appears twice")
        clean.append(s)
    for s in MANDATORY_STEPS:
        if s not in clean:
            raise WorkflowError("invalid_steps", f"Step {s!r} is required")
    if clean[0] != "launch" or clean[-1] != "finish" or clean[1] != "navigate":
        raise WorkflowError("invalid_steps", "Steps must start with launch, navigate and end with finish")
    return tuple(clean)


def parse_job(raw: dict[str, Any], allowed_domains: list[str], default_timeout: int) -> JobSpec:
    """Validate a job from ``/vps/jobs/next``. Raises :class:`WorkflowError`."""
    if not isinstance(raw, dict) or raw.get("id") is None:
        raise WorkflowError("invalid_job", "Job has no id")
    workflow = str(raw.get("workflow") or "")
    if workflow not in WORKFLOWS:
        raise WorkflowError("unsupported_workflow", f"Workflow {workflow[:40]!r} is not allowlisted")
    command = " ".join(str(raw.get("command") or "").split())[:2000]
    url = str(raw.get("url") or "").strip()
    if workflow == "google_maps_search":
        if not url:
            url = build_maps_search_url(command)
        path = urlsplit(url).path
        if not path.startswith("/maps/search/"):
            raise WorkflowError("invalid_url", "google_maps_search URL must be a /maps/search/ URL")
    elif not url:
        url = command
    if not url:
        raise WorkflowError("invalid_url", "Job has no URL")
    if not allowed_domains:
        raise WorkflowError("domain_not_allowed", "No allowed_domains configured by the server")
    check_url(url, allowed_domains, "start")
    steps = validate_steps(workflow, raw.get("steps"))
    try:
        timeout = int(raw.get("timeout_seconds") or default_timeout)
    except (TypeError, ValueError):
        timeout = default_timeout
    timeout = max(5, min(600, timeout))
    try:
        attempt = int(raw.get("attempt") or 1)
    except (TypeError, ValueError):
        attempt = 1
    return JobSpec(
        id=raw["id"],
        uuid=str(raw.get("uuid") or ""),
        workflow=workflow,
        command=command,
        url=url,
        steps=steps,
        browser_session_id=str(raw.get("browser_session_id") or raw.get("uuid") or raw["id"]),
        timeout_seconds=timeout,
        attempt=attempt,
    )


# ------------------------------------------------------ blocking page detection


def detect_interstitial(url: str, title: str | None, http_status: int | None) -> str | None:
    """Classify consent / CAPTCHA interstitials from URL, title and status only.

    The worker never interacts with these pages; it only reports them.
    """
    try:
        p = urlsplit(url or "")
        host = (p.hostname or "").lower()
        path = p.path.lower()
    except ValueError:
        host, path = "", ""
    t = (title or "").lower()
    if path.startswith("/sorry") or "/recaptcha/" in path or "captcha" in t or "unusual traffic" in t:
        return "captcha"
    if http_status == 429:
        return "captcha"
    if host.startswith("consent.") or "before you continue" in t:
        return "consent"
    return None
