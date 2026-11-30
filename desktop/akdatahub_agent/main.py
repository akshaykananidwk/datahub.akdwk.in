"""Command line entry point.

    AKDataHubAgent.exe                         GUI (default)
    AKDataHubAgent.exe --minimized             GUI, start in the tray
    AKDataHubAgent.exe --headless              heartbeat + worker, no GUI
    AKDataHubAgent.exe --pair CODE --server URL --name NAME [--headless]
    AKDataHubAgent.exe --wipe-credentials      delete stored credentials (used by the uninstaller)
"""

from __future__ import annotations

import argparse
import logging
import os
import signal
import sys
import threading

from .version import APP_NAME, __version__

log = logging.getLogger("akdatahub_agent")


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(prog="AKDataHubAgent", description=APP_NAME)
    p.add_argument("--headless", action="store_true", help="run heartbeat and worker without a GUI")
    p.add_argument("--minimized", action="store_true", help="start minimized to the system tray")
    p.add_argument("--pair", metavar="CODE", help="pair this device with a pairing code (XXXX-XXXX)")
    p.add_argument("--server", metavar="URL", help="server URL, e.g. https://datahub.akdwk.in")
    p.add_argument("--name", metavar="NAME", help="device name to register")
    p.add_argument("--wipe-credentials", action="store_true", help="delete stored credentials and exit")
    p.add_argument("--log-level", default="INFO", choices=["DEBUG", "INFO", "WARNING", "ERROR"])
    p.add_argument("--version", action="version", version=f"{APP_NAME} {__version__}")
    return p


def _console_print(message: str) -> None:
    if sys.stdout is not None:
        print(message, flush=True)


def run_headless(runtime) -> int:  # type: ignore[no-untyped-def]
    from .status import ConnectionState

    stop = threading.Event()

    def handle_signal(signum: int, _frame: object) -> None:
        log.info("Signal %s received; shutting down", signum)
        stop.set()

    for sig in (signal.SIGINT, signal.SIGTERM, getattr(signal, "SIGBREAK", None)):
        if sig is not None:
            try:
                signal.signal(sig, handle_signal)
            except (ValueError, OSError):
                pass
    runtime.on_exit_request = stop.set
    if not runtime.start():
        _console_print("Device is not paired. Run with --pair CODE --server URL --name NAME first.")
        return 2
    _console_print(f"{APP_NAME} {__version__} running headless. Press Ctrl+C to stop.")
    try:
        while not stop.wait(1.0):
            if runtime.status.snapshot().connection == ConnectionState.REPAIR_REQUIRED and not runtime.is_running:
                _console_print("Device credentials are no longer valid. Re-pair required.")
                return 3
    finally:
        runtime.stop()
    return 0


def _ensure_std_streams(want_console: bool) -> None:
    """Windowed (console-less) builds start with sys.stdout/stderr = None.
    For CLI use attach to the parent console if there is one, otherwise
    point the streams at os.devnull so argparse/print never crash."""
    if sys.platform == "win32" and want_console and (sys.stdout is None or sys.stderr is None):
        try:
            import ctypes

            if ctypes.windll.kernel32.AttachConsole(-1):  # ATTACH_PARENT_PROCESS
                sys.stdout = open("CONOUT$", "w", encoding="utf-8", errors="replace")  # noqa: SIM115
                sys.stderr = sys.stdout
        except (OSError, AttributeError):
            pass
    if sys.stdout is None:
        sys.stdout = open(os.devnull, "w", encoding="utf-8")  # noqa: SIM115
    if sys.stderr is None:
        sys.stderr = open(os.devnull, "w", encoding="utf-8")  # noqa: SIM115


def main(argv: list[str] | None = None) -> int:
    raw = list(sys.argv[1:] if argv is None else argv)
    cli_flags = {"--headless", "--pair", "--wipe-credentials", "--version", "--help", "-h"}
    _ensure_std_streams(any(a.split("=")[0] in cli_flags for a in raw))
    args = build_parser().parse_args(raw)

    from .logging_setup import setup_logging

    setup_logging(args.log_level, console=args.headless or bool(args.pair))
    log.info("%s %s starting", APP_NAME, __version__)

    from .credentials import CredentialStore, CredentialStoreError

    if args.wipe_credentials:
        try:
            CredentialStore().wipe()
        except CredentialStoreError as exc:
            _console_print(f"Could not wipe credentials: {exc}")
            return 1
        _console_print("Stored credentials deleted.")
        return 0

    from .single_instance import AlreadyRunningError, SingleInstance

    instance = SingleInstance()
    try:
        instance.acquire()
    except AlreadyRunningError as exc:
        _console_print(str(exc))
        if not args.headless and not args.pair:
            _show_already_running()
        return 4

    try:
        from .runtime import AgentRuntime

        runtime = AgentRuntime()

        if args.pair:
            from .api_client import ApiError

            try:
                result = runtime.pair(args.pair, args.server, args.name)
            except (ApiError, ValueError, CredentialStoreError) as exc:
                _console_print(f"Pairing failed: {exc}")
                runtime.stop()
                return 1
            _console_print(f"Paired as '{runtime.config.device_name}' (device {result.device_id}).")
            if not args.headless:
                runtime.stop()
                return 0
            return run_headless(runtime)

        if args.headless:
            return run_headless(runtime)

        from .ui.app import run_gui

        return run_gui(runtime, start_minimized=args.minimized)
    finally:
        instance.release()


def _show_already_running() -> None:
    try:
        from PySide6.QtWidgets import QApplication, QMessageBox

        app = QApplication.instance() or QApplication(sys.argv)
        QMessageBox.information(None, APP_NAME, f"{APP_NAME} is already running.\nLook for its icon in the system tray.")
        del app
    except Exception:
        pass


if __name__ == "__main__":
    sys.exit(main())
