import math

import pytest

from akdatahub_agent import processor as p


def sample(**overrides):
    item = {
        "source_ref": "mock:000123",
        "name": "  hotel   sea breeze ",
        "category": "Hotels",
        "address": "  12,\tBeach  Road\n Dwarka ",
        "phone": "98250 00012",
        "website": "example.com/seabreeze",
        "rating": "4.3",
        "review_count": "120",
        "city": "dwarka",
        "state": "Gujarat",
        "country": "India",
        "postal_code": "361335",
        "latitude": 22.24,
        "longitude": 68.96,
        "business_status": "OPERATIONAL",
        "data_type": "DEMO",
    }
    item.update(overrides)
    return item


def test_protocol_example_item():
    result, failure = p.process_item(sample())
    assert failure is None
    assert result == {
        "source_ref": "mock:000123",
        "name": "Hotel Sea Breeze",
        "category": "Hotels",
        "address": "12, Beach Road Dwarka",
        "phone": "+91 98250 00012",
        "website": "https://example.com/seabreeze",
        "rating": 4.3,
        "review_count": 120,
        "city": "Dwarka",
        "state": "Gujarat",
        "country": "India",
        "postal_code": "361335",
        "latitude": 22.24,
        "longitude": 68.96,
        "business_status": "OPERATIONAL",
        "data_type": "DEMO",
    }
    assert list(result) == list(p.RESULT_FIELDS)


@pytest.mark.parametrize(
    "raw, expected",
    [
        ("  a   b\t c \n", "a b c"),
        ("", None),
        ("   ", None),
        (None, None),
        (361335, "361335"),
        (12.0, "12"),
        ("x  y", "x y"),
    ],
)
def test_clean_text(raw, expected):
    assert p.clean_text(raw) == expected


@pytest.mark.parametrize(
    "raw, expected",
    [
        ("hotel sea breeze", "Hotel Sea Breeze"),
        ("HOTEL SEA BREEZE", "Hotel Sea Breeze"),
        ("o'reilly's inn", "O'reilly's Inn"),
        ("jean-paul / co (west)", "Jean-Paul / Co (West)"),
        ("new delhi", "New Delhi"),
    ],
)
def test_title_case(raw, expected):
    assert p.title_case(raw) == expected


def test_title_case_fields():
    result, _ = p.process_item(sample(name="ABC  restaurant", city="  NEW delhi ", state="tamil nadu", category="hotels"))
    assert result["name"] == "Abc Restaurant"
    assert result["city"] == "New Delhi"
    assert result["state"] == "Tamil Nadu"
    assert result["category"] == "hotels"  # only name/city/state are title-cased


@pytest.mark.parametrize(
    "raw, expected",
    [
        ("98250 00012", "+91 98250 00012"),
        ("9825000012", "+91 98250 00012"),
        ("098250-00012", "+91 98250 00012"),
        ("+91 98250 00012", "+91 98250 00012"),
        ("919825000012", "+91 98250 00012"),
        ("(+91) 98250-00012", "+91 98250 00012"),
        ("0288 2234", "0288 2234"),  # not 10 digits -> as-is
        ("  0288   223 456 ", "0288 223 456"),  # trunk-prefixed landline -> as-is (cleaned)
        ("98250 00012 / 98250 00013", "98250 00012 / 98250 00013"),
        ("", None),
        (None, None),
        ("9198250000", "+91 91982 50000"),  # 10 digits starting with 91 are kept
    ],
)
def test_phone(raw, expected):
    assert p.normalize_phone(raw) == expected


@pytest.mark.parametrize(
    "raw, expected",
    [
        ("example.com/seabreeze", "https://example.com/seabreeze"),
        ("WWW.Example.COM/Path?Q=1", "https://www.example.com/Path?Q=1"),
        ("HTTP://Example.com", "http://example.com"),
        ("https://Example.com:8443/A", "https://example.com:8443/A"),
        ("//cdn.Example.com/x", "https://cdn.example.com/x"),
        ("https://User@Example.COM/x", "https://User@example.com/x"),
        ("", None),
        ("   ", None),
        (None, None),
    ],
)
def test_website(raw, expected):
    assert p.normalize_website(raw) == expected


@pytest.mark.parametrize(
    "raw, expected",
    [
        ("4.3", 4.3),
        (4.25, 4.3),  # half-up, not banker's rounding
        ("4,7", 4.7),
        (7, 5.0),
        ("-2", 0.0),
        ("4.04", 4.0),
        ("n/a", None),
        (None, None),
        (float("nan"), None),
        (True, None),
        ("", None),
    ],
)
def test_rating(raw, expected):
    assert p.normalize_rating(raw) == expected


@pytest.mark.parametrize(
    "raw, expected",
    [("120", 120), (120, 120), ("1,234", 1234), (-5, 0), ("-5", 0), ("12.7", 12), (None, 0), ("abc", 0), ("120 reviews", 120), (float("inf"), 0)],
)
def test_review_count(raw, expected):
    assert p.normalize_review_count(raw) == expected


@pytest.mark.parametrize(
    "lat, lon, exp_lat, exp_lon",
    [
        (22.24, 68.96, 22.24, 68.96),
        ("22.24", "68.96", 22.24, 68.96),
        (91, 181, None, None),
        (-90, -180, -90.0, -180.0),
        ("x", None, None, None),
        (float("nan"), float("inf"), None, None),
        ("", "", None, None),
    ],
)
def test_coordinates(lat, lon, exp_lat, exp_lon):
    result, _ = p.process_item(sample(latitude=lat, longitude=lon))
    assert result["latitude"] == exp_lat
    assert result["longitude"] == exp_lon


@pytest.mark.parametrize("data_type", ["DEMO", "LIVE", " DEMO ", None, "demo"])
def test_data_type_copied_unchanged(data_type):
    result, _ = p.process_item(sample(data_type=data_type))
    assert result["data_type"] == data_type


def test_demo_never_upgraded_to_live():
    result, _ = p.process_item(sample(data_type="DEMO", business_status="LIVE"))
    assert result["data_type"] == "DEMO"


@pytest.mark.parametrize("name", ["", "   ", None, "\t\n"])
def test_missing_name_is_failure(name):
    result, failure = p.process_item(sample(name=name, source_ref=" mock:9 "))
    assert result is None
    assert failure == {"source_ref": "mock:9", "error": "missing_name"}


def test_missing_name_key():
    item = sample()
    del item["name"]
    result, failure = p.process_item(item)
    assert result is None and failure["error"] == "missing_name"


def test_missing_optional_fields_are_null():
    result, failure = p.process_item({"source_ref": "x", "name": "a"})
    assert failure is None
    assert result["website"] is None
    assert result["phone"] is None
    assert result["rating"] is None
    assert result["review_count"] == 0
    assert result["latitude"] is None
    assert set(result) == set(p.RESULT_FIELDS)


def test_unknown_fields_are_dropped():
    result, _ = p.process_item(sample(secret_internal="x"))
    assert "secret_internal" not in result


def test_process_batch_mixed():
    outcome = p.process_batch([sample(), sample(name=" "), "not-a-dict", sample(source_ref="mock:2")])
    assert len(outcome.results) == 2
    assert outcome.failed == [
        {"source_ref": "mock:000123", "error": "missing_name"},
        {"source_ref": None, "error": "invalid_item"},
    ]


def test_process_batch_empty():
    outcome = p.process_batch(None)
    assert outcome.results == [] and outcome.failed == []


def test_input_not_mutated():
    item = sample()
    snapshot = dict(item)
    p.process_item(item)
    assert item == snapshot


def test_rating_type_is_float():
    result, _ = p.process_item(sample(rating=4))
    assert isinstance(result["rating"], float) and not math.isnan(result["rating"])
