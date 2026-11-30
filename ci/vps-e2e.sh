#!/usr/bin/env bash
# AK DataHub — VPS Remote Browser end-to-end verification against the REAL website backend.
#   website (PHP + MySQL + background worker)  ⇄  vps/scripts/install-vps.sh-installed worker
#   (dedicated non-root user, Google Chrome Stable, systemd or supervisor)
# Covers: real Chrome install, signed automatic worker update (Ed25519, forged request rejected), pairing with a website code, website-submitted jobs (local page +
# real Google Maps search), Chrome launch, screenshots + status on the website (via HTTP as an
# admin), allowlisted commands, worker restart mid-job, website outage + reconnection, revocation.
#   run as root.  env: DB_PASS (MySQL root password), EVIDENCE (output dir), MAPS_REQUIRED=1|0
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
EVIDENCE="${EVIDENCE:-$ROOT/evidence-vps}"; mkdir -p "$EVIDENCE/screenshots"
PORT=8098; PAGES=8099; DB_NAME="${DB_NAME:-akdh_vps}"
SITE="http://127.0.0.1:$PORT"
CLI="php $ROOT/ci/akdh-cli.php"
MAPS_REQUIRED="${MAPS_REQUIRED:-1}"
STEP=0
step() { STEP=$((STEP + 1)); echo; echo "=== [$STEP] $* ==="; }
fail() { echo "FAILED: $*" >&2; exit 1; }
jget() { php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $d = is_array($d) ? ($d[$k] ?? null) : null; } echo is_bool($d) ? ($d ? "true" : "false") : (is_array($d) ? json_encode($d) : (string)$d);' "$1"; }
wait_for() { # wait_for <seconds> <description> <command...>
  local t=$1 d=$2; shift 2
  for _ in $(seq 1 "$t"); do if "$@" >/dev/null 2>&1; then return 0; fi; sleep 1; done
  fail "timed out after ${t}s waiting for: $d"
}
job_status() { (cd "$ROOT/web" && $CLI vps-job-status "$1"); }
job_is() { [ "$(job_status "$1" | jget status)" = "$2" ]; }
job_done() { local s; s="$(job_status "$1" | jget status)"; [ "$s" = completed ] || [ "$s" = failed ]; }

start_site() {
  (cd "$ROOT/web" && PHP_CLI_SERVER_WORKERS=4 exec php -S 127.0.0.1:$PORT -t public public/index.php) >> "$EVIDENCE/php-server.log" 2>&1 &
  SERVER=$!
  wait_for 30 "website up" curl -sf "$SITE/health"
}

# ------------------------------------------------------------------ website
step "Install the website (real installer, MySQL) and start it with its background worker"
cd "$ROOT/web"
mysql -h127.0.0.1 -u"${DB_USER:-root}" -p"$DB_PASS" --protocol=TCP -e "DROP DATABASE IF EXISTS $DB_NAME; CREATE DATABASE $DB_NAME CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
rm -f config/config.php storage/installed.lock
php bin/install.php --db-host=127.0.0.1 --db-name="$DB_NAME" --db-user="${DB_USER:-root}" --db-pass="$DB_PASS" \
  --admin-email=vps-ci@example.com --admin-password=VpsCiPass12345 --url="$SITE" --demo=600 > "$EVIDENCE/install-website.log"
$CLI vps-settings "allowed_domains=google.com\\nexample.com\\n127.0.0.1" retry_count=2 browser_timeout=60 > "$EVIDENCE/vps-config.json"
start_site
( while true; do php bin/worker.php --once --max-time=1 --quiet || true; sleep 5; done ) > "$EVIDENCE/site-worker.log" 2>&1 &
SITE_WORKER=$!
( cd "$ROOT/vps" && exec python3 -c 'import sys, time; sys.path.insert(0, "tests"); import page_server as p
s = p._Server(("127.0.0.1", int(sys.argv[1])), p._Handler); s.hits = []; s.serve_forever()' "$PAGES" ) > "$EVIDENCE/page-server.log" 2>&1 &
PAGESRV=$!
trap 'kill $SERVER $SITE_WORKER $PAGESRV 2>/dev/null || true' EXIT
wait_for 15 "local test pages" curl -sf "http://127.0.0.1:$PAGES/index.html"
curl -s "$SITE/health" | tee "$EVIDENCE/health.json"; echo

# ------------------------------------------------------------------ VPS install + pairing
step "Generate a VPS pairing code on the website and run the real installer"
# throw-away release-signing key for this run (production keys never touch CI logs or evidence)
KEYDIR="$(mktemp -d)"; chmod 700 "$KEYDIR"
php "$ROOT/web/bin/make-release.php" --keygen --out="$KEYDIR" > /dev/null
PUB="$(php -r 'echo base64_encode(sodium_crypto_sign_publickey_from_secretkey(base64_decode(trim(file_get_contents($argv[1])))));' "$KEYDIR/release.key")"
(cd "$ROOT/web" && $CLI set-public-key "$PUB" > /dev/null)
CODE="$(cd "$ROOT/web" && $CLI vps-pair-code | jget code)"
[ -n "$CODE" ] || fail "no pairing code"
bash "$ROOT/vps/scripts/install-vps.sh" --server "$SITE" --code "$CODE" --name ci-vps --release-key "$PUB" 2>&1 | tee "$EVIDENCE/install-vps.log"
stat -c '%a %U %n' /opt/akdh-vps/release_public_key | tee "$EVIDENCE/release-key-perms.txt"
grep -q '^644 root ' "$EVIDENCE/release-key-perms.txt" || fail "pinned release key must be root-owned"
id akdhvps | tee "$EVIDENCE/service-user.txt"
[ "$(id -u akdhvps)" != 0 ] || fail "service user must not be root"
google-chrome --version | tee "$EVIDENCE/chrome-version.txt"
grep -q "Google Chrome" "$EVIDENCE/chrome-version.txt" || fail "Google Chrome Stable not installed"
stat -c '%a %U %n' /etc/akdh-vps/credentials.json | tee "$EVIDENCE/credentials-perms.txt"
grep -q '^600 akdhvps ' "$EVIDENCE/credentials-perms.txt" || fail "credentials must be 600 akdhvps"

step "VPS is online on the website with telemetry (Chrome, Python, Playwright, CPU/RAM/disk)"
vps_online() { local d; d="$(cd "$ROOT/web" && $CLI vps-device ci-vps)"; [ "$(echo "$d" | jget status)" = online ] && [ -n "$(echo "$d" | jget meta.chrome_version)" ]; }
wait_for 90 "VPS online with telemetry" vps_online
(cd "$ROOT/web" && $CLI vps-device ci-vps) | tee "$EVIDENCE/vps-device.json"; echo

# ------------------------------------------------------------------ jobs submitted on the website
step "Submit an 'Open URL' job on the website (as admin, through the Remote Browser form)"
JAR="$EVIDENCE/.cookies"; rm -f "$JAR"
csrf() { curl -s -b "$JAR" -c "$JAR" "$SITE$1" | grep -o 'name="csrf-token" content="[^"]*"' | head -1 | sed 's/.*content="//; s/"$//'; }
TOK="$(csrf /login)"
curl -s -b "$JAR" -c "$JAR" -o /dev/null -d "_csrf=$TOK&email=vps-ci@example.com&password=VpsCiPass12345" "$SITE/login"
TOK="$(csrf /remote-browser)"
DEV_UUID="$(cd "$ROOT/web" && $CLI vps-device ci-vps | jget uuid)"
LOC="$(curl -s -b "$JAR" -c "$JAR" -o /dev/null -w '%{redirect_url}' --data-urlencode "_csrf=$TOK" --data-urlencode "device_id=$DEV_UUID" \
  --data-urlencode "workflow=open_url" --data-urlencode "command=http://127.0.0.1:$PAGES/redirect" "$SITE/remote-browser")"
J1_UUID="${LOC##*/}"
echo "job page: $LOC"
J1="$(cd "$ROOT/web" && php -r 'require "app/bootstrap.php"; echo App\Core\DB::scalar("SELECT id FROM extraction_jobs WHERE uuid = ?", [$argv[1]]);' "$J1_UUID")"
[ -n "$J1" ] || fail "website did not create the job"
wait_for 120 "job $J1 finished" job_done "$J1"
job_status "$J1" | tee "$EVIDENCE/job-open-url.json"; echo
job_is "$J1" completed || fail "Open URL job did not complete"
[ "$(job_status "$J1" | jget result.http_status)" = 200 ] || fail "expected HTTP 200"
[ "$(job_status "$J1" | jget result.title)" = "Test Page" ] || fail "expected final page title"

step "Screenshots and job status are visible on the website (authenticated HTTP)"
curl -s -b "$JAR" "$SITE/remote-browser/jobs/$J1_UUID" > "$EVIDENCE/job-page.html"
grep -q 'completed' "$EVIDENCE/job-page.html" || fail "job page does not show completed"
SHOT="$(grep -o '/remote-browser/screenshots/[0-9a-f-]\{36\}' "$EVIDENCE/job-page.html" | head -1)"
[ -n "$SHOT" ] || fail "no screenshot on the job page"
CT="$(curl -s -b "$JAR" -o "$EVIDENCE/screenshots/open-url.img" -w '%{content_type}' "$SITE$SHOT")"
echo "screenshot content-type: $CT, $(stat -c %s "$EVIDENCE/screenshots/open-url.img") bytes"
case "$CT" in image/jpeg|image/png) ;; *) fail "screenshot not served as an image";; esac
python3 - "$EVIDENCE/screenshots/open-url.img" <<'PY' || fail "screenshot is not a valid image"
import struct, sys
b = open(sys.argv[1], 'rb').read()
if b[:8] == b'\x89PNG\r\n\x1a\n':
    w, h = struct.unpack('>II', b[16:24])
elif b[:3] == b'\xff\xd8\xff':
    i, w, h = 2, 0, 0
    while i < len(b):
        if b[i] != 0xFF: break
        m = b[i + 1]; ln = struct.unpack('>H', b[i + 2:i + 4])[0]
        if m in (0xC0, 0xC1, 0xC2): h, w = struct.unpack('>HH', b[i + 5:i + 9]); break
        i += 2 + ln
else:
    sys.exit(1)
print(f"valid image {w}x{h}")
sys.exit(0 if w >= 800 and h >= 400 else 1)
PY
ANON="$(curl -s -o /dev/null -w '%{http_code}' "$SITE$SHOT")"
[ "$ANON" = 302 ] || [ "$ANON" = 401 ] || fail "screenshot reachable without login ($ANON)"
echo "anonymous access to the screenshot: HTTP $ANON (blocked)"

step "Google Maps search workflow in real Google Chrome ('hotels in dwarka')"
J2="$(cd "$ROOT/web" && $CLI vps-job google_maps_search "hotels in dwarka" | jget id)"
wait_for 150 "maps job finished" job_done "$J2"
job_status "$J2" | tee "$EVIDENCE/job-google-maps.json"; echo
if job_is "$J2" completed; then
  [ "$(job_status "$J2" | jget result.search_context.keyword)" = hotels ] || fail "search context keyword"
  [ "$(job_status "$J2" | jget result.search_context.location)" = dwarka ] || fail "search context location"
  P="$(job_status "$J2" | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo $d["screenshots"][0]["path"] ?? "";')"
  [ -n "$P" ] && cp "$ROOT/web/storage/screenshots/$P" "$EVIDENCE/screenshots/google-maps.${P##*.}"
elif [ "$MAPS_REQUIRED" = 1 ]; then
  fail "Google Maps job did not complete"
else
  echo "WARNING: Google Maps job did not complete on this runner (MAPS_REQUIRED=0)"
fi

# ------------------------------------------------------------------ commands
step "Allowlisted commands from the website: health_check, restart_browser"
cmd_done() { [ "$(cd "$ROOT/web" && $CLI command-status "$1" | jget status)" = "done" ]; }
C1="$(cd "$ROOT/web" && $CLI vps-command health_check | jget id)"
C2="$(cd "$ROOT/web" && $CLI vps-command restart_browser | jget id)"
wait_for 120 "health_check acked" cmd_done "$C1"
wait_for 120 "restart_browser acked" cmd_done "$C2"
(cd "$ROOT/web" && $CLI command-status "$C1"; $CLI command-status "$C2") | tee "$EVIDENCE/commands.json"; echo
if (cd "$ROOT/web" && $CLI vps-command 'rm -rf /' >/dev/null 2>&1); then fail "arbitrary command accepted"; fi
echo "arbitrary command refused by the website"

# ------------------------------------------------------------------ restart mid-job
step "Worker restart in the middle of a job: the job is re-claimed and completes exactly once"
J3="$(cd "$ROOT/web" && $CLI vps-job open_url "http://127.0.0.1:$PAGES/slowload?ms=15000" | jget id)"
wait_for 60 "slow job running" job_is "$J3" running
sleep 3
bash "$ROOT/vps/scripts/stop-worker.sh" | tee -a "$EVIDENCE/restart.log"
sleep 3
bash "$ROOT/vps/scripts/start-worker.sh" | tee -a "$EVIDENCE/restart.log"
wait_for 180 "job $J3 finished after restart" job_done "$J3"
job_status "$J3" | tee "$EVIDENCE/job-after-restart.json"; echo
job_is "$J3" completed || fail "job did not complete after the worker restart"

# ------------------------------------------------------------------ website outage
step "Website outage: worker keeps retrying, reconnects, and processes a job queued during the outage"
kill "$SERVER"; wait "$SERVER" 2>/dev/null || true
J4="$(cd "$ROOT/web" && $CLI vps-job page_check "http://127.0.0.1:$PAGES/index.html" | jget id)"
echo "website down for 45 s; job $J4 queued meanwhile"
sleep 45
start_site
wait_for 120 "job $J4 finished after reconnect" job_done "$J4"
job_status "$J4" | tee "$EVIDENCE/job-after-outage.json"; echo
job_is "$J4" completed || fail "job queued during the outage did not complete"
wait_for 90 "VPS online again" vps_online

# ------------------------------------------------------------------ evidence + integrity
step "Health check script on the VPS, final database integrity"
bash "$ROOT/vps/scripts/health-check.sh" | tee "$EVIDENCE/vps-health-check.txt"
(cd "$ROOT/web" && $CLI integrity) > "$EVIDENCE/db-integrity.json"
[ "$(jget ok < "$EVIDENCE/db-integrity.json")" = true ] || fail "database integrity"
(cd "$ROOT/web" && php -r 'require "app/bootstrap.php"; use App\Core\DB;
  echo json_encode(["jobs" => DB::all("SELECT j.id, j.status, j.source_type, j.attempts, j.processed_records, j.total_records, b.workflow, b.http_status FROM extraction_jobs j JOIN browser_jobs b ON b.job_id = j.id ORDER BY j.id"),
    "business_records_from_vps" => (int)DB::scalar("SELECT COUNT(*) FROM business_records WHERE source_type = \"VPS_BROWSER\""),
    "screenshots" => (int)DB::scalar("SELECT COUNT(*) FROM browser_screenshots")], JSON_PRETTY_PRINT);') | tee "$EVIDENCE/summary.json"
[ "$(jget business_records_from_vps < "$EVIDENCE/summary.json")" = 0 ] || fail "browser jobs must not create business records"
cp /var/log/akdh-vps/*.log /var/log/akdh-vps-system/*.log "$EVIDENCE/" 2>/dev/null || true

step "Signed automatic worker update: forged requests rejected, genuine signed release installed"
OLD_VER="$(cd "$ROOT/web" && $CLI vps-device ci-vps | jget agent_version)"
NEW_VER="$(python3 -c 'import sys; v = [int(x) for x in sys.argv[1].split(".")]; v[2] += 1; print(".".join(map(str, v)))' "$OLD_VER")"
REL="$(mktemp -d)"; cp -a "$ROOT/vps" "$REL/src"; rm -rf "$REL/src/.venv"
sed -i "s/^__version__ = \".*\"/__version__ = \"$NEW_VER\"/" "$REL/src/akdh_vps/__init__.py"
mkdir -p "$REL/dist"
php "$ROOT/web/bin/make-vps-worker-release.php" --key="$KEYDIR/release.key" --src="$REL/src" --out="$REL/dist" > "$REL/release.json"
SHA="$(jget sha256 < "$REL/release.json")"; SIG="$(jget signature < "$REL/release.json")"
( cd "$REL/dist" && exec python3 -m http.server 8100 --bind 127.0.0.1 ) > "$EVIDENCE/release-server.log" 2>&1 &
RELSRV=$!
URL="http://127.0.0.1:8100/akdh-vps-worker-$NEW_VER.zip"
wait_for 15 "release server" curl -sf -o /dev/null "$URL"
# 1) a compromised worker writes a request with a forged signature -> root helper refuses it
FORGED="$(php -r 'echo base64_encode(sodium_crypto_sign_detached("akdh-vps-worker\n$argv[1]\n$argv[2]", sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));' "$NEW_VER" "$SHA")"
rm -f /var/lib/akdh-vps/update-worker.result
runuser -u akdhvps -- python3 -c 'import json, sys; json.dump({"version": sys.argv[1], "download_url": sys.argv[2], "sha256": sys.argv[3], "signature": sys.argv[4]}, open("/var/lib/akdh-vps/update-worker.request", "w"))' "$NEW_VER" "$URL" "$SHA" "$FORGED"
# (the root cron/systemd watcher may consume the request first; either way the result must be a rejection)
bash /opt/akdh-vps/scripts/update-worker.sh --from-request > "$EVIDENCE/update-forged.log" 2>&1 || true
forged_result() { [ -s /var/lib/akdh-vps/update-worker.result ]; }
wait_for 90 "forged request processed" forged_result
[ "$(jget ok < /var/lib/akdh-vps/update-worker.result)" = false ] || fail "forged signature was accepted"
cat /var/log/akdh-vps-system/worker-update.log >> "$EVIDENCE/update-forged.log" 2>/dev/null || true
journalctl -u akdh-vps-worker-update --no-pager >> "$EVIDENCE/update-forged.log" 2>/dev/null || true
grep -q "signature verification FAILED" "$EVIDENCE/update-forged.log" || fail "forged update not rejected by the signature check"
[ "$(cat /opt/akdh-vps/VERSION)" = "$OLD_VER" ] || fail "forged update changed the installed version"
cat /var/lib/akdh-vps/update-worker.result | tee "$EVIDENCE/update-forged-result.json"; echo
# 2) the website refuses to publish a release whose signature does not verify
BAD="$(cd "$ROOT/web" && $CLI vps-publish-release "$NEW_VER" "$URL" "$SHA" "$FORGED" | jget error)"
[ "$BAD" = bad_signature ] || fail "website accepted a forged worker release ($BAD)"
# 3) genuine signed release -> advertised in heartbeat config -> worker requests it -> root helper
#    verifies sha256 + Ed25519 -> installs -> worker restarts and reports the new version
(cd "$ROOT/web" && $CLI vps-publish-release "$NEW_VER" "$URL" "$SHA" "$SIG") | tee "$EVIDENCE/worker-release.json"; echo
on_new_version() { [ "$(cd "$ROOT/web" && $CLI vps-device ci-vps | jget agent_version)" = "$NEW_VER" ] && [ "$(cd "$ROOT/web" && $CLI vps-device ci-vps | jget status)" = online ]; }
wait_for 240 "worker reports $NEW_VER" on_new_version
cat /var/lib/akdh-vps/update-worker.result | tee "$EVIDENCE/update-result.json"; echo
cp /var/log/akdh-vps-system/worker-update.log "$EVIDENCE/" 2>/dev/null || journalctl -u akdh-vps-worker-update --no-pager > "$EVIDENCE/worker-update.log" 2>/dev/null || true
J5="$(cd "$ROOT/web" && $CLI vps-job page_check "http://127.0.0.1:$PAGES/index.html" | jget id)"
wait_for 120 "job on the updated worker" job_done "$J5"
job_is "$J5" completed || fail "updated worker did not complete a job"
echo "worker updated $OLD_VER -> $NEW_VER via signed release and processed job $J5"
kill $RELSRV 2>/dev/null || true; rm -rf "$REL"

step "Revocation: the website revokes the VPS; the worker stops using its credentials"
(cd "$ROOT/web" && php -r 'require "app/bootstrap.php"; App\Services\DeviceService::revoke((int)App\Core\DB::scalar("SELECT id FROM desktop_devices WHERE name = \"ci-vps\""));')
cred_gone() { [ ! -s /etc/akdh-vps/credentials.json ] || ! grep -q access_token /etc/akdh-vps/credentials.json; }
wait_for 120 "worker dropped revoked credentials" cred_gone
echo "credentials wiped after revocation"
rm -f "$JAR"; rm -rf "$KEYDIR"
echo
echo "VPS Remote Browser real end-to-end: PASSED"
