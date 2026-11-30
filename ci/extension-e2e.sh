#!/usr/bin/env bash
# AK DataHub — Chrome extension end-to-end verification against the REAL website backend
# (PHP + MySQL + background worker) in real Chromium. Linux and Windows (Git Bash) runners.
#   env: DB_PASS (MySQL root password), EVIDENCE (output dir)
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
# on Windows (Git Bash) give native tools a D:/… style path instead of /d/…
NATIVE_ROOT="$(cygpath -m "$ROOT" 2>/dev/null || echo "$ROOT")"
EVIDENCE="${EVIDENCE:-$ROOT/evidence-extension}"; mkdir -p "$EVIDENCE"
PORT=8097
cd "$ROOT/web"
mysql -h127.0.0.1 -u"${DB_USER:-root}" -p"$DB_PASS" --protocol=TCP -e "CREATE DATABASE IF NOT EXISTS akdh_ext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
rm -f config/config.php storage/installed.lock
php bin/install.php --db-host=127.0.0.1 --db-name=akdh_ext --db-user="${DB_USER:-root}" --db-pass="$DB_PASS" \
  --admin-email=ext-ci@example.com --admin-password=ExtCiPass12345 --url=http://127.0.0.1:$PORT --demo=5000 > "$EVIDENCE/install.log"
php -r 'require "app/bootstrap.php"; App\Core\Settings::set("jobs.batch_size", "1");'
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:$PORT -t public public/index.php > "$EVIDENCE/php-server.log" 2>&1 &
SERVER=$!
( while true; do php bin/worker.php --once --max-time=1 --quiet || true; sleep 3; done ) > "$EVIDENCE/worker.log" 2>&1 &
WORKER=$!
trap 'kill $SERVER $WORKER 2>/dev/null || true' EXIT
for i in $(seq 1 30); do curl -sf http://127.0.0.1:$PORT/health > /dev/null && break; sleep 1; done
curl -s http://127.0.0.1:$PORT/health | tee "$EVIDENCE/health.json"; echo

cd "$ROOT/extension"
AKDH_SERVER=http://127.0.0.1:$PORT AKDH_EMAIL=ext-ci@example.com AKDH_PASSWORD=ExtCiPass12345 EVIDENCE="$EVIDENCE" \
AKDH_CLI="php $NATIVE_ROOT/ci/akdh-cli.php" AKDH_LIMIT1=20 AKDH_LIMIT2=500 AKDH_APP_ROOT="$ROOT/web" \
  node tests/e2e/run-real.mjs 2>&1 | tee "$EVIDENCE/e2e-real.log"

# central-database assertions after the browser journey
cd "$ROOT/web"
php "$ROOT/ci/akdh-cli.php" integrity > "$EVIDENCE/db-integrity.json"
php -r 'require "app/bootstrap.php"; use App\Core\DB;
  $r = ["extension_jobs" => DB::all("SELECT j.uuid, j.status, j.source_type, j.provider, j.total_records, j.processed_records FROM extraction_jobs j JOIN chrome_extension_jobs x ON x.job_id = j.id ORDER BY j.id"),
        "records_by_source" => DB::all("SELECT source_type, data_type, COUNT(*) c FROM business_records GROUP BY source_type, data_type"),
        "devices" => DB::all("SELECT name, browser, browser_version, os, extension_version, status FROM chrome_extension_devices"),
        "live_records" => (int)DB::scalar("SELECT COUNT(*) FROM business_records WHERE data_type = \"LIVE\"")];
  $ok = count($r["extension_jobs"]) >= 2 && $r["extension_jobs"][0]["status"] === "completed" && $r["extension_jobs"][0]["source_type"] === "CHROME_EXTENSION"
     && $r["live_records"] === 0 && json_decode(file_get_contents($argv[1]), true)["ok"] === true;
  $r["ok"] = $ok; echo json_encode($r, JSON_PRETTY_PRINT); exit($ok ? 0 : 1);' "$EVIDENCE/db-integrity.json" | tee "$EVIDENCE/db-assertions.json"
echo "Chrome extension real-backend E2E: PASSED"
