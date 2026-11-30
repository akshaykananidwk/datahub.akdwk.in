import pytest

from akdh_vps import workflows as wf

GOOGLE = ["google.com", "example.com"]


@pytest.mark.parametrize(
    "url",
    [
        "https://google.com/",
        "https://www.google.com/maps/search/hotels+in+dwarka",
        "https://maps.google.com/x",
        "http://example.com/page",
        "https://WWW.GOOGLE.COM./maps",  # case + trailing dot
        "https://google.com:443/",
    ],
)
def test_allowed_urls(url):
    assert wf.url_allowed(url, GOOGLE)


@pytest.mark.parametrize(
    "url",
    [
        "https://google.com.evil.example/",  # suffix trick
        "https://evilgoogle.com/",  # no dot boundary
        "https://google.com@evil.example/",  # userinfo trick -> host evil.example
        "https://user:pw@google.com/",  # userinfo never allowed
        "https://evil.example/?u=https://google.com",
        "https://evil.example/google.com",
        "ftp://google.com/",
        "javascript:alert(1)",
        "file:///etc/passwd",
        "data:text/html,hi",
        "about:blank",
        "https://xn--ggle-0nda.com/",  # punycode lookalike
        "https://127.0.0.1/",
        "http://localhost/",
        "https://google.com:99999/",  # invalid port
        "",
    ],
)
def test_disallowed_urls(url):
    assert not wf.url_allowed(url, GOOGLE)


def test_ip_and_localhost_need_exact_entry():
    assert wf.url_allowed("http://127.0.0.1:8080/x", ["127.0.0.1"])
    assert not wf.url_allowed("http://127.0.0.2/x", ["127.0.0.1"])
    assert not wf.url_allowed("http://localhost:8080/", ["127.0.0.1"])
    assert wf.url_allowed("http://localhost:8080/", ["localhost"])
    assert not wf.url_allowed("http://a.localhost/", ["localhost"])
    assert not wf.url_allowed("http://1.127.0.0.1/", ["127.0.0.1"])


def test_domain_normalisation():
    assert wf.normalize_domains(["*.Google.com", ".example.com", "https://foo.org/path", "127.0.0.1:8080", "", "google.com"]) == [
        "google.com",
        "example.com",
        "foo.org",
        "127.0.0.1",
    ]
    # a bare TLD entry never allows everything
    assert not wf.url_allowed("https://evil.com/", ["com"])


def test_maps_url_builder():
    assert wf.build_maps_search_url("hotels in dwarka") == "https://www.google.com/maps/search/hotels+in+dwarka"
    assert wf.build_maps_search_url("  café & bar / 24x7 ") == "https://www.google.com/maps/search/caf%C3%A9+%26+bar+%2F+24x7"
    with pytest.raises(wf.WorkflowError):
        wf.build_maps_search_url("   ")
    with pytest.raises(wf.WorkflowError):
        wf.build_maps_search_url("x" * 400)


def test_context_parser_from_url_only():
    ctx = wf.parse_search_context("https://www.google.com/maps/search/hotels+in+dwarka/@22.2442,68.9685,14z?entry=ttu")
    assert ctx == {"query": "hotels in dwarka", "keyword": "hotels", "location": "dwarka", "latitude": 22.2442, "longitude": 68.9685}
    ctx = wf.parse_search_context("https://www.google.com/maps/search/caf%C3%A9+%26+bar")
    assert ctx["query"] == "café & bar" and ctx["location"] is None
    ctx = wf.parse_search_context("https://www.google.com/maps/search/?api=1&query=dentist+near+rajkot")
    assert (ctx["keyword"], ctx["location"]) == ("dentist", "rajkot")
    ctx = wf.parse_search_context("https://www.google.com/maps/@22.1,68.2,12z", fallback_query="pharmacy in okha")
    assert ctx["query"] == "pharmacy in okha" and ctx["latitude"] == 22.1
    assert wf.parse_search_context("https://www.google.com/maps/search/x/@999,999,1z")["latitude"] is None
    assert wf.parse_search_context("not a url")["query"] is None


def _job(**kw):
    base = {
        "id": 12,
        "uuid": "u",
        "workflow": "open_url",
        "command": "https://example.com/",
        "url": "https://example.com/",
        "steps": ["launch", "navigate", "wait_load", "screenshot", "context", "finish"],
        "browser_session_id": "s1",
        "timeout_seconds": 60,
        "attempt": 1,
    }
    base.update(kw)
    return base


def test_parse_job_ok_and_defaults():
    spec = wf.parse_job(_job(), GOOGLE, 60)
    assert spec.steps[0] == "launch" and spec.steps[-1] == "finish"
    spec = wf.parse_job(_job(workflow="google_maps_search", command="hotels in dwarka", url="", steps=None), GOOGLE, 30)
    assert spec.url == "https://www.google.com/maps/search/hotels+in+dwarka"
    assert spec.steps == tuple(wf.DEFAULT_STEPS["google_maps_search"])
    assert wf.parse_job(_job(timeout_seconds=100000), GOOGLE, 60).timeout_seconds == 600


@pytest.mark.parametrize(
    "kw,code",
    [
        ({"workflow": "scrape_listings"}, "unsupported_workflow"),
        ({"workflow": "shell"}, "unsupported_workflow"),
        ({"url": "https://google.com.evil.example/"}, "domain_not_allowed"),
        ({"url": "file:///etc/passwd"}, "domain_not_allowed"),
        ({"steps": ["launch", "navigate", "click", "finish"]}, "invalid_steps"),
        ({"steps": ["launch", "navigate", "evaluate", "finish"]}, "invalid_steps"),
        ({"steps": ["navigate", "launch", "finish"]}, "invalid_steps"),
        ({"steps": ["launch", "navigate", "screenshot"]}, "invalid_steps"),
        ({"steps": ["launch", "navigate", "navigate", "finish"]}, "invalid_steps"),
        ({"workflow": "google_maps_search", "url": "https://www.google.com/search?q=x"}, "invalid_url"),
    ],
)
def test_parse_job_rejections(kw, code):
    with pytest.raises(wf.WorkflowError) as ei:
        wf.parse_job(_job(**kw), GOOGLE, 60)
    assert ei.value.code == code


def test_parse_job_requires_allowlist():
    with pytest.raises(wf.WorkflowError) as ei:
        wf.parse_job(_job(), [], 60)
    assert ei.value.code == "domain_not_allowed"


def test_interstitial_detection_is_url_title_status_only():
    assert wf.detect_interstitial("https://www.google.com/sorry/index?continue=x", "", 429) == "captcha"
    assert wf.detect_interstitial("https://consent.google.com/ml?continue=x", "Before you continue to Google Maps", 200) == "consent"
    assert wf.detect_interstitial("https://www.google.com/maps/search/x", "x - Google Maps", 200) is None


def test_redact_url_drops_userinfo():
    assert "pw" not in wf.redact_url("https://u:pw@google.com/x?q=1")
