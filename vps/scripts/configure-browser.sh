#!/usr/bin/env bash
# Configure the worker's browser and restart it.
#
#   configure-browser.sh [--headless|--headed] [--timeout SECONDS]
#                        [--channel chrome|chromium] [--sandbox auto|on|off]
#                        [--screenshot-format jpeg|png] [--no-restart] [--show]
#
# Note: a "headless" value sent by the website (heartbeat config) overrides the local one.
set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SCRIPT_DIR/common.sh"

ARGS=(); RESTART=1; SHOW=0; HEADED=0
while [ $# -gt 0 ]; do
  case "$1" in
    --headless) ARGS+=("headless=true"); shift ;;
    --headed) ARGS+=("headless=false"); HEADED=1; shift ;;
    --timeout)
      [[ "${2:-}" =~ ^[0-9]+$ ]] || die "--timeout needs a number of seconds"
      ARGS+=("browser_timeout_seconds=$2"); shift 2 ;;
    --channel)
      case "${2:-}" in chrome|chromium) ;; *) die "--channel must be chrome or chromium" ;; esac
      ARGS+=("browser_channel=\"$2\""); shift 2 ;;
    --sandbox)
      case "${2:-}" in auto|on|off) ;; *) die "--sandbox must be auto, on or off" ;; esac
      ARGS+=("chrome_sandbox=\"$2\""); shift 2 ;;
    --screenshot-format)
      case "${2:-}" in jpeg|png) ;; *) die "--screenshot-format must be jpeg or png" ;; esac
      ARGS+=("screenshot_format=\"$2\""); shift 2 ;;
    --no-restart) RESTART=0; shift ;;
    --show) SHOW=1; shift ;;
    -h|--help) sed -n '2,9p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) die "unknown option: $1" ;;
  esac
done
require_root
[ -x "$AKDH_PY" ] || die "worker is not installed; run install-vps.sh first"

if [ "$HEADED" -eq 1 ] && ! command -v Xvfb >/dev/null 2>&1; then
  info "Installing xvfb for headed mode"
  DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends xvfb >/dev/null
fi

if [ ${#ARGS[@]} -eq 0 ] || [ "$SHOW" -eq 1 ]; then
  cat "$AKDH_ETC/config.json"
  [ ${#ARGS[@]} -eq 0 ] && exit 0
fi
info "Updating $AKDH_ETC/config.json"
write_config "${ARGS[@]}"
if [ "$RESTART" -eq 1 ]; then
  info "Restarting worker"
  worker_ctl restart >/dev/null || warn "worker service is not running"
fi
