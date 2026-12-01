#!/usr/bin/env bash
# AK DataHub VPS Browser Worker - one-command installer (idempotent, re-run safe).
#
#   sudo bash vps/scripts/install-vps.sh --server https://datahub.akdwk.in --code XXXX-XXXX [--name "VPS 1"]
#
# Options:
#   --server URL          website base URL (the worker appends /api/v1)
#   --code CODE           one-time pairing code from VPS Browser Manager (alias: --pairing-code)
#   --name NAME           device name shown on the website (default: hostname)
#   --headed              run Chrome headed on a private Xvfb display (installs xvfb)
#   --no-chrome           do not install Google Chrome (uses Playwright Chromium if Chrome is absent)
#   --release-key B64     Ed25519 public key that signs worker releases (default: the key in
#                         web/database/seeds/release_signing_public_key.txt of this checkout)
#   --skip-pair           install everything but do not pair (pair later with: akdh-vps pair ...)
#   --repair              re-pair even if credentials already exist
#   --force               continue on an unsupported OS
set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SRC_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
# shellcheck source=common.sh
. "$SCRIPT_DIR/common.sh"

SERVER=""; CODE=""; DEVICE_NAME=""; RELEASE_KEY=""; HEADED=0; NO_CHROME=0; SKIP_PAIR=0; REPAIR=0; FORCE=0
usage() { sed -n '2,16p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }
while [ $# -gt 0 ]; do
  case "$1" in
    --server) SERVER="${2:-}"; shift 2 ;;
    --code|--pairing-code) CODE="${2:-}"; shift 2 ;;
    --name) DEVICE_NAME="${2:-}"; shift 2 ;;
    --release-key) RELEASE_KEY="${2:-}"; shift 2 ;;
    --headed) HEADED=1; shift ;;
    --no-chrome) NO_CHROME=1; shift ;;
    --skip-pair|--no-pair) SKIP_PAIR=1; shift ;;
    --repair) REPAIR=1; shift ;;
    --force) FORCE=1; shift ;;
    -h|--help) usage 0 ;;
    *) warn "unknown option: $1"; usage 2 ;;
  esac
done

require_root
export DEBIAN_FRONTEND=noninteractive
STARTED=$(date +%s)
trap 'die "install failed at line $LINENO (exit $?)"' ERR

[ -f "$SRC_DIR/akdh_vps/__main__.py" ] || die "package not found next to this script ($SRC_DIR/akdh_vps)"
[ -f "$SRC_DIR/requirements.txt" ] || die "requirements.txt not found in $SRC_DIR"
if [ "$SKIP_PAIR" -eq 0 ] && { [ ! -f "$AKDH_ETC/credentials.json" ] || [ "$REPAIR" -eq 1 ]; }; then
  [ -n "$SERVER" ] || die "--server is required (or use --skip-pair)"
  [ -n "$CODE" ] || die "--code is required (or use --skip-pair)"
fi
if [ -n "$SERVER" ]; then
  case "$SERVER" in
    https://*) ;;
    http://127.0.0.1*|http://localhost*) warn "using plain http to a loopback server (testing only)" ;;
    *) die "--server must be an https:// URL" ;;
  esac
fi

# ------------------------------------------------------------------ OS check
# read os-release in a subshell so its variables do not leak into this script
OS_ID="$(. /etc/os-release && echo "${ID:-}")"
OS_VER="$(. /etc/os-release && echo "${VERSION_ID:-}")"
OS_PRETTY="$(. /etc/os-release && echo "${PRETTY_NAME:-unknown OS}")"
info "Detected $OS_PRETTY"
if [ "$OS_ID" = "ubuntu" ] && [ "$OS_VER" = "24.04" ]; then
  :
elif [ "$OS_ID" = "ubuntu" ] && [ "$OS_VER" = "22.04" ]; then
  warn "Ubuntu 22.04 is supported best-effort (24.04 recommended); continuing"
elif [ "$FORCE" -eq 1 ]; then
  warn "Unsupported OS $OS_PRETTY; continuing because --force was given"
else
  die "Unsupported OS $OS_PRETTY. Ubuntu 24.04 LTS is required (use --force to try anyway)"
fi
ARCH="$(dpkg --print-architecture)"
INIT="$(init_system)"
info "Init system: $INIT, architecture: $ARCH"

# -------------------------------------------------------------- apt packages
info "Installing system packages"
apt-get update -qq
# libatomic1: required by the node runtime bundled with Playwright (absent on minimal cloud images)
PKGS=(ca-certificates curl gnupg unzip python3 python3-venv procps fonts-liberation libatomic1)
[ "$HEADED" -eq 1 ] && PKGS+=(xvfb)
[ "$INIT" = supervisor ] && PKGS+=(supervisor cron)
apt-get install -y -qq --no-install-recommends "${PKGS[@]}" >/dev/null

# ------------------------------------------------------------- Google Chrome
CHANNEL="chrome"
if [ "$NO_CHROME" -eq 0 ]; then
  [ "$ARCH" = "amd64" ] || die "Google Chrome is only available for amd64; re-run with --no-chrome"
  info "Configuring Google's signed apt repository"
  install -d -m 0755 /etc/apt/keyrings
  tmpkey="$(mktemp)"
  curl -fsSL --proto '=https' --tlsv1.2 "$CHROME_KEY_URL" -o "$tmpkey"
  gpg --batch --yes --dearmor -o "$CHROME_KEYRING.new" "$tmpkey"
  rm -f "$tmpkey"
  chmod 0644 "$CHROME_KEYRING.new"
  mv -f "$CHROME_KEYRING.new" "$CHROME_KEYRING"
  # stop the Chrome package from writing its own (unsigned-by) repo entry
  printf 'repo_add_once="false"\nrepo_reenable_on_distupgrade="false"\n' > /etc/default/google-chrome
  echo "$CHROME_REPO_LINE" > "$CHROME_LIST"
  rm -f /etc/apt/sources.list.d/google-chrome.sources
  apt-get update -qq
  # a hand-made /usr/bin/google-chrome (regular file, not the package's alternatives
  # symlink) would block the package; keep it once as a backup
  if [ -f /usr/bin/google-chrome ] && [ ! -L /usr/bin/google-chrome ] && ! dpkg -S /usr/bin/google-chrome >/dev/null 2>&1; then
    if [ -e /usr/bin/google-chrome.akdh-backup ]; then
      rm -f /usr/bin/google-chrome
    else
      warn "/usr/bin/google-chrome is not from a package; saving it as /usr/bin/google-chrome.akdh-backup"
      mv /usr/bin/google-chrome /usr/bin/google-chrome.akdh-backup
    fi
  fi
  info "Installing google-chrome-stable"
  apt-get install -y -qq google-chrome-stable >/dev/null
  echo "$CHROME_REPO_LINE" > "$CHROME_LIST"  # in case the package rewrote it
  info "$(/opt/google/chrome/chrome --version 2>/dev/null || echo 'Chrome version unknown')"
elif [ ! -x /opt/google/chrome/chrome ]; then
  CHANNEL="chromium"
  warn "--no-chrome and Google Chrome is absent: Playwright Chromium will be installed"
fi

# ---------------------------------------------------------------- user/dirs
if ! id "$AKDH_USER" >/dev/null 2>&1; then
  info "Creating system user $AKDH_USER"
  useradd --system --home-dir "$AKDH_STATE" --no-create-home --shell /usr/sbin/nologin --user-group "$AKDH_USER"
fi
usermod -s /usr/sbin/nologin "$AKDH_USER" >/dev/null 2>&1 || true
install -d -m 0755 -o root -g root "$AKDH_APP_DIR" "$AKDH_APP_DIR/app" "$AKDH_APP_DIR/scripts"
install -d -m 0755 -o root -g root "$AKDH_BROWSERS"
install -d -m 0750 -o "$AKDH_USER" -g "$AKDH_USER" "$AKDH_ETC" "$AKDH_STATE" "$AKDH_LOG"
chown -R "$AKDH_USER:$AKDH_USER" "$AKDH_ETC" "$AKDH_STATE" "$AKDH_LOG"
install -d -m 0750 -o root -g root "$AKDH_SYSLOG"  # logs written by root helpers

# pinned release-signing public key for signed automatic worker updates (root-owned)
if [ -z "$RELEASE_KEY" ] && [ -f "$SRC_DIR/../web/database/seeds/release_signing_public_key.txt" ]; then
  RELEASE_KEY="$(tr -d ' \n\r' < "$SRC_DIR/../web/database/seeds/release_signing_public_key.txt")"
fi
if [ -n "$RELEASE_KEY" ]; then
  if [ "$(base64 -d <<<"$RELEASE_KEY" 2>/dev/null | wc -c)" -eq 32 ]; then
    printf '%s\n' "$RELEASE_KEY" > "$AKDH_PUBKEY.tmp" && chown root:root "$AKDH_PUBKEY.tmp" && chmod 0644 "$AKDH_PUBKEY.tmp" && mv "$AKDH_PUBKEY.tmp" "$AKDH_PUBKEY"
    info "Pinned worker release key: ${RELEASE_KEY:0:12}…"
  else
    die "--release-key must be a base64 Ed25519 public key (32 bytes)"
  fi
elif [ ! -s "$AKDH_PUBKEY" ]; then
  warn "no release public key pinned: signed automatic worker updates are disabled (use --release-key)"
fi
[ -f "$AKDH_ETC/credentials.json" ] && chmod 600 "$AKDH_ETC/credentials.json"

# ------------------------------------------------------------------- python
PYBIN=""
for cand in /usr/bin/python3.13 /usr/bin/python3.12 /usr/bin/python3; do
  if [ -x "$cand" ] && "$cand" -c 'import sys, venv, ensurepip; sys.exit(0 if sys.version_info >= (3, 12) else 1)' 2>/dev/null; then
    PYBIN="$cand"; break
  fi
done
[ -n "$PYBIN" ] || die "Python >= 3.12 with venv is required (Ubuntu 24.04 ships 3.12)"
if [ -x "$AKDH_PY" ] && ! "$AKDH_PY" -c 'import sys; sys.exit(0 if sys.version_info >= (3, 12) else 1)' 2>/dev/null; then
  warn "existing venv is broken or too old; recreating"
  rm -rf "$AKDH_VENV"
fi
if [ ! -x "$AKDH_PY" ]; then
  info "Creating virtualenv with $PYBIN"
  "$PYBIN" -m venv "$AKDH_VENV"
fi
info "Installing pinned Python requirements"
"$AKDH_PY" -m pip install -q --disable-pip-version-check --upgrade pip >/dev/null
"$AKDH_PY" -m pip install -q --disable-pip-version-check -r "$SRC_DIR/requirements.txt"
# Playwright drives Chrome through its bundled node runtime: make sure it can start on this host
PW_NODE="$("$AKDH_PY" -c 'from playwright._impl._driver import compute_driver_executable as c; print(c()[0])')"
if ! PW_OUT="$("$PW_NODE" --version 2>&1)"; then
  MISSING="$(ldd "$PW_NODE" 2>/dev/null | awk '/not found/ {print $1}' | tr '\n' ' ')"
  die "Playwright's driver cannot start: ${PW_OUT:0:200}${MISSING:+ (missing libraries: $MISSING)}"
fi
info "Playwright driver OK (node $PW_OUT)"

# ------------------------------------------------------------------ package
info "Installing worker package to $AKDH_APP_DIR/app"
rm -rf "$AKDH_APP_DIR/app/akdh_vps.new"
cp -a "$SRC_DIR/akdh_vps" "$AKDH_APP_DIR/app/akdh_vps.new"
find "$AKDH_APP_DIR/app/akdh_vps.new" -name '__pycache__' -prune -exec rm -rf {} +
rm -rf "$AKDH_APP_DIR/app/akdh_vps.old"
[ -d "$AKDH_APP_DIR/app/akdh_vps" ] && mv "$AKDH_APP_DIR/app/akdh_vps" "$AKDH_APP_DIR/app/akdh_vps.old"
mv "$AKDH_APP_DIR/app/akdh_vps.new" "$AKDH_APP_DIR/app/akdh_vps"
rm -rf "$AKDH_APP_DIR/app/akdh_vps.old"
chown -R root:root "$AKDH_APP_DIR/app"
chmod -R u=rwX,go=rX "$AKDH_APP_DIR/app"
SITE="$("$AKDH_PY" -c 'import sysconfig; print(sysconfig.get_paths()["purelib"])')"
echo "$AKDH_APP_DIR/app" > "$SITE/akdh_vps_app.pth"
install -m 0644 "$SRC_DIR/requirements.txt" "$AKDH_APP_DIR/requirements.txt"
for f in "$SCRIPT_DIR"/*.sh; do install -m 0755 "$f" "$AKDH_APP_DIR/scripts/"; done
chmod 0644 "$AKDH_APP_DIR/scripts/common.sh"
"$AKDH_PY" -c 'import akdh_vps; print(akdh_vps.__version__)' > "$AKDH_APP_DIR/VERSION"

if [ "$CHANNEL" = "chromium" ]; then
  info "Installing Playwright Chromium into $AKDH_BROWSERS"
  PLAYWRIGHT_BROWSERS_PATH="$AKDH_BROWSERS" "$AKDH_PY" -m playwright install --with-deps chromium
  chmod -R a+rX "$AKDH_BROWSERS"
fi

# CLI wrapper: always runs as the service user
cat > /usr/local/bin/akdh-vps <<EOF
#!/bin/sh
# AK DataHub VPS worker CLI (runs as $AKDH_USER; Chrome never runs as root)
if [ "\$(id -u)" -eq 0 ]; then
  exec runuser -u $AKDH_USER -- env HOME=$AKDH_STATE PLAYWRIGHT_BROWSERS_PATH=$AKDH_BROWSERS $AKDH_PY -m akdh_vps "\$@"
fi
exec env PLAYWRIGHT_BROWSERS_PATH=$AKDH_BROWSERS $AKDH_PY -m akdh_vps "\$@"
EOF
chmod 0755 /usr/local/bin/akdh-vps

# ------------------------------------------------------------------- config
info "Writing $AKDH_ETC/config.json"
CFG_ARGS=("browser_channel=\"$CHANNEL\"")
[ -n "$SERVER" ] && CFG_ARGS+=("server_url=$(json_str "$SERVER")")
[ -n "$DEVICE_NAME" ] && CFG_ARGS+=("device_name=$(json_str "$DEVICE_NAME")")
[ "$HEADED" -eq 1 ] && CFG_ARGS+=("headless=false")
write_config "${CFG_ARGS[@]}" >/dev/null

# --------------------------------------------------------------------- pair
PAIR_STATE="skipped (--skip-pair)"
if [ "$SKIP_PAIR" -eq 0 ]; then
  if [ -f "$AKDH_ETC/credentials.json" ] && [ "$REPAIR" -eq 0 ]; then
    PAIR_STATE="already paired (use --repair to pair again)"
  else
    info "Pairing with $SERVER"
    PAIR_ARGS=(pair --server "$SERVER" --code "$CODE")
    [ -n "$DEVICE_NAME" ] && PAIR_ARGS+=(--name "$DEVICE_NAME")
    [ "$REPAIR" -eq 1 ] && PAIR_ARGS+=(--force)
    as_worker "$AKDH_PY" -m akdh_vps "${PAIR_ARGS[@]}" || die "pairing failed (is the code still valid? codes expire after 10 minutes)"
    PAIR_STATE="paired"
  fi
fi
[ -f "$AKDH_ETC/credentials.json" ] && { chown "$AKDH_USER:$AKDH_USER" "$AKDH_ETC/credentials.json"; chmod 600 "$AKDH_ETC/credentials.json"; }

# ------------------------------------------------------------------ service
if [ "$INIT" = systemd ]; then
  info "Installing systemd units"
  cat > /etc/systemd/system/$AKDH_SERVICE.service <<EOF
[Unit]
Description=AK DataHub VPS Browser Worker
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=$AKDH_USER
Group=$AKDH_USER
WorkingDirectory=$AKDH_STATE
Environment=HOME=$AKDH_STATE
Environment=PLAYWRIGHT_BROWSERS_PATH=$AKDH_BROWSERS
Environment=PYTHONUNBUFFERED=1
ExecStart=$AKDH_PY -m akdh_vps run --quiet
Restart=always
RestartSec=5
KillMode=mixed
TimeoutStopSec=60
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
ReadWritePaths=$AKDH_ETC $AKDH_STATE $AKDH_LOG
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true
RestrictSUIDSGID=true
LockPersonality=true
UMask=0027

[Install]
WantedBy=multi-user.target
EOF
  cat > /etc/systemd/system/akdh-vps-browser-update.path <<EOF
[Unit]
Description=Watch for AK DataHub browser update requests

[Path]
PathExists=$AKDH_FLAG
Unit=akdh-vps-browser-update.service

[Install]
WantedBy=multi-user.target
EOF
  cat > /etc/systemd/system/akdh-vps-worker-update.path <<EOF
[Unit]
Description=Watch for signed AK DataHub worker update requests

[Path]
PathExists=$AKDH_WFLAG
Unit=akdh-vps-worker-update.service

[Install]
WantedBy=multi-user.target
EOF
  cat > /etc/systemd/system/akdh-vps-worker-update.service <<EOF
[Unit]
Description=Verify (Ed25519) and install a signed AK DataHub VPS worker release

[Service]
Type=oneshot
User=root
ExecStart=$AKDH_APP_DIR/scripts/update-worker.sh --from-request
StandardOutput=append:$AKDH_SYSLOG/worker-update.log
StandardError=inherit
EOF
  cat > /etc/systemd/system/akdh-vps-browser-update.service <<EOF
[Unit]
Description=Update Google Chrome for the AK DataHub VPS worker

[Service]
Type=oneshot
User=root
ExecStart=$AKDH_APP_DIR/scripts/update-worker.sh --browser-only
EOF
  systemctl daemon-reload
  systemctl enable --now akdh-vps-browser-update.path >/dev/null
  systemctl enable --now akdh-vps-worker-update.path >/dev/null
  systemctl enable $AKDH_SERVICE >/dev/null
  systemctl restart $AKDH_SERVICE
else
  info "systemd is not PID 1: using supervisor + cron fallback"
  cat > "$AKDH_SUPERVISOR_CONF" <<EOF
[program:$AKDH_SERVICE]
command=$AKDH_PY -m akdh_vps run --quiet
user=$AKDH_USER
directory=$AKDH_STATE
environment=HOME="$AKDH_STATE",PLAYWRIGHT_BROWSERS_PATH="$AKDH_BROWSERS",PYTHONUNBUFFERED="1"
umask=027
autostart=true
autorestart=true
startsecs=5
startretries=1000
stopsignal=TERM
stopwaitsecs=60
stopasgroup=false
killasgroup=true
stdout_logfile=$AKDH_SYSLOG/supervisor.out.log
stdout_logfile_maxbytes=5MB
stdout_logfile_backups=3
redirect_stderr=true
EOF
  cat > "$AKDH_CRON" <<EOF
# AK DataHub: apply browser update requests written by the worker (update_browser command)
SHELL=/bin/sh
PATH=/usr/sbin:/usr/bin:/sbin:/bin
* * * * * root [ -f $AKDH_FLAG ] && $AKDH_APP_DIR/scripts/update-worker.sh --browser-only >> $AKDH_SYSLOG/browser-update.log 2>&1
* * * * * root [ -f $AKDH_WFLAG ] && $AKDH_APP_DIR/scripts/update-worker.sh --from-request >> $AKDH_SYSLOG/worker-update.log 2>&1
EOF
  chmod 0644 "$AKDH_CRON"
  pgrep -x cron >/dev/null 2>&1 || service cron start >/dev/null 2>&1 || cron || warn "could not start cron"
  ensure_supervisord
  supervisorctl reread >/dev/null
  supervisorctl update >/dev/null
  supervisorctl restart $AKDH_SERVICE >/dev/null || supervisorctl start $AKDH_SERVICE >/dev/null
fi

# ------------------------------------------------------------------- health
trap - ERR
info "Running health check"
HC_ARGS=()
[ -f "$AKDH_ETC/credentials.json" ] || HC_ARGS+=(--allow-unpaired)
HC_RC=0
"$AKDH_APP_DIR/scripts/health-check.sh" "${HC_ARGS[@]}" || HC_RC=$?

CHROME_V="$(/opt/google/chrome/chrome --version 2>/dev/null || echo "n/a ($CHANNEL)")"
cat <<EOF

================ AK DataHub VPS worker ================
 version        : $(cat "$AKDH_APP_DIR/VERSION")
 browser        : $CHROME_V
 python         : $("$AKDH_PY" -c 'import platform; print(platform.python_version())')  ($AKDH_VENV)
 service        : $INIT ($AKDH_SERVICE: $(worker_ctl status 2>/dev/null || echo unknown))
 pairing        : $PAIR_STATE
 server         : ${SERVER:-$("$AKDH_PY" -c 'from akdh_vps.config import load_local_config; print(load_local_config().server_url or "not set")')}
 health check   : $([ "$HC_RC" -eq 0 ] && echo PASSED || echo "FAILED (exit $HC_RC)")
 logs           : $AKDH_LOG/worker.log
 CLI            : akdh-vps status | akdh-vps health
 took           : $(( $(date +%s) - STARTED )) s
=======================================================
EOF
exit "$HC_RC"
