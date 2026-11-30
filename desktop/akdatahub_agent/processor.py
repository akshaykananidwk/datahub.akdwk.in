"""Pure, in-memory normalisation of leased items (AGENT_PROTOCOL.md section 5).

Rules:

1. Trim/collapse whitespace on all strings; Title Case ``name``, ``city``, ``state``.
2. ``phone`` -> ``+91 XXXXX XXXXX`` when it holds 10 digits (after stripping a
   leading ``0`` from 11 digits or ``91`` from 12 digits); otherwise kept
   as-is (whitespace-cleaned). Ten digits that still start with ``0`` (e.g. a
   landline written with its trunk prefix) are not a national number and are
   kept as-is.
3. ``website``: add ``https://`` when there is no scheme; lowercase host; empty -> null.
4. ``rating`` -> float clamped 0-5 rounded to 1 dp; ``review_count`` -> int >= 0.
5. ``latitude``/``longitude`` -> float or null (valid ranges only).
6. ``data_type`` is copied through unchanged (the agent never upgrades DEMO).
7. An item without a ``name`` after trimming fails with ``missing_name``.

Nothing here performs I/O; records never touch the disk.
"""

from __future__ import annotations

import math
import re
from dataclasses import dataclass, field
from decimal import ROUND_HALF_UP, Decimal, InvalidOperation
from typing import Any
from urllib.parse import urlsplit, urlunsplit

RESULT_FIELDS: tuple[str, ...] = (
    "source_ref",
    "name",
    "category",
    "address",
    "phone",
    "website",
    "rating",
    "review_count",
    "city",
    "state",
    "country",
    "postal_code",
    "latitude",
    "longitude",
    "business_status",
    "data_type",
)
TITLE_CASE_FIELDS = frozenset({"name", "city", "state"})
TEXT_FIELDS = (
    "source_ref",
    "name",
    "category",
    "address",
    "city",
    "state",
    "country",
    "postal_code",
    "business_status",
)

_SCHEME_RE = re.compile(r"^[A-Za-z][A-Za-z0-9+.\-]*://")
_WORD_BOUNDARY = frozenset(" -/(")


# ------------------------------------------------------------------ primitives


def clean_text(value: Any) -> str | None:
    """Collapse runs of whitespace, trim; empty -> None. Non-strings are stringified."""
    if value is None or isinstance(value, (dict, list, tuple, set)):
        return None
    if isinstance(value, bool):
        value = "true" if value else "false"
    elif isinstance(value, float):
        if math.isnan(value) or math.isinf(value):
            return None
        value = repr(value) if not value.is_integer() else str(int(value))
    text = " ".join(str(value).split())
    return text or None


def title_case(text: str | None) -> str | None:
    """Title Case without ``str.title()``'s apostrophe bug ("o'reilly's" ->
    "O'reilly's"). A letter is upper-cased at the start or after a space,
    hyphen, slash or opening parenthesis; all other letters are
    lower-cased."""
    if not text:
        return text
    out: list[str] = []
    prev = " "
    for ch in text.lower():
        out.append(ch.upper() if prev in _WORD_BOUNDARY else ch)
        prev = ch
    return "".join(out)


def normalize_phone(value: Any) -> str | None:
    text = clean_text(value)
    if text is None:
        return None
    digits = "".join(ch for ch in text if ch.isdigit() and ch.isascii())
    if len(digits) == 12 and digits.startswith("91"):
        digits = digits[2:]
    elif len(digits) == 11 and digits.startswith("0"):
        digits = digits[1:]
    if len(digits) == 10 and digits[0] != "0":  # a national number never starts with 0
        return f"+91 {digits[:5]} {digits[5:]}"
    return text


def normalize_website(value: Any) -> str | None:
    text = clean_text(value)
    if text is None:
        return None
    if text.startswith("//"):
        text = "https:" + text
    elif not _SCHEME_RE.match(text):
        text = "https://" + text
    try:
        parts = urlsplit(text)
    except ValueError:
        return text
    netloc = parts.netloc
    if "@" in netloc:
        userinfo, _, hostport = netloc.rpartition("@")
        netloc = f"{userinfo}@{hostport.lower()}"
    else:
        netloc = netloc.lower()
    if not netloc:
        return None
    return urlunsplit((parts.scheme.lower(), netloc, parts.path, parts.query, parts.fragment))


def _to_float(value: Any) -> float | None:
    if value is None or isinstance(value, bool):
        return None
    if isinstance(value, (int, float)):
        number = float(value)
    else:
        text = clean_text(value)
        if text is None:
            return None
        if "," in text and "." not in text:
            text = text.replace(",", ".")
        try:
            number = float(text)
        except ValueError:
            return None
    if math.isnan(number) or math.isinf(number):
        return None
    return number


def normalize_rating(value: Any) -> float | None:
    number = _to_float(value)
    if number is None:
        return None
    number = min(5.0, max(0.0, number))
    try:
        rounded = Decimal(repr(number)).quantize(Decimal("0.1"), rounding=ROUND_HALF_UP)
    except InvalidOperation:
        return None
    return float(rounded)


def normalize_review_count(value: Any) -> int:
    if value is None or isinstance(value, bool):
        return 0
    if isinstance(value, int):
        return max(0, value)
    if isinstance(value, float):
        if math.isnan(value) or math.isinf(value):
            return 0
        return max(0, int(value))
    text = clean_text(value)
    if text is None:
        return 0
    compact = text.replace(",", "").replace("_", "").replace(" ", "")
    try:
        return max(0, int(float(compact)))
    except (ValueError, OverflowError):
        match = re.search(r"\d+", compact)
        return int(match.group()) if match else 0


def normalize_coordinate(value: Any, limit: float) -> float | None:
    number = _to_float(value)
    if number is None or not (-limit <= number <= limit):
        return None
    return number


# ------------------------------------------------------------------ item level


@dataclass
class BatchOutcome:
    results: list[dict[str, Any]] = field(default_factory=list)
    failed: list[dict[str, Any]] = field(default_factory=list)


def process_item(item: Any) -> tuple[dict[str, Any] | None, dict[str, Any] | None]:
    """Return ``(result, None)`` on success or ``(None, failure)``."""
    if not isinstance(item, dict):
        return None, {"source_ref": None, "error": "invalid_item"}

    source_ref = clean_text(item.get("source_ref"))
    name = title_case(clean_text(item.get("name")))
    if not name:
        return None, {"source_ref": source_ref, "error": "missing_name"}

    result: dict[str, Any] = {}
    for key in TEXT_FIELDS:
        value = clean_text(item.get(key))
        if key in TITLE_CASE_FIELDS:
            value = title_case(value)
        result[key] = value
    result["name"] = name
    result["phone"] = normalize_phone(item.get("phone"))
    result["website"] = normalize_website(item.get("website"))
    result["rating"] = normalize_rating(item.get("rating"))
    result["review_count"] = normalize_review_count(item.get("review_count"))
    result["latitude"] = normalize_coordinate(item.get("latitude"), 90.0)
    result["longitude"] = normalize_coordinate(item.get("longitude"), 180.0)
    result["data_type"] = item.get("data_type")  # rule 6: unchanged, never upgraded

    return {key: result.get(key) for key in RESULT_FIELDS}, None


def process_batch(items: list[Any] | None) -> BatchOutcome:
    outcome = BatchOutcome()
    for item in items or []:
        try:
            result, failure = process_item(item)
        except Exception:  # defensive: one bad record must not sink the batch
            ref = item.get("source_ref") if isinstance(item, dict) else None
            outcome.failed.append({"source_ref": clean_text(ref), "error": "processing_error"})
            continue
        if result is not None:
            outcome.results.append(result)
        elif failure is not None:
            outcome.failed.append(failure)
    return outcome
