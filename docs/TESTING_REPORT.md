# Testing Report — AK DataHub

Generated from real runs on 2026-11-30 · PHP 8.3.6 · 10.11.14-MariaDB-0ubuntu0.24.04.1 · Python 3.13 / PySide6.

Every result below comes from an actual test run in the development environment. Nothing is marked passed without being run.

## Summary

| Suite | Command | Result |
|---|---|---|
| Web platform (unit, service, HTTP security, agent protocol, update/rollback, performance) | `php web/tests/run.php` | **70/70 passed** |
| Desktop agent (signing, processing, API client, worker, heartbeat, updater, headless E2E, UI smoke) | `python -m pytest -q desktop` | **208/208 passed** |
| Real cross-stack E2E: Python agent ↔ PHP server | `python -m akdatahub_agent --pair … --headless` against `php -S` | **passed**: paired, signed heartbeats, claimed 2 jobs, processed 151 records (3 invalid rows reported failed, 9 duplicates flagged), jobs completed |
| Browser installer wizard on an empty database | scripted HTTP run of `/install` steps 1–6 | **passed**: installed, verified, locked (`/install` → 404), admin login OK |
| Browser UI (Playwright/Chromium) | 18 pages incl. dark mode + 390 px mobile | **0 console/CSP errors**; mobile overflow on the data page found and fixed |

## Web platform test cases

### Unit: record processing rules

| Test | Result | ms |
|---|---|---|
| names/cities are trimmed and Title Cased; CCTV kept upper case | PASS | 1 |
| phone normalisation to +91 XXXXX XXXXX | PASS | 0 |
| website normalisation adds https and lowercases host; rejects javascript: | PASS | 0 |
| rating clamped 0–5 (1 dp), reviews int ≥ 0, coordinates range-checked | PASS | 0 |
| missing name fails; data_type is always the enforced value | PASS | 0 |
| duplicate hash ignores case/punctuation and phone formatting | PASS | 0 |

### Unit: validation, crypto, output encoding

| Test | Result | ms |
|---|---|---|
| validator rules | PASS | 1 |
| secret encryption round-trip, unique nonces, tamper detection | PASS | 0 |
| file encryption (backups) round-trip and truncation detection | PASS | 6 |
| e() escapes HTML; Markdown renderer escapes raw HTML and unsafe links | PASS | 1 |
| XLSX writer creates a valid workbook and neutralises formula injection | PASS | 1 |

### Mock Data Engine

| Test | Result | ms |
|---|---|---|
| installer generated ≥ 500 DEMO source records covering all 20 categories and 25 cities | PASS | 1 |
| generated data is clearly fictional (555xx phones, example.com websites) | PASS | 1 |
| CSV and JSON import | PASS | 4 |

### Extraction engine

| Test | Result | ms |
|---|---|---|
| create job stages matching records (Hotels in Dwarka) | PASS | 10 |
| identical active job is rejected (duplicate prevention) | PASS | 1 |
| live mode refused without Google Places key | PASS | 1 |
| keyword, multiple locations, radius and limit filters | PASS | 12 |
| server worker processes job; progress reflects items; DEMO enforced | PASS | 99 |
| pause → lease returns paused; resume; cancel; retry | PASS | 43 |
| stale agent job is released back to the queue | PASS | 16 |

### Queue

| Test | Result | ms |
|---|---|---|
| unique key prevents duplicates; failures retry with backoff then fail | PASS | 8 |

### Exports

| Test | Result | ms |
|---|---|---|
| CSV / XLSX / JSON exports contain the right rows | PASS | 27 |
| download token: valid, wrong token, other user, expired | PASS | 6 |
| large exports are queued for the background worker | PASS | 15 |
| exported CSV neutralises formula injection | PASS | 13 |

### HTTP: authentication & sessions

| Test | Result | ms |
|---|---|---|
| landing, health and login pages render; installer locked (404) | PASS | 12 |
| security headers present (CSP, nosniff, frame options); session cookie HttpOnly + SameSite | PASS | 13 |
| unauthenticated access redirects to login; API returns 401 | PASS | 4 |
| login with wrong password fails; correct password succeeds; logout ends session | PASS | 186 |
| account locks after 5 failed logins | PASS | 509 |

### HTTP: CSRF, XSS, SQL injection

| Test | Result | ms |
|---|---|---|
| POST without CSRF token is rejected (419) | PASS | 5 |
| stored XSS payload in category name is HTML-escaped on render | PASS | 22 |
| reflected XSS in search parameter is escaped | PASS | 7 |
| SQL injection attempts in filters and sort are neutralised | PASS | 19 |
| internal errors are not exposed | PASS | 4 |

### HTTP: RBAC & permission escalation

| Test | Result | ms |
|---|---|---|
| viewer can read dashboard and data | PASS | 20 |
| viewer is forbidden from admin pages and write actions | PASS | 49 |
| viewer cannot escalate by assigning themselves roles | PASS | 9 |
| admin (non-super) cannot grant super_admin | PASS | 160 |

### HTTP: REST API (bearer tokens)

| Test | Result | ms |
|---|---|---|
| POST /auth/login → bearer token; create & read job; refresh rotation; logout revokes | PASS | 144 |
| validation errors return 422 JSON with field details | PASS | 90 |
| API login is rate limited | PASS | 545 |

### Desktop agent: pairing & request security

| Test | Result | ms |
|---|---|---|
| pair with one-time code; code cannot be reused; expired code refused | PASS | 26 |
| secrets are stored hashed/encrypted, never in plain text | PASS | 1 |
| signed heartbeat accepted; device online with telemetry | PASS | 8 |
| replayed nonce, bad signature, clock skew, missing/forged token are rejected | PASS | 15 |
| token rotation: expired access → refresh; old refresh reuse revokes everything | PASS | 25 |
| commands are delivered on heartbeat and acknowledged | PASS | 26 |

### Desktop agent: job processing

| Test | Result | ms |
|---|---|---|
| agent claims an assigned job, processes all batches, completes; results visible on website | PASS | 111 |
| agent cannot upgrade DEMO to LIVE, inject foreign items, or touch another device's job | PASS | 85 |
| pause and cancel are honoured by the batch endpoint | PASS | 62 |
| agent-reported failure marks the job failed and retry re-queues it | PASS | 71 |
| revoked device gets 403 device_revoked and its job is released | PASS | 33 |
| device listing API never leaks signing secrets or fingerprints | PASS | 12 |
| agent update channel returns signed release metadata | PASS | 10 |

### Backup manager

| Test | Result | ms |
|---|---|---|
| full encrypted backup and database restore | PASS | 436 |

### GitHub auto-update (signed releases)

| Test | Result | ms |
|---|---|---|
| successful update: verify, backup, apply, migrate, health check; protected files preserved | PASS | 352 |
| invalid signature is refused before anything is touched | PASS | 138 |
| tampered archive (checksum mismatch) is refused | PASS | 137 |
| signed release that tries to overwrite config.php or leave the allowlist is refused | PASS | 576 |
| failed health check triggers automatic rollback of files and database | PASS | 640 |
| update refuses releases without a configured public key | PASS | 124 |
| GitHub token is encrypted at rest and never rendered | PASS | 12 |

### Performance & concurrency

| Test | Result | ms |
|---|---|---|
| generate 10,000 additional mock records in < 15 s | PASS | 510 |
| 5 concurrent desktop agents process 5 jobs with no record processed twice | PASS | 3529 |
| large-dataset pagination & filtering stays fast (< 300 ms per query) | PASS | 19 |
| Data Management page (last page of results) renders in < 1.5 s | PASS | 15 |
| server worker throughput: 2,000-record job | PASS | 2985 |
| dashboard stats API responds in < 500 ms with large data | PASS | 27 |

## Performance measurements (same run)

| Scenario | Measured |
|---|---|
| Generate 10,000 mock records | ~0.5–0.8 s |
| 5 concurrent agent processes × 5 jobs (1,500 records) | 3.4–5.1 s (295–445 records/s); no source record processed twice |
| Server worker, 2,000-record job | 2.7–3.5 s (580–750 records/s) |
| Filtered/sorted pagination queries on business_records | < 300 ms each (asserted) |
| Data Management page 50 at 100 rows/page | < 1.5 s (asserted; measured ~22 ms) |
| Dashboard stats API with large data | < 500 ms (asserted; measured ~30–40 ms) |

## Defects found by testing and fixed

1. **Refresh-token reuse detection was rolled back.** The revocation ran inside the same DB transaction as the exception it raised, so the rollback undid it. Fixed in `DeviceService::refresh`: revocation now happens after the transaction. Covered by the token rotation test.
2. **XLSX formula prefix was escaped** to `&apos;`. Switched to `ENT_NOQUOTES`; covered by a unit test.
3. **Database restore left tables created by a failed migration**, so the migration could not be re-applied after rollback. `DbDumper::restore` now drops tables that are absent from the dump; covered by the rollback test.
4. **Mobile overflow** in the Data Management toolbar. Fixed (wrapping card headers).
5. **Pairing/refresh error codes** used by the agent UI did not match the server's codes (`invalid_code`, `code_expired`). Mapping added.

## Not tested (blocked in this environment)

- **Windows installation, EXE launch, Windows Credential Manager, the HKCU Run key and the Inno Setup uninstaller.** There is no Windows machine here. The PyInstaller specs were built on Linux and the frozen binaries started. The Windows build runs in `desktop-build.yml`.
- **Desktop auto-update on Windows.** The signature/SHA verification and the updater's backup, rollback and history logic are unit-tested on Linux. The silent Inno Setup run was not executed.
- **Live GitHub release round-trip.** Updates are verified with locally built, signed release packages (`LocalReleaseSource`), using the same verification path as GitHub. Downloading through the GitHub API needs a published release and the `AKDH_RELEASE_KEY` secret.
- **Google Places Live Mode.** There is no API key, by design.
- **Production hosting (Apache on datahub.akdwk.in).** Tests ran on PHP's built-in server with MariaDB 10.11.
