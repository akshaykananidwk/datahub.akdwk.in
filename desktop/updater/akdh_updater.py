"""AK DataHub Desktop Agent - updater.

Launched by the agent (from a temp copy, so the installer can replace the
installed updater too):

    akdh_updater.exe --installer PATH --sha256 HEX --signature B64 --pid PID
                     --app-dir DIR [--expected-version X.Y.Z] [--from-version X.Y.Z]

Steps:
 1. wait for the agent process (PID) to exit - a running exe is never replaced
 2. re-verify SHA-256 and the Ed25519 signature with the embedded public key
 3. back up the app dir to ``<app-dir>.bak`` (rollback copy)
 4. run the Inno Setup installer silently
 5. check the new exe and ``version.txt``
 6. on any failure restore the backup (rollback)
 7. append to ``%APPDATA%/AKDataHub/update_history.json``
 8. relaunch the agent
"""

from __future__ import annotations

import argparse
import json
import logging
import os
import shutil
import subprocess
import sys
import time
from collections.abc import Callable, Sequence
from dataclasses import dataclass
from datetime import datetime, timezone
from logging.handlers import RotatingFileHandler
from pathlib import Path

if not getattr(sys, "frozen", False):  # running from source: make the package importable
    sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

from akdatahub_agent import paths  # noqa: E402
from akdatahub_agent.update_keys import get_update_public_key  # noqa: E402
from akdatahub_agent.update_verify import UpdateVerificationError, verify_release  # noqa: E402

log = logging.getLogger("akdh_updater")

AGENT_EXE_NAME = "AKDataHubAgent.exe"
VERSION_FILE = "version.txt"
INSTALLER_FLAGS = ("/VERYSILENT", "/SUPPRESSMSGBOXES", "/NORESTART", "/SP-")
INSTALLER_TIMEOUT = 15 * 60
PID_WAIT_TIMEOUT = 120.0
HISTORY_LIMIT = 50

InstallerRunner = Callable[[Sequence[str]], int]
Launcher = Callable[[Sequence[str]], None]


class UpdateFailed(Exception):
    pass


@dataclass
class UpdateRequest:
    installer: Path
    sha256: str
    signature: str
    pid: int
    app_dir: Path
    expected_version: str = ""
    from_version: str = ""
    agent_exe: str = AGENT_EXE_NAME
    relaunch: bool = True


# ------------------------------------------------------------------ helpers


def wait_for_pid(pid: int, timeout: float = PID_WAIT_TIMEOUT) -> bool:
    """True once ``pid`` has exited (or never existed)."""
    if pid <= 0 or pid == os.getpid():
        return True
    try:
        import psutil

        try:
            proc = psutil.Process(pid)
        except psutil.NoSuchProcess:
            return True
        try:
            proc.wait(timeout=timeout)
            return True
        except psutil.TimeoutExpired:
            return False
    except ImportError:  # pragma: no cover - psutil is bundled
        deadline = time.monotonic() + timeout
        while time.monotonic() < deadline:
            try:
                os.kill(pid, 0)
            except OSError:
                return True
            time.sleep(0.5)
        return False


def backup_dir_for(app_dir: Path) -> Path:
    return app_dir.with_name(app_dir.name + ".bak")


def make_backup(app_dir: Path) -> Path:
    candidates = [backup_dir_for(app_dir), paths.app_data_dir() / "backup" / (app_dir.name + ".bak")]
    last_error: Exception | None = None
    for target in candidates:
        try:
            if target.exists():
                shutil.rmtree(target)
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copytree(app_dir, target, symlinks=True)
            log.info("Backup created at %s", target)
            return target
        except OSError as exc:
            last_error = exc
            log.warning("Backup to %s failed: %s", target, exc)
    raise UpdateFailed(f"Could not back up application directory: {last_error}")


def restore_backup(backup: Path, app_dir: Path) -> None:
    log.warning("Rolling back from %s", backup)
    if app_dir.exists():
        for child in app_dir.iterdir():
            try:
                if child.is_dir() and not child.is_symlink():
                    shutil.rmtree(child)
                else:
                    child.unlink()
            except OSError as exc:
                log.error("Rollback could not remove %s: %s", child.name, exc)
    else:
        app_dir.mkdir(parents=True)
    shutil.copytree(backup, app_dir, symlinks=True, dirs_exist_ok=True)
    log.info("Rollback complete")


def read_version_file(app_dir: Path) -> str:
    try:
        return (app_dir / VERSION_FILE).read_text(encoding="utf-8").strip()
    except OSError:
        return ""


def default_installer_runner(argv: Sequence[str]) -> int:
    kwargs: dict = {}
    if sys.platform == "win32":
        kwargs["creationflags"] = 0x08000000  # CREATE_NO_WINDOW
    completed = subprocess.run(list(argv), timeout=INSTALLER_TIMEOUT, check=False, **kwargs)
    return completed.returncode


def default_launcher(argv: Sequence[str]) -> None:
    kwargs: dict = {"close_fds": True}
    if sys.platform == "win32":
        kwargs["creationflags"] = 0x00000008 | 0x00000200  # DETACHED_PROCESS | NEW_PROCESS_GROUP
    else:
        kwargs["start_new_session"] = True
    subprocess.Popen(list(argv), stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, **kwargs)


def append_history(entry: dict, history_file: Path | None = None) -> None:
    path = history_file or paths.update_history_file()
    path.parent.mkdir(parents=True, exist_ok=True)
    history: list = []
    try:
        loaded = json.loads(path.read_text(encoding="utf-8"))
        if isinstance(loaded, list):
            history = loaded
    except (OSError, ValueError):
        pass
    history.append(entry)
    history = history[-HISTORY_LIMIT:]
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(history, indent=2), encoding="utf-8")
    os.replace(tmp, path)


# --------------------------------------------------------------------- core


def run_update(
    req: UpdateRequest,
    *,
    public_key_b64: str | None = None,
    run_installer: InstallerRunner = default_installer_runner,
    launch: Launcher = default_launcher,
    history_file: Path | None = None,
    pid_timeout: float = PID_WAIT_TIMEOUT,
) -> bool:
    """Perform the update. Returns True on success (False = rolled back/aborted)."""
    key = public_key_b64 if public_key_b64 is not None else get_update_public_key()
    started = datetime.now(timezone.utc)
    entry: dict = {
        "timestamp": started.isoformat(timespec="seconds"),
        "from_version": req.from_version or read_version_file(req.app_dir),
        "to_version": req.expected_version,
        "sha256": req.sha256.lower(),
        "result": "failed",
        "rolled_back": False,
        "error": None,
    }
    backup: Path | None = None
    installer_ran = False
    success = False
    try:
        log.info("Waiting for agent process %s to exit", req.pid)
        if not wait_for_pid(req.pid, pid_timeout):
            raise UpdateFailed("Agent did not exit in time; update aborted")

        try:
            verify_release(req.installer, req.sha256, req.signature, key)
        except UpdateVerificationError as exc:
            raise UpdateFailed(f"Verification failed: {exc}") from exc
        log.info("Installer verified")

        if not req.app_dir.is_dir():
            raise UpdateFailed("Application directory does not exist")
        backup = make_backup(req.app_dir)

        install_log = paths.app_data_dir() / "logs" / "installer.log"
        install_log.parent.mkdir(parents=True, exist_ok=True)
        argv = [str(req.installer), *INSTALLER_FLAGS, f"/DIR={req.app_dir}", f"/LOG={install_log}"]
        log.info("Running installer")
        installer_ran = True
        try:
            code = run_installer(argv)
        except (OSError, subprocess.SubprocessError) as exc:
            raise UpdateFailed(f"Installer could not run: {type(exc).__name__}: {exc}") from exc
        if code != 0:
            raise UpdateFailed(f"Installer exited with code {code}")

        exe = req.app_dir / req.agent_exe
        if not exe.is_file():
            raise UpdateFailed(f"{req.agent_exe} missing after install")
        installed = read_version_file(req.app_dir)
        if req.expected_version and installed != req.expected_version:
            raise UpdateFailed(f"Installed version is '{installed or 'unknown'}', expected {req.expected_version}")
        entry["result"] = "success"
        success = True
        log.info("Update to %s installed", installed or req.expected_version)
    except UpdateFailed as exc:
        entry["error"] = str(exc)
        log.error("Update failed: %s", exc)
        if installer_ran and backup is not None:
            try:
                restore_backup(backup, req.app_dir)
                entry["rolled_back"] = True
            except OSError as rexc:
                entry["error"] = f"{exc}; rollback failed: {rexc}"
                log.exception("Rollback failed")
    except Exception as exc:  # unexpected - still try to leave a working install
        entry["error"] = f"Unexpected error: {type(exc).__name__}: {exc}"
        log.exception("Unexpected updater failure")
        if installer_ran and backup is not None:
            try:
                restore_backup(backup, req.app_dir)
                entry["rolled_back"] = True
            except OSError:
                log.exception("Rollback failed")
    finally:
        entry["duration_seconds"] = round((datetime.now(timezone.utc) - started).total_seconds(), 1)
        try:
            append_history(entry, history_file)
        except OSError:
            log.exception("Could not write update history")
        try:
            req.installer.unlink(missing_ok=True)
        except OSError:
            pass

    if req.relaunch:
        exe = req.app_dir / req.agent_exe
        if exe.is_file():
            try:
                launch([str(exe), "--minimized"])
                log.info("Agent relaunched")
            except OSError:
                log.exception("Could not relaunch agent")
        else:
            log.error("Agent executable not found; cannot relaunch")
    return success


# ---------------------------------------------------------------------- cli


def parse_args(argv: Sequence[str] | None = None) -> UpdateRequest:
    p = argparse.ArgumentParser(prog="akdh_updater", description="AK DataHub Desktop Agent updater")
    p.add_argument("--installer", required=True, type=Path)
    p.add_argument("--sha256", required=True)
    p.add_argument("--signature", required=True)
    p.add_argument("--pid", required=True, type=int)
    p.add_argument("--app-dir", required=True, type=Path)
    p.add_argument("--expected-version", default="")
    p.add_argument("--from-version", default="")
    p.add_argument("--agent-exe", default=AGENT_EXE_NAME)
    p.add_argument("--no-relaunch", action="store_true")
    a = p.parse_args(argv)
    return UpdateRequest(
        installer=a.installer.resolve(),
        sha256=a.sha256,
        signature=a.signature,
        pid=a.pid,
        app_dir=a.app_dir.resolve(),
        expected_version=a.expected_version,
        from_version=a.from_version,
        agent_exe=a.agent_exe,
        relaunch=not a.no_relaunch,
    )


def setup_logging() -> None:
    log_dir = paths.app_data_dir() / "logs"
    log_dir.mkdir(parents=True, exist_ok=True)
    handler = RotatingFileHandler(log_dir / "updater.log", maxBytes=500_000, backupCount=3, encoding="utf-8")
    handler.setFormatter(logging.Formatter("%(asctime)s %(levelname)-7s %(message)s"))
    root = logging.getLogger()
    root.setLevel(logging.INFO)
    root.addHandler(handler)


def main(argv: Sequence[str] | None = None) -> int:
    # console-less build: streams are None; argparse must still be able to write
    if sys.stdout is None:
        sys.stdout = open(os.devnull, "w", encoding="utf-8")  # noqa: SIM115
    if sys.stderr is None:
        sys.stderr = open(os.devnull, "w", encoding="utf-8")  # noqa: SIM115
    setup_logging()
    req = parse_args(argv)
    return 0 if run_update(req) else 1


if __name__ == "__main__":
    sys.exit(main())
