#!/usr/bin/env bash
# Update the AK DataHub VPS worker, or only Google Chrome.
#
#   update-worker.sh [SOURCE] [--sha256 HEX] [--no-restart]
#       SOURCE: a local .zip / directory, or an https:// URL.
#       default: <server_url>/downloads/akdh-vps-worker.zip from /etc/akdh-vps/config.json
#   update-worker.sh --from-request
#       Signed automatic update: read /var/lib/akdh-vps/update-worker.request (written by the
#       worker from the website's advertised release), download it, check sha256 and verify the
#       Ed25519 signature over "akdh-vps-worker\n<version>\n<sha256>" against the public key
#       pinned at install time (/etc/akdh-vps/release_public_key). Nothing unsigned is installed.
#   update-worker.sh --browser-only
#       apt-get install --only-upgrade google-chrome-stable, then restart the worker.
#       Run by akdh-vps-browser-update.path (systemd) or cron when the worker
#       writes /var/lib/akdh-vps/update-browser.request.
set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SCRIPT_DIR/common.sh"

SOURCE=""; SHA256=""; BROWSER_ONLY=0; RESTART=1; FROM_REQUEST=0; EXPECT_VERSION=""; SIGNATURE=
while [ $# -gt 0 ]; do
  case "$1" in
    --browser-only) BROWSER_ONLY=1; shift ;;
    --from-request) FROM_REQUEST=1; shift ;;
    --sha256) SHA256="$(echo "${2:-}" | tr 'A-F' 'a-f')"; shift 2 ;;
    --no-restart) RESTART=0; shift ;;
    -h|--help) sed -n '2,10p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    -*) die "unknown option: $1" ;;
    *) SOURCE="$1"; shift ;;
  esac
done
require_root
export DEBIAN_FRONTEND=noninteractive

LOCK=/run/akdh-vps-update.lock
exec 9>"$LOCK"
flock -n 9 || { info "another update is running"; exit 0; }

restart_worker() {
  [ "$RESTART" -eq 1 ] || return 0
  info "Restarting worker"
  worker_ctl restart >/dev/null 2>&1 || warn "could not restart the worker service"
}

# ------------------------------------------------------------ browser only
if [ "$BROWSER_ONLY" -eq 1 ]; then
  rm -f "$AKDH_FLAG"  # consume the request first so a failure cannot loop forever
  info "$(date -Is) browser update requested"
  if [ -x /opt/google/chrome/chrome ] || dpkg -s google-chrome-stable >/dev/null 2>&1; then
    BEFORE="$(/opt/google/chrome/chrome --version 2>/dev/null || echo none)"
    apt-get update -qq -o Dir::Etc::sourcelist="$CHROME_LIST" -o Dir::Etc::sourceparts=- -o APT::Get::List-Cleanup=0 \
      || apt-get update -qq
    apt-get install -y -qq --only-upgrade google-chrome-stable >/dev/null
    AFTER="$(/opt/google/chrome/chrome --version 2>/dev/null || echo none)"
    info "Chrome: $BEFORE -> $AFTER"
  else
    info "Google Chrome not installed; updating Playwright Chromium"
    PLAYWRIGHT_BROWSERS_PATH="$AKDH_BROWSERS" "$AKDH_PY" -m playwright install chromium
    chmod -R a+rX "$AKDH_BROWSERS"
  fi
  restart_worker
  exit 0
fi

# ------------------------------------------------------------ signed request
write_result() { # write_result <ok:true|false> <message>
  [ "$FROM_REQUEST" -eq 1 ] || return 0
  # the state dir is writable by the service user: never follow a planted symlink as root
  python3 -I -c 'import json, os, sys, time
p = sys.argv[4]
try:
    os.unlink(p)
except FileNotFoundError:
    pass
fd = os.open(p, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o644)
with os.fdopen(fd, "w") as f:
    json.dump({"version": sys.argv[1], "ok": sys.argv[2] == "true", "error": None if sys.argv[2] == "true" else sys.argv[3][:300], "signature": sys.argv[5][:100], "finished_at": int(time.time())}, f)' \
    "${EXPECT_VERSION:-unknown}" "$1" "$2" "$AKDH_WRESULT" "${SIGNATURE:-}" 2>/dev/null || true
}
if [ "$FROM_REQUEST" -eq 1 ]; then
  [ -f "$AKDH_WFLAG" ] || { info "no worker update request"; exit 0; }
  # The request file is written by the unprivileged worker: parse it strictly, trust nothing
  # in it until the signature verifies against the root-owned pinned key.
  REQ="$(python3 -I -c 'import json, os, re, sys
fd = os.open(sys.argv[1], os.O_RDONLY | os.O_NOFOLLOW)
d = json.loads(os.read(fd, 8192))
v, u, h, s = (str(d.get(k) or "") for k in ("version", "download_url", "sha256", "signature"))
ok = re.fullmatch(r"\d{1,3}\.\d{1,3}\.\d{1,4}", v) and re.fullmatch(r"(https://[!-~]{4,490}|http://(127\.0\.0\.1|localhost)(:\d+)?/[!-~]{0,480})", u) \
     and re.fullmatch(r"[0-9a-f]{64}", h) and re.fullmatch(r"[A-Za-z0-9+/]{86}==", s) and "\x27" not in u
print("\n".join((v, u, h, s)) if ok else "")' "$AKDH_WFLAG" 2>/dev/null || true)"
  rm -f "$AKDH_WFLAG"  # consume first so a bad request cannot loop
  [ -n "$REQ" ] || { write_result false "malformed update request"; die "malformed update request"; }
  EXPECT_VERSION="$(sed -n 1p <<<"$REQ")"; SOURCE="$(sed -n 2p <<<"$REQ")"
  SHA256="$(sed -n 3p <<<"$REQ")"; SIGNATURE="$(sed -n 4p <<<"$REQ")"
  [ -s "$AKDH_PUBKEY" ] || { write_result false "no release public key pinned on this VPS"; die "no pinned release public key ($AKDH_PUBKEY); re-run install-vps.sh --release-key"; }
  info "$(date -Is) signed worker update to $EXPECT_VERSION requested"
fi

verify_signature() { # verify_signature <archive>
  local dir pub
  dir="$(mktemp -d /tmp/akdh-vps-sig.XXXXXX)"
  pub="$(tr -d ' \n\r' < "$AKDH_PUBKEY")"
  # Ed25519 SubjectPublicKeyInfo = fixed 12-byte DER prefix + raw 32-byte key
  { printf '\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00'; base64 -d <<<"$pub"; } > "$dir/pub.der" 2>/dev/null
  [ "$(stat -c %s "$dir/pub.der")" -eq 44 ] || { rm -rf "$dir"; return 1; }
  openssl pkey -pubin -inform DER -in "$dir/pub.der" -out "$dir/pub.pem" 2>/dev/null || { rm -rf "$dir"; return 1; }
  printf 'akdh-vps-worker\n%s\n%s' "$EXPECT_VERSION" "$SHA256" > "$dir/msg"
  base64 -d <<<"$SIGNATURE" > "$dir/sig" 2>/dev/null || { rm -rf "$dir"; return 1; }
  if openssl pkeyutl -verify -pubin -inkey "$dir/pub.pem" -rawin -in "$dir/msg" -sigfile "$dir/sig" >/dev/null 2>&1; then
    rm -rf "$dir"; return 0
  fi
  rm -rf "$dir"; return 1
}

# ------------------------------------------------------------ worker update
[ -x "$AKDH_PY" ] || die "worker is not installed ($AKDH_VENV missing); run install-vps.sh first"
if [ -z "$SOURCE" ]; then
  SERVER="$("$AKDH_PY" -c 'from akdh_vps.config import load_local_config; print(load_local_config().server_url)')"
  [ -n "$SERVER" ] || die "no SOURCE given and server_url is not configured"
  SOURCE="${SERVER%/}/downloads/akdh-vps-worker.zip"
fi

WORK="$(mktemp -d /tmp/akdh-vps-update.XXXXXX)"
on_exit() {
  local rc=$?
  rm -rf "$WORK"
  if [ "$rc" -ne 0 ]; then write_result false "update failed (exit $rc), see /var/log/akdh-vps-system/worker-update.log"; fi
}
trap on_exit EXIT
case "$SOURCE" in
  https://*|http://127.0.0.1*|http://localhost*)
    info "Downloading $SOURCE"
    curl -fsSL --proto '=https,http' --max-filesize 104857600 -o "$WORK/pkg.zip" "$SOURCE" \
      || die "download failed: $SOURCE"
    ARCHIVE="$WORK/pkg.zip" ;;
  http://*) die "refusing plain http download: $SOURCE" ;;
  *)
    [ -e "$SOURCE" ] || die "source not found: $SOURCE"
    ARCHIVE="$SOURCE" ;;
esac

case "$SOURCE" in
  https://*|http://*) [ -n "$SHA256" ] || die "downloads need --sha256 (or a signed request via --from-request)" ;;
esac
if [ -n "$SHA256" ]; then
  [ -f "$ARCHIVE" ] || die "--sha256 needs a file source"
  ACTUAL="$(sha256sum "$ARCHIVE" | awk '{print $1}')"
  [ "$ACTUAL" = "$SHA256" ] || die "sha256 mismatch: expected $SHA256, got $ACTUAL"
  info "sha256 verified"
fi
if [ "$FROM_REQUEST" -eq 1 ]; then
  verify_signature "$ARCHIVE" || die "Ed25519 signature verification FAILED; nothing installed"
  info "Ed25519 signature verified against the pinned release key"
fi

if [ -d "$ARCHIVE" ]; then
  SRC_ROOT="$ARCHIVE"
else
  mkdir -p "$WORK/x"
  unzip -q "$ARCHIVE" -d "$WORK/x" || die "not a valid zip archive"
  SRC_ROOT="$WORK/x"
fi
PKG="$(find "$SRC_ROOT" -maxdepth 3 -type f -path '*/akdh_vps/__main__.py' -print -quit)"
[ -n "$PKG" ] || die "archive does not contain the akdh_vps package"
PKG_DIR="$(dirname "$PKG")"
ROOT_DIR="$(dirname "$PKG_DIR")"
[ -f "$PKG_DIR/__init__.py" ] || die "akdh_vps/__init__.py missing"
NEW_VERSION="$(cd "$ROOT_DIR" && "$AKDH_PY" -I -c 'import ast,sys
src=open("akdh_vps/__init__.py").read()
for n in ast.parse(src).body:
    if isinstance(n, ast.Assign) and getattr(n.targets[0], "id", "") == "__version__":
        print(n.value.value)')"
if [ -n "$EXPECT_VERSION" ] && [ "$NEW_VERSION" != "$EXPECT_VERSION" ]; then
  die "archive contains $NEW_VERSION but the signed release is $EXPECT_VERSION"
fi
info "Installing worker $NEW_VERSION (was $(cat "$AKDH_APP_DIR/VERSION" 2>/dev/null || echo unknown))"

if [ -f "$ROOT_DIR/requirements.txt" ]; then
  "$AKDH_PY" -m pip install -q --disable-pip-version-check -r "$ROOT_DIR/requirements.txt"
  install -m 0644 "$ROOT_DIR/requirements.txt" "$AKDH_APP_DIR/requirements.txt"
fi
rm -rf "$AKDH_APP_DIR/app/akdh_vps.new" "$AKDH_APP_DIR/app/akdh_vps.old"
cp -a "$PKG_DIR" "$AKDH_APP_DIR/app/akdh_vps.new"
find "$AKDH_APP_DIR/app/akdh_vps.new" -name '__pycache__' -prune -exec rm -rf {} +
chown -R root:root "$AKDH_APP_DIR/app/akdh_vps.new"
chmod -R u=rwX,go=rX "$AKDH_APP_DIR/app/akdh_vps.new"
[ -d "$AKDH_APP_DIR/app/akdh_vps" ] && mv "$AKDH_APP_DIR/app/akdh_vps" "$AKDH_APP_DIR/app/akdh_vps.old"
mv "$AKDH_APP_DIR/app/akdh_vps.new" "$AKDH_APP_DIR/app/akdh_vps"
if ! "$AKDH_PY" -c 'import akdh_vps.worker, akdh_vps.__main__' 2>/dev/null; then
  warn "new package fails to import; rolling back"
  rm -rf "$AKDH_APP_DIR/app/akdh_vps"
  mv "$AKDH_APP_DIR/app/akdh_vps.old" "$AKDH_APP_DIR/app/akdh_vps"
  die "update aborted"
fi
rm -rf "$AKDH_APP_DIR/app/akdh_vps.old"
if [ -d "$ROOT_DIR/scripts" ]; then
  for f in "$ROOT_DIR"/scripts/*.sh; do [ -f "$f" ] && install -m 0755 "$f" "$AKDH_APP_DIR/scripts/"; done
  chmod 0644 "$AKDH_APP_DIR/scripts/common.sh" 2>/dev/null || true
fi
echo "$NEW_VERSION" > "$AKDH_APP_DIR/VERSION"
write_result true ""
restart_worker
info "Worker updated to $NEW_VERSION"
