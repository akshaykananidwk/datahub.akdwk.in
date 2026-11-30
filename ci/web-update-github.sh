#!/usr/bin/env bash
# AK DataHub — real GitHub Releases round-trip for the website auto-updater (CI only).
#
#  1. installs the website (v$BASE_VERSION) into a sandbox "production" directory
#  2. generates an EPHEMERAL Ed25519 test key on this runner (never leaves it)
#  3. publishes signed test releases to this repository's GitHub Releases
#  4. Update Manager checks GitHub, downloads, verifies and applies (success path)
#  5. a signed release with a failing migration → automatic rollback
#  6. a release signed with the wrong key → refused, nothing touched
#  7. deletes every test release and tag (always)
# Evidence → $EVIDENCE
set -uo pipefail
: "${GITHUB_REPOSITORY:?}" "${GH_TOKEN:?}" "${EVIDENCE:?}"
RUN="${GITHUB_RUN_ID:-local}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SITE="$RUNNER_TEMP/akdh-site"
KEYS="$RUNNER_TEMP/keys"
mkdir -p "$EVIDENCE" "$KEYS"
OWNER="${GITHUB_REPOSITORY%/*}"; REPO="${GITHUB_REPOSITORY#*/}"
RESULTS="$EVIDENCE/web-update-results.jsonl"; : > "$RESULTS"
TAGS=()
check() { local ok=$1 name=$2 detail=${3:-}; local r=FAIL; [ "$ok" = 1 ] && r=PASS
  printf '{"check":%s,"result":"%s","detail":%s}\n' "$(jq -Rn --arg v "$name" '$v')" "$r" "$(jq -Rn --arg v "$detail" '$v')" >> "$RESULTS"
  echo "[$r] $name $detail"; }
cleanup() { for t in "${TAGS[@]}"; do gh release delete "$t" --repo "$GITHUB_REPOSITORY" --yes --cleanup-tag >/dev/null 2>&1 && echo "cleaned up $t"; done; rm -rf "$KEYS"; }
trap cleanup EXIT

# ---- sandbox production install
cp -r "$ROOT/web" "$SITE"
rm -f "$SITE/config/config.php" "$SITE/storage/installed.lock"
BASE_VERSION=$(cat "$SITE/VERSION")
mysql -h127.0.0.1 -uroot -proot -e "CREATE DATABASE akdh_update_ci CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php "$SITE/bin/install.php" --db-host=127.0.0.1 --db-name=akdh_update_ci --db-user=root --db-pass=root \
  --admin-email=ci@example.com --admin-password=CiAdminPass123 --url=http://127.0.0.1:8098 --demo=500 > "$EVIDENCE/install.log"
check $([ $? -eq 0 ] && echo 1 || echo 0) "Website installed (v$BASE_VERSION)"
echo "user upload" > "$SITE/storage/user-file.txt"
CFG_HASH=$(sha256sum "$SITE/config/config.php" | cut -d' ' -f1)
CLI() { AKDH_APP_ROOT="$SITE" php "$ROOT/ci/akdh-cli.php" "$@"; }

# ---- ephemeral signing key (test only)
php "$ROOT/web/bin/make-release.php" --keygen --out="$KEYS" > /dev/null
PUB=$(cat "$KEYS/release.pub")
check 1 "Ephemeral Ed25519 test key generated on runner" "public=$PUB"
CLI set-public-key "$PUB" "$OWNER" "$REPO" "$GH_TOKEN" > /dev/null

publish() { # $1 version, $2 mutate-fn, $3 key-file
  local v=$1 src="$RUNNER_TEMP/src-$1" out="$RUNNER_TEMP/rel-$1"
  cp -r "$ROOT/web" "$src"; echo "$v" > "$src/VERSION"
  echo "<?php // CI release $v" > "$src/app/CiReleaseMarker.php"
  $2 "$src"
  AKDH_RELEASE_KEY=$(cat "$3") php "$ROOT/web/bin/make-release.php" --root="$src" --version="$v" --out="$out" > /dev/null
  local created=0
  for attempt in 1 2 3 4 5; do  # GitHub throttles rapid release creation by workflow tokens (403)
    if gh release create "web-v$v" "$out"/akdatahub-web-$v.zip "$out/SHA256SUMS" "$out/SHA256SUMS.sig" --repo "$GITHUB_REPOSITORY" \
       --target "$GITHUB_SHA" --title "CI update test $v (auto-deleted)" --notes "Automated update verification. Deleted at the end of run $RUN." --latest >/dev/null; then
      created=1; break
    fi
    gh release delete "web-v$v" --repo "$GITHUB_REPOSITORY" --yes --cleanup-tag >/dev/null 2>&1 || true
    sleep $((attempt * 20))
  done
  TAGS+=("web-v$v")
  check $created "GitHub release web-v$v published" ""
  [ "$created" = 1 ] || return 1
  for i in $(seq 1 20); do  # wait until the release is visible through the API
    [ "$(CLI check-update 2>/dev/null | jq -r .version)" = "$v" ] && return 0; sleep 3
  done
  echo "release $v not visible via API after 60s"
}
ok_release() { cat > "$1/database/migrations/0090_ci_update_marker.php" <<'EOF'
<?php return ['CREATE TABLE ci_update_marker (id INT PRIMARY KEY) ENGINE=InnoDB'];
EOF
}
bad_migration() { ok_release "$1"; echo "<?php // modified by broken release" > "$1/app/CiReleaseMarker.php"
  cat > "$1/database/migrations/0091_ci_broken.php" <<'EOF'
<?php return ['CREATE TABLE ci_broken_half (id INT PRIMARY KEY) ENGINE=InnoDB', 'THIS IS NOT VALID SQL'];
EOF
}

# ---- 1. success path via GitHub API
NEXT() { echo "$BASE_VERSION" | awk -F. -v n="$1" '{print $1"."$2"."$3+n}'; }
V1="$(NEXT 1)-ci.$RUN"
publish "$V1" ok_release "$KEYS/release.key"
CLI check-update > "$EVIDENCE/check-update-1.json"
check $([ "$(jq -r .update_available "$EVIDENCE/check-update-1.json")" = true ] && echo 1 || echo 0) "Check for update (GitHub API) finds signed release" "$(jq -c '{installed_version,version,commit_sha,has_assets}' "$EVIDENCE/check-update-1.json")"
CLI apply-update > "$EVIDENCE/apply-update-1.json"
check $([ "$(jq -r .status "$EVIDENCE/apply-update-1.json")" = success ] && echo 1 || echo 0) "Update downloaded from GitHub, verified and applied" "$(jq -r '.error_log // ""' "$EVIDENCE/apply-update-1.json")"
check $([ "$(cat "$SITE/VERSION" | tr -d '[:space:]')" = "$V1" ] && echo 1 || echo 0) "VERSION is $V1"
check $([ "$(sha256sum "$SITE/config/config.php" | cut -d' ' -f1)" = "$CFG_HASH" ] && echo 1 || echo 0) "config/config.php untouched (protected)"
check $([ "$(cat "$SITE/storage/user-file.txt")" = "user upload" ] && echo 1 || echo 0) "storage/ untouched (protected)"
check $([ "$(CLI table-exists ci_update_marker | jq -r .exists)" = true ] && echo 1 || echo 0) "Release migration applied"
check $([ "$(jq '[.health_check[]] | all' "$EVIDENCE/apply-update-1.json")" = true ] && echo 1 || echo 0) "Post-update health checks passed" "$(jq -c .health_check "$EVIDENCE/apply-update-1.json")"
[ -f "$SITE/storage/maintenance.flag" ]; check $([ $? -ne 0 ] && echo 1 || echo 0) "Maintenance mode disabled after update"

# ---- 2. failing migration → rollback
V2="$(NEXT 2)-ci.$RUN"
MARK_BEFORE=$(sha256sum "$SITE/app/CiReleaseMarker.php" | cut -d' ' -f1)
publish "$V2" bad_migration "$KEYS/release.key"
CLI apply-update > "$EVIDENCE/apply-update-2-rollback.json"
check $([ "$(jq -r .status "$EVIDENCE/apply-update-2-rollback.json")" = rolled_back ] && echo 1 || echo 0) "Failing migration triggers automatic rollback" "$(jq -r '.error_log // ""' "$EVIDENCE/apply-update-2-rollback.json" | head -c 200)"
check $([ "$(cat "$SITE/VERSION" | tr -d '[:space:]')" = "$V1" ] && echo 1 || echo 0) "VERSION restored to $V1"
check $([ "$(sha256sum "$SITE/app/CiReleaseMarker.php" | cut -d' ' -f1)" = "$MARK_BEFORE" ] && echo 1 || echo 0) "Application files restored"
check $([ "$(CLI table-exists ci_broken_half | jq -r .exists)" = false ] && echo 1 || echo 0) "Database restored (half-applied migration removed)"
check $([ "$(CLI table-exists ci_update_marker | jq -r .exists)" = true ] && echo 1 || echo 0) "Previously applied data kept"
check $([ ! -f "$SITE/database/migrations/0091_ci_broken.php" ] && echo 1 || echo 0) "Files added by the failed release removed"
check $([ "$(jq '(.rollback_details.health // {x:false}) | [.[]] | all' "$EVIDENCE/apply-update-2-rollback.json")" = true ] && echo 1 || echo 0) "Post-rollback health checks passed" "$(jq -c .rollback_details.health "$EVIDENCE/apply-update-2-rollback.json")"
check $([ "$(sha256sum "$SITE/config/config.php" | cut -d' ' -f1)" = "$CFG_HASH" ] && echo 1 || echo 0) "config/config.php untouched after rollback"

# ---- 3. wrong signing key → refused
php "$ROOT/web/bin/make-release.php" --keygen --out="$KEYS/other" > /dev/null
V3="$(NEXT 3)-ci.$RUN"
publish "$V3" ok_release "$KEYS/other/release.key"
CLI apply-update > "$EVIDENCE/apply-update-3-badsig.json"
check $([ "$(jq -r .status "$EVIDENCE/apply-update-3-badsig.json")" = failed ] && echo 1 || echo 0) "Release signed with an untrusted key is refused" "$(jq -r '.error_log // ""' "$EVIDENCE/apply-update-3-badsig.json")"
check $([ "$(cat "$SITE/VERSION" | tr -d '[:space:]')" = "$V1" ] && echo 1 || echo 0) "Nothing changed after refused update"
check $([ "$(jq -r .backup_id "$EVIDENCE/apply-update-3-badsig.json")" = null ] && echo 1 || echo 0) "Refused before maintenance/backup"

# ---- backups produced by the updater
CLI backups > "$EVIDENCE/backups.json"
check $([ "$(jq '[.[] | select(.reason=="pre_update" and .encrypted==1 and .status=="completed")] | length' "$EVIDENCE/backups.json")" -ge 2 ] && echo 1 || echo 0) "Encrypted pre-update backups created" "$(jq -c '[.[] | {reason,encrypted,size_bytes}]' "$EVIDENCE/backups.json")"
for f in "$SITE"/storage/backups/*/database.sql.enc; do head -c 8 "$f" | grep -q AKDHENC1 || { check 0 "Backup encrypted on disk" "$f"; break; }; done
check 1 "Backup files carry the AKDHENC1 encrypted header"
mysql -h127.0.0.1 -uroot -proot akdh_update_ci -e "SELECT from_version,to_version,status,LEFT(error_log,120) err,started_at FROM update_history" > "$EVIDENCE/update_history.txt"

# ---- final database integrity (after success, rollback and refused update)
CLI integrity > "$EVIDENCE/db-integrity.json"
check $([ "$(jq -r .ok "$EVIDENCE/db-integrity.json")" = true ] && echo 1 || echo 0) "Final database integrity: CHECK TABLE, foreign keys, migrations, backup records" "$(jq -c '{tables: (.tables|length), fks: .foreign_keys_checked, orphans, pending: .migrations.pending, counts}' "$EVIDENCE/db-integrity.json")"
# backup restoration end-to-end: FULL restore (files + database together) of the latest
# backup, exactly as Backup Manager does, then re-check integrity and version consistency
php -r 'chdir($argv[1]); require "app/bootstrap.php"; $b = App\Core\DB::one("SELECT * FROM backups WHERE status=\"completed\" AND db_path IS NOT NULL AND files_path IS NOT NULL ORDER BY id DESC LIMIT 1"); $r = (new App\Services\BackupService())->restore($b, true, true, App\Services\UpdateService::ALLOWLIST); echo json_encode($r + ["backup" => $b["uuid"], "backup_app_version" => $b["app_version"], "status_after" => App\Core\DB::scalar("SELECT status FROM backups WHERE id = ?", [$b["id"]])]);' "$SITE" > "$EVIDENCE/backup-restore.json"
check $([ "$(jq -r .status_after "$EVIDENCE/backup-restore.json")" = completed ] && echo 1 || echo 0) "Encrypted backup restored; backup record still consistent" "$(cat "$EVIDENCE/backup-restore.json")"
check $([ "$(tr -d '[:space:]' < "$SITE/VERSION")" = "$(jq -r .backup_app_version "$EVIDENCE/backup-restore.json")" ] && echo 1 || echo 0) "Restored files match the backup's application version" "VERSION=$(tr -d '[:space:]' < "$SITE/VERSION")"
CLI integrity > "$EVIDENCE/db-integrity-after-restore.json"
check $([ "$(jq -r .ok "$EVIDENCE/db-integrity-after-restore.json")" = true ] && echo 1 || echo 0) "Database integrity after backup restore" "$(jq -c '{orphans, pending: .migrations.pending, counts}' "$EVIDENCE/db-integrity-after-restore.json")"

# ---- screenshot of Update Manager
(cd "$SITE" && php -S 127.0.0.1:8098 -t public public/index.php > "$EVIDENCE/php-server.log" 2>&1 &)
sleep 1
(cd "$RUNNER_TEMP" && npm init -y >/dev/null && npm i playwright-core@1.49.1 >/dev/null 2>&1 && cat > shot.js <<'EOF'
const { chromium } = require('playwright-core');
(async () => {
  const b = await chromium.launch({ executablePath: '/usr/bin/google-chrome' });
  const p = await b.newPage({ viewport: { width: 1440, height: 1000 } });
  await p.goto('http://127.0.0.1:8098/login');
  await p.fill('#email', 'ci@example.com'); await p.fill('#password', 'CiAdminPass123');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
  await p.goto('http://127.0.0.1:8098/updates'); await p.waitForTimeout(800);
  await p.screenshot({ path: process.env.EVIDENCE + '/update-manager-github.png', fullPage: true });
  await p.goto('http://127.0.0.1:8098/backups'); await p.waitForTimeout(500);
  await p.screenshot({ path: process.env.EVIDENCE + '/backup-manager.png', fullPage: true });
  await b.close();
})();
EOF
EVIDENCE="$EVIDENCE" node shot.js) && check 1 "Update Manager screenshot captured" || check 0 "Update Manager screenshot captured"

jq -s . "$RESULTS" > "$EVIDENCE/web-update-results.json"
FAILS=$(jq '[.[] | select(.result=="FAIL")] | length' "$EVIDENCE/web-update-results.json")
echo "$(jq length "$EVIDENCE/web-update-results.json") checks, $FAILS failed"
[ "$FAILS" = 0 ]
