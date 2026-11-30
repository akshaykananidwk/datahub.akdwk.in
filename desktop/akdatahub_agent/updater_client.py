"""Agent-side update flow.

1. ``GET /agent/updates/latest?current=<version>`` (signed).
2. Download the installer into a fresh temp directory.
3. Verify SHA-256 and the Ed25519 signature (embedded public key).
4. Copy the separate updater executable into that temp directory and launch
   it detached, then the caller exits the agent. The updater waits for our
   PID to exit before running the installer, so a running exe is never
   replaced.
"""

from __future__ import annotations

import logging
import os
import re
import shutil
import subprocess
import sys
import tempfile
from collections.abc import Callable, Sequence
from dataclasses import dataclass
from pathlib import Path
from urllib.parse import urlsplit

from . import paths
from .api_client import ApiClient, ApiError
from .update_keys import get_update_public_key
from .update_verify import UpdateVerificationError, verify_release
from .version import __version__

log = logging.getLogger(__name__)

UPDATER_EXE_NAME = "akdh_updater.exe"
AGENT_EXE_NAME = "AKDataHubAgent.exe"
_SAFE_NAME = re.compile(r"[^A-Za-z0-9._-]+")


class UpdateError(Exception):
    pass


@dataclass(frozen=True)
class UpdateInfo:
    version: str
    download_url: str
    sha256: str
    signature: str
    notes: str = ""


def parse_version(text: str) -> tuple[int, ...]:
    nums: list[int] = []
    for part in re.split(r"[.\-+]", (text or "").strip().lstrip("vV")):
        if part.isdigit():
            nums.append(int(part))
        else:
            match = re.match(r"\d+", part)
            nums.append(int(match.group()) if match else 0)
            break
    while len(nums) < 3:
        nums.append(0)
    return tuple(nums)


def is_newer(candidate: str, current: str) -> bool:
    return parse_version(candidate) > parse_version(current)


Launcher = Callable[[Sequence[str]], None]


def _default_launcher(argv: Sequence[str]) -> None:
    kwargs: dict = {"close_fds": True}
    if sys.platform == "win32":
        flags = 0x00000008 | 0x00000200 | 0x08000000  # DETACHED_PROCESS | NEW_PROCESS_GROUP | NO_WINDOW
        kwargs["creationflags"] = flags
    else:
        kwargs["start_new_session"] = True
    subprocess.Popen(list(argv), stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, **kwargs)


class UpdaterClient:
    def __init__(
        self,
        client: ApiClient,
        *,
        public_key_b64: str | None = None,
        current_version: str = __version__,
        launcher: Launcher | None = None,
        app_dir: Path | None = None,
        updater_path: Path | None = None,
        temp_root: Path | None = None,
    ) -> None:
        self.client = client
        self.public_key_b64 = public_key_b64 if public_key_b64 is not None else get_update_public_key()
        self.current_version = current_version
        self.launcher = launcher or _default_launcher
        self.app_dir = app_dir or paths.install_dir()
        self.updater_path = updater_path
        self.temp_root = temp_root

    # --------------------------------------------------------------- check

    def check(self) -> UpdateInfo | None:
        data = self.client.latest_update(self.current_version)
        if not data.get("available"):
            return None
        try:
            info = UpdateInfo(
                version=str(data["version"]),
                download_url=str(data["download_url"]),
                sha256=str(data["sha256"]).strip().lower(),
                signature=str(data["signature"]).strip(),
                notes=str(data.get("notes") or "")[:2000],
            )
        except KeyError as exc:
            raise UpdateError(f"Update metadata missing '{exc.args[0]}'") from exc
        if not is_newer(info.version, self.current_version):
            log.info("Server offered %s which is not newer than %s; ignoring", info.version, self.current_version)
            return None
        return info

    # ------------------------------------------------------- download/verify

    def download_and_verify(self, info: UpdateInfo, progress: Callable[[int, int | None], None] | None = None) -> Path:
        if not self.public_key_b64:
            raise UpdateError("This build has no update signing key; updates are disabled")
        workdir = Path(tempfile.mkdtemp(prefix="akdh-update-", dir=str(self.temp_root) if self.temp_root else None))
        name = Path(urlsplit(info.download_url).path).name or f"AKDataHubAgentSetup-{info.version}.exe"
        name = _SAFE_NAME.sub("_", name)[:120] or "AKDataHubAgentSetup.exe"
        dest = workdir / name
        try:
            self.client.download(info.download_url, dest, progress=progress)
            verify_release(dest, info.sha256, info.signature, self.public_key_b64)
        except (UpdateVerificationError, ApiError) as exc:
            shutil.rmtree(workdir, ignore_errors=True)
            raise UpdateError(str(exc)) from exc
        except BaseException:
            shutil.rmtree(workdir, ignore_errors=True)
            raise
        log.info("Update %s downloaded and verified", info.version)
        return dest

    # --------------------------------------------------------------- launch

    def updater_command(self, installer: Path, info: UpdateInfo) -> list[str]:
        """Build the argv for the updater, staging a copy of its exe next to
        the installer so the installer can overwrite the installed one."""
        workdir = installer.parent
        common = [
            "--installer", str(installer),
            "--sha256", info.sha256,
            "--signature", info.signature,
            "--pid", str(os.getpid()),
            "--app-dir", str(self.app_dir),
            "--expected-version", info.version,
            "--from-version", self.current_version,
        ]
        if self.updater_path is not None:
            source = self.updater_path
        elif getattr(sys, "frozen", False):
            source = self.app_dir / UPDATER_EXE_NAME
        else:
            script = paths.install_dir() / "updater" / "akdh_updater.py"
            return [sys.executable, str(script), *common]
        if not source.exists():
            raise UpdateError(f"Updater program not found: {source.name}")
        if source.suffix.lower() == ".py":
            return [sys.executable, str(source), *common]
        staged = workdir / source.name
        shutil.copy2(source, staged)
        return [str(staged), *common]

    def launch(self, installer: Path, info: UpdateInfo) -> None:
        argv = self.updater_command(installer, info)
        log.info("Launching updater for version %s", info.version)
        self.launcher(argv)

    def apply(self, info: UpdateInfo, progress: Callable[[int, int | None], None] | None = None) -> None:
        """Download, verify and hand over to the updater. Caller must exit."""
        installer = self.download_and_verify(info, progress)
        self.launch(installer, info)
