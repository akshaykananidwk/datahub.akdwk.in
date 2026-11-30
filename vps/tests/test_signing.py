"""Same vectors as desktop/tests/test_signing.py: the VPS uses the identical scheme."""

import base64
import re

import pytest

from akdh_vps import signing

KEY = base64.b64decode("AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=")  # bytes 0x00..0x1f


def test_string_to_sign_layout():
    sts = signing.string_to_sign("post", "/agent/jobs/12/batch", 1764500000, "ab" * 16, b"{}")
    assert sts.split("\n") == [
        "POST",
        "/agent/jobs/12/batch",
        "1764500000",
        "ab" * 16,
        "44136fa355b3678a1146ad16f7e8649e94fb4fc21fe77e8310c060f61caaff8a",
    ]


def test_known_vector_post():
    body = b'{"status":"done"}'
    sig = signing.sign(KEY, "POST", "/devices/commands/5/ack", 1764500000, "0123456789abcdef0123456789abcdef", body)
    assert sig == "f5518eecef0dd2233e3849531414f82794a96a6b3d58f9c0447c898ac0df80d5"


def test_known_vector_get_with_query_and_empty_body():
    sig = signing.sign(KEY, "GET", "/agent/updates/latest?current=1.0.0", "1764500000", "ffeeddccbbaa99887766554433221100", b"")
    assert sig == "ac9f98733ef04cb53748eb6aa53f54dde8b628e0211d39e06e3afa77fe3c8a33"


def test_vps_path_vector_matches_independent_hmac():
    import hashlib
    import hmac

    body = b'{"active_job_ids":[]}'
    ts, nonce = "1764500000", "00112233445566778899aabbccddeeff"
    sts = "\n".join(["POST", "/vps/jobs/next", ts, nonce, hashlib.sha256(body).hexdigest()])
    expected = hmac.new(KEY, sts.encode(), hashlib.sha256).hexdigest()
    assert signing.sign(KEY, "POST", "/vps/jobs/next", ts, nonce, body) == expected


def test_empty_body_hash_is_sha256_of_empty_string():
    assert signing.body_sha256(b"") == "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"


def test_nonce_format_and_uniqueness():
    nonces = {signing.new_nonce() for _ in range(5000)}
    assert len(nonces) == 5000
    assert all(re.fullmatch(r"[0-9a-f]{32}", n) for n in nonces)


def test_verify_detects_tampering():
    args = ("POST", "/devices/heartbeat", 1, "a" * 32, b'{"x":1}')
    sig = signing.sign(KEY, *args)
    assert signing.verify(KEY, sig, *args)
    assert not signing.verify(KEY, sig, "POST", "/devices/heartbeat", 1, "a" * 32, b'{"x":2}')
    assert not signing.verify(b"other-key", sig, *args)


def test_path_must_be_relative_to_api_base():
    with pytest.raises(ValueError):
        signing.string_to_sign("GET", "devices/status", 1, "a" * 32, b"")
