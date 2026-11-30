#!/usr/bin/env bash
# Health check for the AK DataHub VPS worker. Exit 0 = healthy, non-zero = failure.
#
#   health-check.sh [--json] [--allow-unpaired] [--no-browser]
#
# Checks: Google Chrome present + version, Python venv, Playwright, a real
# headless Chrome launch as akdhvps with a screenshot of about:blank,
# server reachable, credentials present (mode 600), service status.
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SCRIPT_DIR/common.sh"

JSON=0; ALLOW_UNPAIRED=0; NO_BROWSER=0
while [ $# -gt 0 ]; do
  case "$1" in
    --json) JSON=1 ;;
    --allow-unpaired) ALLOW_UNPAIRED=1 ;;
    --no-browser) NO_BROWSER=1 ;;
    -h|--help) sed -n '2,8p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) die "unknown option: $1" ;;
  esac
  shift
done

if [ ! -x "$AKDH_PY" ]; then
  if [ "$JSON" -eq 1 ]; then echo '{"ok": false, "error": "python venv missing"}'; else echo "FAIL: python venv missing at $AKDH_VENV"; fi
  exit 2
fi

PY_ARGS=(health --json)
[ "$NO_BROWSER" -eq 1 ] && PY_ARGS+=(--no-browser)
if [ "$(id -u)" -eq 0 ]; then
  id "$AKDH_USER" >/dev/null 2>&1 || { echo "FAIL: user $AKDH_USER missing"; exit 2; }
  REPORT="$(as_worker "$AKDH_PY" -m akdh_vps "${PY_ARGS[@]}" 2>/dev/null)"
else
  REPORT="$(PLAYWRIGHT_BROWSERS_PATH="$AKDH_BROWSERS" "$AKDH_PY" -m akdh_vps "${PY_ARGS[@]}" 2>/dev/null)"
fi
[ -n "$REPORT" ] || REPORT='{"ok": false, "checks": {}, "error": "health command produced no output"}'

SERVICE_STATE="$(worker_ctl status 2>/dev/null | head -n1)"
[ -n "$SERVICE_STATE" ] || SERVICE_STATE="unknown"
INIT="$(init_system)"

REPORT="$REPORT" SERVICE_STATE="$SERVICE_STATE" INIT="$INIT" JSON="$JSON" ALLOW_UNPAIRED="$ALLOW_UNPAIRED" \
"$AKDH_PY" - <<'PY'
import json, os, sys
r = json.loads(os.environ["REPORT"])
checks = r.setdefault("checks", {})
state = os.environ["SERVICE_STATE"]
running = state.upper() in ("RUNNING", "ACTIVE")
checks["service"] = {"ok": running, "init": os.environ["INIT"], "state": state}
allow_unpaired = os.environ["ALLOW_UNPAIRED"] == "1"
if allow_unpaired:
    for k in ("credentials", "server"):
        c = checks.get(k)
        if c is not None and not c.get("ok"):
            c["ok"] = None
            c["note"] = "not paired yet (allowed)"
hard = ["chrome", "python", "playwright", "browser_launch", "service", "credentials", "server"]
ok = all(checks.get(k, {}).get("ok") is not False for k in hard)
r["ok"] = ok
if os.environ["JSON"] == "1":
    print(json.dumps(r, indent=2))
else:
    for name in hard + [k for k in checks if k not in hard]:
        c = checks.get(name)
        if c is None:
            continue
        mark = "OK  " if c.get("ok") else ("WARN" if c.get("ok") is None else "FAIL")
        detail = ", ".join(f"{k}={v}" for k, v in c.items() if k != "ok" and v is not None)
        print(f"  [{mark}] {name:15s} {detail}")
    print("  health:", "OK" if ok else "FAILED")
sys.exit(0 if ok else 1)
PY
