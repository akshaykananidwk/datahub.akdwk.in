"""Command line interface.

    python -m akdh_vps run [--allow-root-for-tests]
    python -m akdh_vps pair --server URL --code XXXX-XXXX [--name NAME]
    python -m akdh_vps health [--json] [--no-browser]
    python -m akdh_vps status [--json]
    python -m akdh_vps unpair
"""

from __future__ import annotations

import argparse
import json
import logging
import os
import socket
import sys
import time
from typing import Any

from . import EXIT_REFUSED, __version__, telemetry
from .config import (
    CredentialStore,
    CredentialStoreError,
    get_paths,
    load_local_config,
    normalize_server_url,
    read_json,
    save_local_config,
)
from .logsetup import setup_logging

log = logging.getLogger("akdh_vps")


def _refuse_root(args: argparse.Namespace, what: str) -> bool:
    if os.geteuid() == 0 and not getattr(args, "allow_root_for_tests", False):
        print(
            f"akdh-vps: refusing to {what} as root. Run as the service user, e.g.\n"
            f"  sudo -u akdhvps /opt/akdh-vps/venv/bin/python -m akdh_vps {args.cmd} ...\n"
            "or use the /usr/local/bin/akdh-vps wrapper.",
            file=sys.stderr,
        )
        return True
    return False


# --------------------------------------------------------------------- run


def cmd_run(args: argparse.Namespace) -> int:
    if _refuse_root(args, "run the worker (Chrome must never run as root)"):
        return EXIT_REFUSED
    paths = get_paths()
    paths.ensure()
    local = load_local_config(paths)
    if args.headed:
        local.headless = False
    setup_logging(paths, local.log_level, to_stderr=not args.quiet)
    from .worker import Worker

    worker = Worker(paths, local, allow_root=args.allow_root_for_tests)

    import signal

    def _term(signum: int, _frame: Any) -> None:
        log.info("Signal %d received; stopping", signum)
        worker.request_exit(0)

    signal.signal(signal.SIGTERM, _term)
    signal.signal(signal.SIGINT, _term)
    return worker.run()


# -------------------------------------------------------------------- pair


def cmd_pair(args: argparse.Namespace) -> int:
    if _refuse_root(args, "pair (credentials must be owned by the service user)"):
        return EXIT_REFUSED
    from .api import ApiClient, ApiError, machine_fingerprint, normalize_pairing_code

    paths = get_paths()
    paths.ensure()
    setup_logging(paths, "INFO", to_stderr=False)
    try:
        server = normalize_server_url(args.server)
        code = normalize_pairing_code(args.code)
    except ValueError as exc:
        print(f"akdh-vps: {exc}", file=sys.stderr)
        return 2
    name = (args.name or socket.gethostname()).strip()[:100]
    store = CredentialStore(paths.credentials_file)
    if store.exists() and not args.force:
        print("akdh-vps: already paired (use --force to re-pair, or 'unpair' first)", file=sys.stderr)
        return 3
    client = ApiClient(server, store, max_retries=2)
    try:
        result = client.pair(code, name, socket.gethostname(), telemetry.os_name(), machine_fingerprint())
    except ApiError as exc:
        print(f"akdh-vps: pairing failed: {exc.code} {exc.message}".rstrip(), file=sys.stderr)
        return 4
    except CredentialStoreError as exc:
        print(f"akdh-vps: {exc}", file=sys.stderr)
        return 5
    local = load_local_config(paths)
    local.server_url = server
    local.device_name = name
    local.heartbeat_interval = result.heartbeat_interval
    try:
        save_local_config(local, paths)
    except OSError as exc:
        print(f"akdh-vps: paired, but could not write config.json ({exc.strerror})", file=sys.stderr)
    print(f"Paired as device {result.device_id} ({name}) with {server}")
    return 0


# ------------------------------------------------------------------ health


def run_health(no_browser: bool = False, allow_root: bool = False) -> dict[str, Any]:
    paths = get_paths()
    local = load_local_config(paths)
    store = CredentialStore(paths.credentials_file)
    creds = store.load()
    checks: dict[str, Any] = {}
    chrome = telemetry.find_chrome()
    checks["chrome"] = {"ok": chrome is not None, "path": chrome, "version": telemetry.chrome_version(chrome)}
    checks["python"] = {"ok": sys.version_info >= (3, 12), "version": telemetry.python_version(), "executable": sys.executable}
    pw = telemetry.playwright_version()
    checks["playwright"] = {"ok": pw is not None, "version": pw}
    if pw is not None:
        drv = telemetry.playwright_driver_check()
        checks["playwright"].update(drv)
        if not drv.get("driver_ok", True):
            checks["playwright"]["ok"] = False
    checks["credentials"] = {"ok": creds is not None, "device_id": creds.device_id if creds else None}
    if creds is not None:
        try:
            mode = paths.credentials_file.stat().st_mode & 0o777
            checks["credentials"]["mode"] = oct(mode)
            if mode & 0o077:
                checks["credentials"]["ok"] = False
                checks["credentials"]["error"] = "credentials.json must be mode 600"
        except OSError:
            pass
    server = local.server_url or (creds.server_url if creds else "")
    if server:
        net = telemetry.InternetChecker(server).check(force=True)
        checks["server"] = {"ok": net["server_ok"], "url": server, "dns_google": net["dns_ok"]}
    else:
        checks["server"] = {"ok": False, "error": "server_url not configured"}
    if no_browser:
        checks["browser_launch"] = {"ok": None, "skipped": True}
    elif os.geteuid() == 0 and not allow_root:
        checks["browser_launch"] = {"ok": False, "error": "run as akdhvps (Chrome never runs as root)"}
    else:
        from .browser import BrowserManager, BrowserSettings

        bm = BrowserManager(
            lambda: BrowserSettings(
                headless=True,
                channel=local.browser_channel,
                sandbox=local.chrome_sandbox,
                allow_root=allow_root,
            )
        )
        try:
            res = bm.health_check(timeout=120)
        finally:
            bm.shutdown()
        checks["browser_launch"] = res
    status = read_json(paths.status_file)
    if isinstance(status, dict):
        age = time.time() - float(status.get("updated_at") or 0)
        checks["worker"] = {"ok": True, "status": status.get("worker_status"), "updated_seconds_ago": int(age)}
    if checks["playwright"].get("ok") is False and checks.get("browser_launch", {}).get("ok") is False:
        # the browser cannot launch because the driver cannot: report the real cause
        checks["browser_launch"]["error"] = "Playwright driver cannot start: " + str(checks["playwright"].get("driver_error"))
    required = ("chrome", "python", "playwright", "browser_launch")
    ok = all(checks[k].get("ok") is not False for k in required)
    return {
        "ok": ok,
        "paired": creds is not None,
        "server_reachable": checks["server"].get("ok"),
        "version": __version__,
        "checks": checks,
    }


def cmd_health(args: argparse.Namespace) -> int:
    logging.basicConfig(level=logging.WARNING)
    report = run_health(no_browser=args.no_browser, allow_root=args.allow_root_for_tests)
    if args.json:
        print(json.dumps(report, indent=2))
    else:
        for name, c in report["checks"].items():
            mark = "OK  " if c.get("ok") else ("SKIP" if c.get("ok") is None else "FAIL")
            detail = {k: v for k, v in c.items() if k != "ok"}
            print(f"[{mark}] {name}: {json.dumps(detail)}")
        print("overall:", "OK" if report["ok"] else "FAIL")
    if not report["ok"]:
        return 1
    if args.require_paired and not (report["paired"] and report["server_reachable"]):
        return 1
    return 0


# ------------------------------------------------------------------ status


def cmd_status(args: argparse.Namespace) -> int:
    paths = get_paths()
    local = load_local_config(paths)
    creds = CredentialStore(paths.credentials_file).load()
    status = read_json(paths.status_file) or {}
    job = read_json(paths.current_job_file)
    server_cfg = read_json(paths.server_config_file) or {}
    out = {
        "version": __version__,
        "paired": creds is not None,
        "device_id": creds.device_id if creds else None,
        "server_url": local.server_url or (creds.server_url if creds else None),
        "headless": local.headless,
        "worker": status,
        "persisted_job": (job or {}).get("job", {}).get("id") if isinstance(job, dict) else None,
        "allowed_domains": server_cfg.get("allowed_domains"),
        "update_browser_requested": paths.update_browser_flag.exists(),
    }
    if args.json:
        print(json.dumps(out, indent=2))
    else:
        for k, v in out.items():
            print(f"{k}: {json.dumps(v) if isinstance(v, (dict, list)) else v}")
    return 0


# ------------------------------------------------------------------ unpair


def cmd_unpair(args: argparse.Namespace) -> int:
    paths = get_paths()
    store = CredentialStore(paths.credentials_file)
    if not store.exists():
        print("Not paired.")
        return 0
    try:
        store.wipe()
    except CredentialStoreError as exc:
        print(f"akdh-vps: {exc}", file=sys.stderr)
        return 1
    print("Credentials wiped. Revoke the device on the website as well.")
    return 0


# -------------------------------------------------------------------- main


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(prog="akdh-vps", description="AK DataHub VPS Browser Worker")
    p.add_argument("--version", action="version", version=__version__)
    sub = p.add_subparsers(dest="cmd", required=True)

    r = sub.add_parser("run", help="run the worker (heartbeat + job loop)")
    r.add_argument("--allow-root-for-tests", action="store_true", help=argparse.SUPPRESS)
    r.add_argument("--headed", action="store_true", help="force headed mode (needs a display / Xvfb)")
    r.add_argument("--quiet", action="store_true", help="log to file only")
    r.set_defaults(func=cmd_run)

    pa = sub.add_parser("pair", help="pair with the website using a one-time code")
    pa.add_argument("--server", required=True, help="website base URL, e.g. https://datahub.akdwk.in")
    pa.add_argument("--code", required=True, help="pairing code XXXX-XXXX")
    pa.add_argument("--name", default="", help="device name (default: hostname)")
    pa.add_argument("--force", action="store_true", help="replace existing credentials")
    pa.add_argument("--allow-root-for-tests", action="store_true", help=argparse.SUPPRESS)
    pa.set_defaults(func=cmd_pair)

    h = sub.add_parser("health", help="local health check")
    h.add_argument("--json", action="store_true")
    h.add_argument("--no-browser", action="store_true", help="skip the Chrome launch test")
    h.add_argument("--require-paired", action="store_true", help="fail when not paired or server unreachable")
    h.add_argument("--allow-root-for-tests", action="store_true", help=argparse.SUPPRESS)
    h.set_defaults(func=cmd_health)

    s = sub.add_parser("status", help="show pairing and worker status")
    s.add_argument("--json", action="store_true")
    s.set_defaults(func=cmd_status)

    u = sub.add_parser("unpair", help="wipe local credentials")
    u.set_defaults(func=cmd_unpair)
    return p


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    return int(args.func(args))


if __name__ == "__main__":
    sys.exit(main())
