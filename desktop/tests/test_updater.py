"""Update verification, agent-side update flow, separate updater and release tools."""

import base64
import hashlib
import json
import subprocess
import sys
from pathlib import Path

import pytest
from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey

from akdatahub_agent.update_verify import UpdateVerificationError, verify_release, verify_signature
from akdatahub_agent.updater_client import UpdateError, UpdaterClient, is_newer, parse_version

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "updater"))
import akdh_updater  # noqa: E402


def keypair():
    key = Ed25519PrivateKey.generate()
    pub = base64.b64encode(key.public_key().public_bytes(serialization.Encoding.Raw, serialization.PublicFormat.Raw)).decode()
    return key, pub


def signed_file(tmp_path, content=b"MZ fake installer payload" * 100, key=None):
    key = key or Ed25519PrivateKey.generate()
    path = tmp_path / "AKDataHubAgentSetup-1.1.0.exe"
    path.write_bytes(content)
    sha = hashlib.sha256(content).hexdigest()
    sig = base64.b64encode(key.sign(sha.encode())).decode()
    return path, sha, sig


# ------------------------------------------------------------- verification


def test_valid_release_accepted(tmp_path):
    key, pub = keypair()
    path, sha, sig = signed_file(tmp_path, key=key)
    assert verify_release(path, sha, sig, pub) == sha
    assert verify_release(path, sha.upper(), sig, pub) == sha


def test_tampered_file_rejected(tmp_path):
    key, pub = keypair()
    path, sha, sig = signed_file(tmp_path, key=key)
    data = bytearray(path.read_bytes())
    data[10] ^= 0xFF
    path.write_bytes(bytes(data))
    with pytest.raises(UpdateVerificationError, match="SHA-256 mismatch"):
        verify_release(path, sha, sig, pub)


def test_tampered_file_with_matching_hash_but_wrong_signature(tmp_path):
    key, pub = keypair()
    path, _sha, sig = signed_file(tmp_path, key=key)
    path.write_bytes(b"evil installer")
    evil_sha = hashlib.sha256(b"evil installer").hexdigest()  # attacker updates advertised hash
    with pytest.raises(UpdateVerificationError, match="signature"):
        verify_release(path, evil_sha, sig, pub)


def test_wrong_key_rejected(tmp_path):
    key, _ = keypair()
    _, other_pub = keypair()
    path, sha, sig = signed_file(tmp_path, key=key)
    with pytest.raises(UpdateVerificationError, match="signature"):
        verify_release(path, sha, sig, other_pub)


@pytest.mark.parametrize("bad_sig", ["", "not base64!!", base64.b64encode(b"short").decode(), base64.b64encode(b"\0" * 64).decode()])
def test_malformed_signature_rejected(tmp_path, bad_sig):
    key, pub = keypair()
    path, sha, _ = signed_file(tmp_path, key=key)
    with pytest.raises(UpdateVerificationError):
        verify_release(path, sha, bad_sig, pub)


def test_missing_or_bad_public_key(tmp_path):
    key, _ = keypair()
    path, sha, sig = signed_file(tmp_path, key=key)
    with pytest.raises(UpdateVerificationError, match="No update signing key"):
        verify_release(path, sha, sig, "")
    with pytest.raises(UpdateVerificationError, match="32 raw bytes"):
        verify_release(path, sha, sig, base64.b64encode(b"x" * 31).decode())


def test_malformed_sha_rejected(tmp_path):
    key, pub = keypair()
    path, _, sig = signed_file(tmp_path, key=key)
    with pytest.raises(UpdateVerificationError, match="malformed"):
        verify_release(path, "abc", sig, pub)


def test_signature_is_over_hex_string_not_raw_digest():
    key, pub = keypair()
    sha = hashlib.sha256(b"x").hexdigest()
    raw_digest_sig = base64.b64encode(key.sign(bytes.fromhex(sha))).decode()
    assert not verify_signature(sha, raw_digest_sig, pub)
    assert verify_signature(sha, base64.b64encode(key.sign(sha.encode())).decode(), pub)


def test_version_compare():
    assert parse_version("1.10.0") == (1, 10, 0)
    assert parse_version("v2.0") == (2, 0, 0)
    assert is_newer("1.0.1", "1.0.0") and is_newer("1.10.0", "1.9.9")
    assert not is_newer("1.0.0", "1.0.0") and not is_newer("0.9", "1.0.0")


# ---------------------------------------------------------- agent-side flow


def _publish(server, tmp_path, key, version="1.1.0", tamper=False):
    content = b"installer-bytes-" * 4096
    sha = hashlib.sha256(content).hexdigest()
    sig = base64.b64encode(key.sign(sha.encode())).decode()
    server.state.files["setup.exe"] = content + (b"X" if tamper else b"")
    server.state.update = {"available": True, "version": version, "download_url": f"{server.url}/files/setup.exe",
                           "sha256": sha, "signature": sig, "notes": "Bug fixes"}
    return sha, sig


def test_check_download_verify_and_launch(server, paired, tmp_path):
    key, pub = keypair()
    sha, sig = _publish(server, tmp_path, key)
    launched = []
    updater_src = tmp_path / "app" / "akdh_updater.exe"
    updater_src.parent.mkdir()
    updater_src.write_bytes(b"updater-binary")
    uc = UpdaterClient(paired, public_key_b64=pub, launcher=launched.append, app_dir=tmp_path / "app",
                       updater_path=updater_src, temp_root=tmp_path)
    info = uc.check()
    assert info.version == "1.1.0" and info.sha256 == sha
    assert server.state.requests[-1]["signed_path"] == "/agent/updates/latest?current=1.0.0"
    uc.apply(info)
    argv = launched[0]
    installer = Path(argv[argv.index("--installer") + 1])
    assert installer.read_bytes() == server.state.files["setup.exe"]
    staged = Path(argv[0])
    assert staged.parent == installer.parent and staged != updater_src  # runs from a temp copy
    assert argv[argv.index("--sha256") + 1] == sha
    assert argv[argv.index("--signature") + 1] == sig
    assert argv[argv.index("--expected-version") + 1] == "1.1.0"
    assert int(argv[argv.index("--pid") + 1]) > 0
    assert Path(argv[argv.index("--app-dir") + 1]) == tmp_path / "app"


def test_tampered_download_is_rejected_and_cleaned(server, paired, tmp_path):
    key, pub = keypair()
    _publish(server, tmp_path, key, tamper=True)
    launched = []
    uc = UpdaterClient(paired, public_key_b64=pub, launcher=launched.append, temp_root=tmp_path)
    info = uc.check()
    with pytest.raises(UpdateError, match="SHA-256"):
        uc.apply(info)
    assert launched == []
    assert not list(tmp_path.glob("akdh-update-*"))


def test_download_signed_with_wrong_key_rejected(server, paired, tmp_path):
    key, _ = keypair()
    _, other_pub = keypair()
    _publish(server, tmp_path, key)
    uc = UpdaterClient(paired, public_key_b64=other_pub, launcher=lambda argv: None, temp_root=tmp_path)
    with pytest.raises(UpdateError, match="signature"):
        uc.apply(uc.check())


def test_updates_disabled_without_embedded_key(server, paired, tmp_path):
    key, _ = keypair()
    _publish(server, tmp_path, key)
    uc = UpdaterClient(paired, public_key_b64="", launcher=lambda argv: None, temp_root=tmp_path)
    with pytest.raises(UpdateError, match="no update signing key"):
        uc.apply(uc.check())


def test_not_newer_version_ignored(server, paired, tmp_path):
    key, pub = keypair()
    _publish(server, tmp_path, key, version="1.0.0")
    assert UpdaterClient(paired, public_key_b64=pub).check() is None
    server.state.update = {"available": False}
    assert UpdaterClient(paired, public_key_b64=pub).check() is None


def test_runtime_apply_update_requests_exit(server, runtime, tmp_path):
    key, pub = keypair()
    server.state.add_pairing_code("ABCD-EFGH")
    runtime.pair("ABCD-EFGH", server.url, "pc")
    _publish(server, tmp_path, key)
    launched = []
    runtime._updater_factory = lambda client: UpdaterClient(client, public_key_b64=pub, launcher=launched.append,
                                                           updater_path=Path(akdh_updater.__file__), temp_root=tmp_path)
    exits = []
    runtime.on_exit_request = lambda: exits.append(True)
    info = runtime.check_for_update()
    runtime.apply_update(info)
    assert launched and exits == [True]
    assert launched[0][1].endswith("akdh_updater.py")
    assert not runtime.is_running  # agent stopped before handing over


# ------------------------------------------------------------ the updater


@pytest.fixture
def install(tmp_path):
    app = tmp_path / "AKDataHub"
    (app / "_internal").mkdir(parents=True)
    (app / "AKDataHubAgent.exe").write_bytes(b"old exe")
    (app / "version.txt").write_text("1.0.0")
    (app / "_internal" / "lib.dll").write_bytes(b"old lib")
    return app


def _request(install, installer, sha, sig, **kw):
    return akdh_updater.UpdateRequest(installer=installer, sha256=sha, signature=sig, pid=0, app_dir=install,
                                      expected_version="1.1.0", from_version="1.0.0", **kw)


def test_updater_success(tmp_path, install):
    key, pub = keypair()
    installer, sha, sig = signed_file(tmp_path, key=key)
    ran, launched = [], []

    def fake_installer(argv):
        ran.append(list(argv))
        (install / "AKDataHubAgent.exe").write_bytes(b"new exe")
        (install / "version.txt").write_text("1.1.0")
        return 0

    history = tmp_path / "history.json"
    ok = akdh_updater.run_update(_request(install, installer, sha, sig), public_key_b64=pub, run_installer=fake_installer,
                                 launch=launched.append, history_file=history)
    assert ok
    argv = ran[0]
    assert argv[0] == str(installer)
    for flag in ("/VERYSILENT", "/SUPPRESSMSGBOXES", "/NORESTART"):
        assert flag in argv
    assert f"/DIR={install}" in argv
    backup = install.with_name("AKDataHub.bak")
    assert (backup / "AKDataHubAgent.exe").read_bytes() == b"old exe"  # rollback copy kept
    entry = json.loads(history.read_text())[-1]
    assert entry["result"] == "success" and entry["to_version"] == "1.1.0" and entry["from_version"] == "1.0.0"
    assert launched == [[str(install / "AKDataHubAgent.exe"), "--minimized"]]
    assert not installer.exists()  # installer cleaned up


def test_updater_rolls_back_on_installer_failure(tmp_path, install):
    key, pub = keypair()
    installer, sha, sig = signed_file(tmp_path, key=key)

    def broken_installer(argv):
        (install / "AKDataHubAgent.exe").unlink()
        (install / "_internal" / "lib.dll").write_bytes(b"half-written")
        (install / "junk.tmp").write_bytes(b"junk")
        return 5

    history = tmp_path / "history.json"
    launched = []
    ok = akdh_updater.run_update(_request(install, installer, sha, sig), public_key_b64=pub, run_installer=broken_installer,
                                 launch=launched.append, history_file=history)
    assert not ok
    assert (install / "AKDataHubAgent.exe").read_bytes() == b"old exe"
    assert (install / "_internal" / "lib.dll").read_bytes() == b"old lib"
    assert not (install / "junk.tmp").exists()
    entry = json.loads(history.read_text())[-1]
    assert entry["result"] == "failed" and entry["rolled_back"] is True and "code 5" in entry["error"]
    assert launched  # old version relaunched


def test_updater_rolls_back_on_version_mismatch(tmp_path, install):
    key, pub = keypair()
    installer, sha, sig = signed_file(tmp_path, key=key)

    def wrong_version(argv):
        (install / "version.txt").write_text("0.9.0")
        return 0

    history = tmp_path / "history.json"
    ok = akdh_updater.run_update(_request(install, installer, sha, sig), public_key_b64=pub, run_installer=wrong_version,
                                 launch=lambda a: None, history_file=history)
    assert not ok
    assert (install / "version.txt").read_text() == "1.0.0"
    assert json.loads(history.read_text())[-1]["rolled_back"] is True


@pytest.mark.parametrize("attack", ["tamper", "wrong_key"])
def test_updater_reverifies_and_never_runs_bad_installer(tmp_path, install, attack):
    key, pub = keypair()
    installer, sha, sig = signed_file(tmp_path, key=key)
    if attack == "tamper":
        installer.write_bytes(b"swapped after the agent verified it")
    else:
        _, pub = keypair()
    ran = []
    history = tmp_path / "history.json"
    ok = akdh_updater.run_update(_request(install, installer, sha, sig), public_key_b64=pub,
                                 run_installer=lambda argv: ran.append(argv) or 0, launch=lambda a: None, history_file=history)
    assert not ok and ran == []
    entry = json.loads(history.read_text())[-1]
    assert "Verification failed" in entry["error"] and entry["rolled_back"] is False
    assert (install / "AKDataHubAgent.exe").read_bytes() == b"old exe"


def test_updater_aborts_if_agent_does_not_exit(tmp_path, install):
    key, pub = keypair()
    installer, sha, sig = signed_file(tmp_path, key=key)
    proc = subprocess.Popen([sys.executable, "-c", "import time; time.sleep(30)"])
    try:
        req = _request(install, installer, sha, sig)
        req.pid = proc.pid
        ran = []
        ok = akdh_updater.run_update(req, public_key_b64=pub, run_installer=lambda a: ran.append(a) or 0,
                                     launch=lambda a: None, history_file=tmp_path / "h.json", pid_timeout=0.3)
        assert not ok and ran == []
    finally:
        proc.kill()
        proc.wait()


def test_updater_waits_for_pid_exit():
    proc = subprocess.Popen([sys.executable, "-c", "import time; time.sleep(0.3)"])
    assert akdh_updater.wait_for_pid(proc.pid, timeout=10)
    proc.wait()


def test_updater_cli_args(tmp_path):
    req = akdh_updater.parse_args(["--installer", str(tmp_path / "s.exe"), "--sha256", "ab", "--signature", "c2ln",
                                   "--pid", "123", "--app-dir", str(tmp_path)])
    assert req.pid == 123 and req.app_dir == tmp_path.resolve() and req.relaunch


# ------------------------------------------------------------------- tools


def test_gen_keypair_and_sign_release_roundtrip(tmp_path):
    key_file = tmp_path / "k.pem"
    out = subprocess.run([sys.executable, str(ROOT / "tools" / "gen_keypair.py"), "--out", str(key_file)],
                         capture_output=True, text=True, check=True)
    pub = json.loads(out.stdout)["public_key_b64"]
    installer = tmp_path / "setup.exe"
    installer.write_bytes(b"release" * 1000)
    signed = subprocess.run([sys.executable, str(ROOT / "tools" / "sign_release.py"), "--key", str(key_file), "--file",
                             str(installer), "--version", "1.1.0"], capture_output=True, text=True, check=True)
    meta = json.loads(signed.stdout)
    assert meta["public_key"] == pub and meta["version"] == "1.1.0"
    assert verify_release(installer, meta["sha256"], meta["signature"], pub) == meta["sha256"]
    printed = subprocess.run([sys.executable, str(ROOT / "tools" / "sign_release.py"), "--key", str(key_file),
                              "--print-public-key"], capture_output=True, text=True, check=True)
    assert printed.stdout.strip() == pub


def test_sign_release_accepts_raw_base64_seed(tmp_path):
    seed = bytes(range(32))
    key_file = tmp_path / "seed.b64"
    key_file.write_text(base64.b64encode(seed).decode())
    installer = tmp_path / "setup.exe"
    installer.write_bytes(b"abc")
    meta = json.loads(subprocess.run([sys.executable, str(ROOT / "tools" / "sign_release.py"), "--key", str(key_file),
                                      "--file", str(installer)], capture_output=True, text=True, check=True).stdout)
    pub = base64.b64encode(Ed25519PrivateKey.from_private_bytes(seed).public_key().public_bytes(
        serialization.Encoding.Raw, serialization.PublicFormat.Raw)).decode()
    assert verify_release(installer, meta["sha256"], meta["signature"], pub)
