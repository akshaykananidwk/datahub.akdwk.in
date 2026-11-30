"""Agent orchestrator shared by the GUI and ``--headless`` mode.

Owns the configuration, credential store, API client, worker, heartbeat and
updater, and translates server commands into actions.
"""

from __future__ import annotations

import logging
import threading
from collections.abc import Callable
from typing import Any

from . import startup, sysinfo
from .api_client import ApiClient, AuthError, DeviceRevokedError, PairResult
from .config import AgentConfig, ConfigStore, normalize_server_url
from .credentials import CredentialStore
from .heartbeat import CommandResult, Heartbeat
from .status import AgentStatus, ConnectionState, WorkerState
from .updater_client import UpdateInfo, UpdaterClient
from .version import __version__
from .worker import Worker

log = logging.getLogger(__name__)

ClientFactory = Callable[[str, CredentialStore, threading.Event, Callable[[AuthError], None]], ApiClient]


class AgentRuntime:
    def __init__(
        self,
        config_store: ConfigStore | None = None,
        credential_store: CredentialStore | None = None,
        *,
        status: AgentStatus | None = None,
        client_factory: ClientFactory | None = None,
        updater_factory: Callable[[ApiClient], UpdaterClient] | None = None,
        worker_options: dict[str, Any] | None = None,
        heartbeat_options: dict[str, Any] | None = None,
        manage_startup: bool = True,
    ) -> None:
        self.config_store = config_store or ConfigStore()
        self.config: AgentConfig = self.config_store.load()
        self.credentials = credential_store or CredentialStore()
        self.status = status or AgentStatus()
        self._client_factory = client_factory or self._default_client
        self._updater_factory = updater_factory or (lambda client: UpdaterClient(client))
        self._worker_options = worker_options or {}
        self._heartbeat_options = heartbeat_options or {}
        self._manage_startup = manage_startup

        self._lock = threading.RLock()
        self._stop_event = threading.Event()
        self.client: ApiClient | None = None
        self.worker: Worker | None = None
        self.heartbeat: Heartbeat | None = None
        self.exit_requested = threading.Event()
        self.on_exit_request: Callable[[], None] | None = None
        self._updating = threading.Lock()
        self._store_error_logged = False

        self.status.update(device_name=self.config.device_name, worker=WorkerState.STOPPED)
        self._refresh_pairing_status()

    # ------------------------------------------------------------ factories

    @staticmethod
    def _default_client(
        server_url: str, store: CredentialStore, stop: threading.Event, on_auth_lost: Callable[[AuthError], None]
    ) -> ApiClient:
        return ApiClient(server_url, store, stop_event=stop, on_auth_lost=on_auth_lost)

    def _new_client(self) -> ApiClient:
        self._stop_event = threading.Event()
        return self._client_factory(self.config.server_url, self.credentials, self._stop_event, self._on_auth_lost)

    # ---------------------------------------------------------------- state

    @property
    def is_paired(self) -> bool:
        try:
            return self.credentials.is_paired()
        except Exception as exc:
            if not self._store_error_logged:  # the UI polls this every second
                self._store_error_logged = True
                log.error("Credential store unavailable: %s", exc)
            return False

    @property
    def is_running(self) -> bool:
        return bool(self.heartbeat and self.heartbeat.is_running)

    def _refresh_pairing_status(self) -> None:
        creds = None
        try:
            creds = self.credentials.load()
        except Exception as exc:
            self.status.add_error(f"Credential store unavailable: {exc}")
        if creds is None:
            self.status.update(connection=ConnectionState.NOT_PAIRED, device_id="")
        else:
            self.status.update(device_id=creds.device_id)
            if not self.is_running:
                self.status.update(connection=ConnectionState.STOPPED)

    # ------------------------------------------------------------ lifecycle

    def start(self) -> bool:
        """Start heartbeat + worker if paired. Returns False when not paired."""
        with self._lock:
            if not self.is_paired:
                self._refresh_pairing_status()
                return False
            if self.is_running:
                return True
            self.client = self._new_client()
            self.worker = Worker(self.client, self.status, on_auth_lost=self._on_auth_lost, **self._worker_options)
            self.heartbeat = Heartbeat(
                self.client,
                self.status,
                interval=self.config.heartbeat_interval,
                worker_info=self._worker_info,
                command_handler=self.handle_command,
                on_auth_lost=self._on_auth_lost,
                on_interval_change=self._on_interval_change,
                **self._heartbeat_options,
            )
            creds = self.credentials.load()
            self.status.update(connection=ConnectionState.CONNECTING, device_id=creds.device_id if creds else "")
            self.heartbeat.start()
            self.worker.start()
            log.info("Agent %s started", __version__)
            return True

    def stop(self, timeout: float = 10.0) -> None:
        with self._lock:
            self._stop_event.set()
            worker, heartbeat = self.worker, self.heartbeat
        if worker:
            worker.stop(timeout)
        if heartbeat:
            heartbeat.stop(timeout)
        with self._lock:
            if self.status.snapshot().connection not in (ConnectionState.REPAIR_REQUIRED, ConnectionState.NOT_PAIRED):
                self.status.update(connection=ConnectionState.STOPPED)
            self.status.update(worker=WorkerState.STOPPED)
            self.status.clear_job()
        log.info("Agent stopped")

    def _worker_info(self) -> tuple[str, Any]:
        worker = self.worker
        if worker is None:
            return WorkerState.STOPPED, None
        snap = self.status.snapshot()
        return snap.worker, worker.current_job_id

    def _on_interval_change(self, seconds: int) -> None:
        self.config.heartbeat_interval = seconds
        self._save_config()

    def _on_auth_lost(self, err: AuthError) -> None:
        log.error("Authentication lost: %s", err.code)
        msg = "Device was revoked on the server. Re-pair required." if isinstance(err, DeviceRevokedError) else (
            "Authentication failed. Re-pair required."
        )
        self.status.add_error(msg)
        self.status.update(connection=ConnectionState.REPAIR_REQUIRED, device_id="")
        # stop the threads asynchronously - we may be running inside one of them
        threading.Thread(target=self.stop, name="akdh-auth-stop", daemon=True).start()

    # -------------------------------------------------------------- pairing

    def pair(self, pairing_code: str, server_url: str | None = None, device_name: str | None = None) -> PairResult:
        with self._lock:
            if server_url:
                self.config.server_url = normalize_server_url(server_url)
            if device_name and device_name.strip():
                self.config.device_name = device_name.strip()[:100]
            self.stop()
            client = self._new_client()
            result = client.pair(
                pairing_code,
                self.config.device_name,
                sysinfo.hostname(),
                sysinfo.os_description(),
                sysinfo.machine_fingerprint(),
            )
            self.config.heartbeat_interval = result.heartbeat_interval
            self._save_config()
            self.status.clear_errors()
            self.status.update(device_name=self.config.device_name, device_id=result.device_id)
        self.start()
        return result

    def unpair(self) -> None:
        """Disconnect locally: stop everything and wipe stored credentials."""
        self.stop()
        with self._lock:
            self.credentials.wipe()
            self.status.update(connection=ConnectionState.NOT_PAIRED, device_id="")
        log.info("Device unpaired locally")

    # --------------------------------------------------------------- worker

    def pause_worker(self) -> None:
        if self.worker:
            self.worker.pause()
            self.status.update(worker=WorkerState.PAUSED)
        if self.heartbeat:
            self.heartbeat.poke()

    def resume_worker(self) -> None:
        if self.worker:
            self.worker.resume()
        if self.heartbeat:
            self.heartbeat.poke()

    def restart_worker(self) -> None:
        if self.worker:
            self.worker.restart()

    @property
    def worker_paused(self) -> bool:
        return bool(self.worker and self.worker.paused)

    # -------------------------------------------------------------- updates

    def _updater(self) -> UpdaterClient:
        client = self.client or self._new_client()
        return self._updater_factory(client)

    def check_for_update(self) -> UpdateInfo | None:
        info = self._updater().check()
        self.status.update(update_message=f"Update {info.version} available" if info else "Agent is up to date")
        return info

    def apply_update(self, info: UpdateInfo, progress: Callable[[int, int | None], None] | None = None) -> None:
        """Download+verify, stop the worker, launch the updater, request exit."""
        if not self._updating.acquire(blocking=False):
            raise RuntimeError("An update is already in progress")
        try:
            self.status.update(update_message=f"Downloading update {info.version}...")
            updater = self._updater()
            installer = updater.download_and_verify(info, progress)
            self.status.update(update_message=f"Installing update {info.version}...")
            self.stop()
            updater.launch(installer, info)
        except Exception as exc:
            self.status.update(update_message="")
            self.status.add_error(f"Update failed: {exc}")
            self._updating.release()
            if not self.is_running and self.is_paired:
                self.start()
            raise
        self.request_exit()

    def request_exit(self) -> None:
        self.exit_requested.set()
        if self.on_exit_request:
            self.on_exit_request()

    # ------------------------------------------------------------- commands

    def handle_command(self, cmd_type: str, payload: dict[str, Any]) -> CommandResult:
        if cmd_type == "pause_worker":
            self.pause_worker()
            return CommandResult("done", "Worker paused")
        if cmd_type == "resume_worker":
            self.resume_worker()
            return CommandResult("done", "Worker resumed")
        if cmd_type == "restart_worker":
            self.restart_worker()
            return CommandResult("done", "Worker restarted")
        if cmd_type == "disconnect":
            return CommandResult("done", "Disconnecting", after_ack=self._disconnect_after_ack)
        if cmd_type == "check_update":
            info = self.check_for_update()
            if info is None:
                return CommandResult("done", f"Up to date ({__version__})")
            if not self._updater().public_key_b64:
                return CommandResult("failed", f"Update {info.version} available but this build has no update signing key")

            def install() -> None:
                threading.Thread(target=self._apply_quietly, args=(info,), name="akdh-update", daemon=True).start()

            return CommandResult("done", f"Installing update {info.version}", after_ack=install)
        return CommandResult("failed", f"Unsupported command '{cmd_type}'")

    def _apply_quietly(self, info: UpdateInfo) -> None:
        try:
            self.apply_update(info)
        except Exception:
            log.exception("Remote-triggered update failed")

    def _disconnect_after_ack(self) -> None:
        def run() -> None:
            self.unpair()
            self.status.add_error("Disconnected by the server administrator. Re-pair to continue.")

        threading.Thread(target=run, name="akdh-disconnect", daemon=True).start()

    # ------------------------------------------------------------- settings

    def _save_config(self) -> None:
        try:
            self.config_store.save(self.config)
        except OSError as exc:
            log.error("Could not save settings: %s", exc)

    def apply_settings(
        self,
        *,
        server_url: str | None = None,
        run_at_startup: bool | None = None,
        start_minimized: bool | None = None,
        minimize_to_tray: bool | None = None,
        device_name: str | None = None,
    ) -> None:
        with self._lock:
            if server_url is not None:
                normalized = normalize_server_url(server_url)
                if normalized != normalize_server_url(self.config.server_url) and self.is_paired:
                    raise ValueError("Unpair the device before changing the server URL")
                self.config.server_url = normalized
            if device_name is not None and device_name.strip():
                self.config.device_name = device_name.strip()[:100]
                self.status.update(device_name=self.config.device_name)
            if start_minimized is not None:
                self.config.start_minimized = start_minimized
            if minimize_to_tray is not None:
                self.config.minimize_to_tray = minimize_to_tray
            if run_at_startup is not None:
                self.config.run_at_startup = run_at_startup
                if self._manage_startup:
                    startup.set_enabled(run_at_startup)
            self._save_config()

    def sync_startup_setting(self) -> None:
        """Reflect the real registry state (the installer may have set it)."""
        if self._manage_startup and startup.is_supported():
            actual = startup.is_enabled()
            if actual != self.config.run_at_startup:
                self.config.run_at_startup = actual
                self._save_config()


__all__ = ["AgentRuntime"]
