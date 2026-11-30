# shellcheck shell=bash
# shellcheck disable=SC2034  # constants are used by the scripts that source this file
# Shared constants and helpers for the AK DataHub VPS scripts. Sourced, not executed.

AKDH_USER="akdhvps"
AKDH_APP_DIR="/opt/akdh-vps"
AKDH_VENV="${AKDH_APP_DIR}/venv"
AKDH_PY="${AKDH_VENV}/bin/python"
AKDH_BROWSERS="${AKDH_APP_DIR}/browsers"
AKDH_ETC="/etc/akdh-vps"
AKDH_STATE="/var/lib/akdh-vps"
AKDH_LOG="/var/log/akdh-vps"
AKDH_FLAG="${AKDH_STATE}/update-browser.request"
AKDH_WFLAG="${AKDH_STATE}/update-worker.request"
AKDH_WRESULT="${AKDH_STATE}/update-worker.result"
# root-owned (the service user owns AKDH_ETC/STATE/LOG and could replace files there)
AKDH_PUBKEY="${AKDH_APP_DIR}/release_public_key"
AKDH_SYSLOG="/var/log/akdh-vps-system"
AKDH_SERVICE="akdh-vps-worker"
AKDH_SUPERVISOR_CONF="/etc/supervisor/conf.d/akdh-vps.conf"
AKDH_CRON="/etc/cron.d/akdh-vps-browser-update"
CHROME_KEYRING="/etc/apt/keyrings/google-chrome.gpg"
CHROME_LIST="/etc/apt/sources.list.d/google-chrome.list"
CHROME_KEY_URL="https://dl.google.com/linux/linux_signing_key.pub"
CHROME_REPO_LINE="deb [arch=amd64 signed-by=${CHROME_KEYRING}] https://dl.google.com/linux/chrome/deb/ stable main"

if [ -t 1 ]; then
  C_OK=$'\e[32m'; C_WARN=$'\e[33m'; C_ERR=$'\e[31m'; C_DIM=$'\e[2m'; C_END=$'\e[0m'
else
  C_OK=""; C_WARN=""; C_ERR=""; C_DIM=""; C_END=""
fi

info() { printf '%s==>%s %s\n' "$C_OK" "$C_END" "$*"; }
warn() { printf '%sWARN:%s %s\n' "$C_WARN" "$C_END" "$*" >&2; }
die()  { printf '%sERROR:%s %s\n' "$C_ERR" "$C_END" "$*" >&2; exit 1; }

require_root() {
  [ "$(id -u)" -eq 0 ] || die "This script must be run as root (sudo bash $0 ...)"
}

# "systemd" when systemd is PID 1, otherwise "supervisor" (containers).
init_system() {
  if [ "$(ps -p 1 -o comm= 2>/dev/null | tr -d ' ')" = "systemd" ] && [ -d /run/systemd/system ]; then
    echo systemd
  else
    echo supervisor
  fi
}

# Run a command as the service user with the worker's environment.
as_worker() {
  runuser -u "$AKDH_USER" -- env -i \
    HOME="$AKDH_STATE" \
    PATH="/usr/local/bin:/usr/bin:/bin" \
    LANG="C.UTF-8" \
    PLAYWRIGHT_BROWSERS_PATH="$AKDH_BROWSERS" \
    PYTHONDONTWRITEBYTECODE=1 \
    "$@"
}

supervisord_running() {
  pgrep -x supervisord >/dev/null 2>&1 || pgrep -f '/usr/bin/supervisord' >/dev/null 2>&1
}

ensure_supervisord() {
  if ! supervisord_running; then
    if command -v service >/dev/null 2>&1; then service supervisor start >/dev/null 2>&1 || true; fi
    supervisord_running || /usr/bin/supervisord -c /etc/supervisor/supervisord.conf
    local rc
    for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
      rc=0; supervisorctl status >/dev/null 2>&1 || rc=$?
      # 0 = all running, 3 = some programs not running: both mean supervisord answers
      if [ "$rc" -eq 0 ] || [ "$rc" -eq 3 ]; then return 0; fi
      sleep 0.5
    done
    warn "supervisord did not come up"
  fi
}

worker_ctl() {  # start|stop|restart|status
  local action="$1"
  if [ "$(init_system)" = systemd ]; then
    case "$action" in
      status) systemctl is-active "$AKDH_SERVICE" ;;
      *) systemctl "$action" "$AKDH_SERVICE" ;;
    esac
  else
    [ -f "$AKDH_SUPERVISOR_CONF" ] || { echo "not-installed"; return 3; }
    ensure_supervisord
    case "$action" in
      status) supervisorctl status "$AKDH_SERVICE" | awk '{print $2}' ;;
      *) supervisorctl "$action" "$AKDH_SERVICE" ;;
    esac
  fi
}

# Write keys into /etc/akdh-vps/config.json (merge, validated by the package).
# usage: write_config key=value ...  (values are JSON: true, 60, "text")
write_config() {
  "$AKDH_PY" - "$@" <<'PY'
import json, os, sys
os.environ.pop("AKDH_VPS_HOME", None)
from akdh_vps.config import get_paths, load_local_config, save_local_config
paths = get_paths()
cfg = load_local_config(paths)
for arg in sys.argv[1:]:
    key, _, raw = arg.partition("=")
    if not hasattr(cfg, key):
        sys.exit(f"unknown config key {key}")
    setattr(cfg, key, json.loads(raw))
save_local_config(cfg, paths)
print(json.dumps({k: v for k, v in cfg.to_dict().items()}, sort_keys=True))
PY
  chown "$AKDH_USER:$AKDH_USER" "$AKDH_ETC/config.json"
  chmod 640 "$AKDH_ETC/config.json"
}

json_str() {  # JSON-encode a shell string
  python3 -c 'import json,sys; print(json.dumps(sys.argv[1]))' "$1"
}
