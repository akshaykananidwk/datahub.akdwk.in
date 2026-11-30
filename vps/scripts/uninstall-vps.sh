#!/usr/bin/env bash
# Remove the AK DataHub VPS worker.
#
#   uninstall-vps.sh [--keep-data] [--remove-chrome] [--yes]
#
#   default        : stop + remove services, app, venv, CLI wrapper, cron; wipe
#                    credentials; remove /etc/akdh-vps, /var/lib/akdh-vps, logs and the akdhvps user
#   --keep-data    : keep /etc/akdh-vps (incl. credentials), state and logs, and the user
#   --remove-chrome: also purge google-chrome-stable and Google's apt repo/keyring
# Revoke the device on the website (VPS Browser Manager) as well.
set -Eeuo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SCRIPT_DIR/common.sh"

KEEP=0; CHROME=0; YES=0
while [ $# -gt 0 ]; do
  case "$1" in
    --keep-data) KEEP=1 ;;
    --remove-chrome) CHROME=1 ;;
    --yes|-y) YES=1 ;;
    -h|--help) sed -n '2,11p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) die "unknown option: $1" ;;
  esac
  shift
done
require_root
if [ "$YES" -eq 0 ] && [ -t 0 ]; then
  read -r -p "Remove the AK DataHub VPS worker from this server? [y/N] " a
  case "$a" in y|Y|yes) ;; *) echo "aborted"; exit 1 ;; esac
fi

if [ -f /etc/systemd/system/$AKDH_SERVICE.service ] && [ "$(init_system)" = systemd ]; then
  info "Removing systemd units"
  systemctl disable --now $AKDH_SERVICE akdh-vps-browser-update.path akdh-vps-worker-update.path >/dev/null 2>&1 || true
fi
rm -f /etc/systemd/system/$AKDH_SERVICE.service /etc/systemd/system/akdh-vps-browser-update.path /etc/systemd/system/akdh-vps-browser-update.service /etc/systemd/system/akdh-vps-worker-update.path /etc/systemd/system/akdh-vps-worker-update.service
if [ "$(init_system)" = systemd ]; then systemctl daemon-reload || true; fi
if [ -f "$AKDH_SUPERVISOR_CONF" ]; then
  info "Removing supervisor program"
  supervisorctl stop $AKDH_SERVICE >/dev/null 2>&1 || true
  rm -f "$AKDH_SUPERVISOR_CONF"
  supervisorctl reread >/dev/null 2>&1 || true
  supervisorctl update >/dev/null 2>&1 || true
fi
rm -f "$AKDH_CRON" /usr/local/bin/akdh-vps
pkill -u "$AKDH_USER" >/dev/null 2>&1 || true

if [ "$KEEP" -eq 0 ]; then
  if [ -f "$AKDH_ETC/credentials.json" ]; then
    info "Wiping credentials"
    shred -u "$AKDH_ETC/credentials.json" 2>/dev/null || rm -f "$AKDH_ETC/credentials.json"
  fi
  rm -rf "$AKDH_ETC" "$AKDH_STATE" "$AKDH_LOG" "$AKDH_SYSLOG"
  if id "$AKDH_USER" >/dev/null 2>&1; then
    info "Removing user $AKDH_USER"
    userdel "$AKDH_USER" >/dev/null 2>&1 || warn "could not remove user $AKDH_USER"
  fi
fi
info "Removing $AKDH_APP_DIR"
rm -rf "$AKDH_APP_DIR"

if [ "$CHROME" -eq 1 ]; then
  info "Purging Google Chrome"
  DEBIAN_FRONTEND=noninteractive apt-get purge -y -qq google-chrome-stable >/dev/null 2>&1 || true
  rm -f "$CHROME_LIST" "$CHROME_KEYRING" /etc/default/google-chrome
fi
info "Uninstalled.$([ "$KEEP" -eq 1 ] && echo " Data kept in $AKDH_ETC, $AKDH_STATE, $AKDH_LOG.") Revoke the device on the website too."
