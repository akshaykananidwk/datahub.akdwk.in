# Auto Update (GitHub)

## One-time setup
1. Generate a signing keypair (keep the secret key offline / as a CI secret):
   `php bin/make-release.php --keygen --out=keys/`
2. Add the secret key (contents of `release.key`) to the repository secret **`AKDH_RELEASE_KEY`**.
3. In **Update Manager** set repository URL/owner/name/branch, an optional GitHub token (required for private repositories; stored encrypted, never displayed) and the **public key**.

## Publishing a release
1. Bump `web/VERSION` (e.g. `1.1.0`), add migrations as `database/migrations/NNNN_name.php`.
2. Tag and push: `git tag web-v1.1.0 && git push origin web-v1.1.0`.
3. `.github/workflows/web-release.yml` builds `akdatahub-web-1.1.0.zip` (allowlisted paths only), `SHA256SUMS` and the Ed25519 signature `SHA256SUMS.sig`, and attaches them to the GitHub release.

## Check for update
Shows installed vs latest version, commit, commit message/date, release notes, changed files (GitHub compare) and availability. Only releases carrying all three signed assets count as available.

## Update now — exact sequence
1. Verify admin permission (`updates.manage`) and take an exclusive update lock.
2. Download release assets.
3. Verify the Ed25519 signature of `SHA256SUMS` and the archive SHA-256.
4. Validate the archive: safe paths, allowlist only, no protected files, `VERSION` present, core files present, version newer than installed.
5. Enable maintenance mode (non-admin visitors get a 503 page; agents back off).
6. Full backup (files + database).
7. Apply files atomically per file; protected files are skipped: `.env`, `config/config.php`, `storage/`, `uploads/`, server config files.
8. Apply versioned database migrations.
9. Clear OPcache and caches; signal workers to restart.
10. Health checks: database, schema, VERSION, core files, config preserved, no pending migrations, storage writable, PHP syntax.
11. Mark success, disable maintenance mode, notify admins.

On any failure after files were applied, the updater **rolls back automatically**: restores files (and the database when migrations ran), clears caches, restarts workers, re-runs health checks and records the rollback details. Every step is visible in **Update history**.

## Offline updates
Upload the same three files under *Manual signed package* — verification is identical.

## Desktop agent updates
Agents poll `/agent/updates/latest`. Publish a release in **Desktop Agents → Agent releases** with the installer URL, SHA-256 and Ed25519 signature produced by `desktop/tools/sign_release.py`. The separate updater executable verifies both, backs up the install, runs the installer silently, and rolls back on failure. A running EXE is never replaced in place.
