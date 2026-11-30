# Deployment Guide

## Requirements
PHP 8.2+ with `pdo_mysql, mbstring, json, sodium, openssl, curl, zip, fileinfo, ctype`; MySQL 8.0+ or MariaDB 10.6+; Apache with `mod_rewrite` (or Nginx); HTTPS certificate; ~500 MB disk.

## 1. Upload
Upload the contents of `web/` to the server, e.g. `/home/akdwk/datahub/`. Point the domain's document root (`datahub.akdwk.in`) at **`/home/akdwk/datahub/public`**. If the host cannot change the document root, upload into the docroot itself — the bundled root `.htaccess` routes everything into `public/` and blocks `app/`, `config/`, `storage/`.

Make `config/` and `storage/` writable by PHP (`chmod -R 775 storage config`).

## 2. Install
Create an empty database + user in the hosting panel, then open **`https://datahub.akdwk.in/install`** and follow the 6 steps (requirements → database → admin → application → install → finished). No SQL import or config editing is needed. The installer then locks itself permanently (`storage/installed.lock`). Headless alternative:

```bash
php bin/install.php --db-name=akdatahub --db-user=akdatahub --db-pass='…' \
  --admin-email=admin@akdwk.in --admin-password='…' --url=https://datahub.akdwk.in --demo=2500
```

## 3. Background worker
Shared hosting (cron, every minute):
```
* * * * * /usr/bin/php /home/akdwk/datahub/bin/worker.php --once --max-time=55 --quiet
```
VPS (systemd):
```ini
[Unit]
Description=AK DataHub worker
After=network.target mysql.service
[Service]
User=www-data
ExecStart=/usr/bin/php /var/www/datahub/bin/worker.php --quiet
Restart=always
RestartSec=3
[Install]
WantedBy=multi-user.target
```
The worker processes exports, server-side jobs, staging for remote providers and scheduled maintenance (device offline sweep, stale job release, export cleanup, telemetry pruning, optional daily backup). After an update it exits so systemd/cron restarts it with new code.

## 4. Nginx (alternative to Apache)
```nginx
root /var/www/datahub/public;
location / { try_files $uri /index.php$is_args$args; }
location ~ \.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/index.php; fastcgi_pass unix:/run/php/php8.2-fpm.sock; fastcgi_read_timeout 120; }
location ~ /\. { deny all; }
```
For Server-Sent Events add `fastcgi_buffering off;` for `/api/v1/stream/`.

## 5. Desktop agents
Build with GitHub Actions (`.github/workflows/desktop-build.yml`, Windows runner) or locally with `desktop/build/build.ps1`. Distribute `AKDataHubAgentSetup-x.y.z.exe`; pair each PC from **Desktop Agents**.

## 6. Post-deploy checklist
- `https://datahub.akdwk.in/health` returns `{"status":"ok"}`
- `/install` returns 404
- System Logs → Workers shows a running worker
- Update Manager: set the release public key and GitHub repo/token
- Back up `config/config.php` securely

## Local development
```bash
cd web && php bin/install.php --db-name=akdatahub_dev --db-user=root --admin-email=dev@example.com --admin-password=DevPass12345 --url=http://127.0.0.1:8080 --demo=2500
PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8080 -t public public/index.php
php bin/worker.php
```
Tests: `AKDH_TEST_DB=akdh_test AKDH_TEST_DB_USER=root AKDH_TEST_DB_PASS=… php tests/run.php`.

## 7. Production deployment package
The **Production verification** workflow (`.github/workflows/verification.yml`) builds the `akdatahub-deployment-package` artifact:

| File | Purpose |
|---|---|
| `akdatahub-web-<v>-deploy.zip` | first-install website package (app + `public/` + installer + `storage/` skeleton + deny rules) |
| `akdatahub-web-<v>.zip`, `SHA256SUMS`, `SHA256SUMS.sig` | signed update package (only when `AKDH_RELEASE_KEY` is set) |
| `akdatahub-schema-<v>.sql` | structure-only SQL for hosts where the web installer cannot run (the installer remains the recommended path) |
| `docs/`, `README.md` | documentation |
| `SHA256SUMS-package` | checksums for the files above |

The Windows installer comes from the **Desktop Agent Build** workflow (artifact `akdatahub-agent-installer`).

## 8. Release signing keys (one time, on your own computer)
```bash
gh auth login
tools/setup-signing-keys.sh            # generates keys in ~/.akdatahub-keys, sets AKDH_RELEASE_KEY + AGENT_SIGNING_KEY
git add web/database/seeds/release_signing_public_key.txt && git commit -m "Add release signing public key" && git push
```
The website trusts the committed public key automatically (installer / `bin/migrate.php`). Back up `~/.akdatahub-keys` offline. Private keys never enter the repository or the website.

## 9. Production health check
Run from any machine after deployment (exit code 0 = all critical checks passed):
```bash
php web/bin/healthcheck.php https://datahub.akdwk.in
```
It checks `/health`, installer lock, HTTPS redirect, HSTS, TLS expiry, CSP and security headers, cookie flags, that private paths are not reachable, and that the API and device endpoints reject unauthenticated requests.

## 10. Verified on Apache
The deployment ZIP was installed under Apache 2.4 + mod_php 8.3 in both layouts (document root = `public/`, and document root = project root with the bundled `.htaccess`) and over HTTPS. The health check passed 23/23 and a real desktop agent paired and processed a job over TLS — see `docs/evidence/apache-staging/`.
