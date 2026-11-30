# Chrome Extension Testing Report — AK DataHub Extension 1.0.0 / Website 1.1.0

Date 2026-11-30. Every result below comes from an actual run. Evidence lives in `docs/evidence/chrome-extension/`.

## GitHub Actions runs (final)

| Workflow | Run | Result |
|---|---|---|
| Chrome Extension: unit, policy and reproducible build, mock E2E, real-backend E2E on **Linux** and **Windows** | [46477446872](https://github.com/akshaykananidwk/datahub.akdwk.in/actions/runs/46477446872) | ✅ all 3 jobs |
| Web platform CI, PHP 8.2 / 8.3 / 8.4 / 8.5 × 2 (96 tests) | [46476949298](https://github.com/akshaykananidwk/datahub.akdwk.in/actions/runs/46476949298) | ✅ 8/8 jobs |
| Production verification on 1.1.0 (Windows desktop E2E, real GitHub Releases update and rollback, deployment package) | [46475721827](https://github.com/akshaykananidwk/datahub.akdwk.in/actions/runs/46475721827) | ✅ 3/3 jobs |

## Automated suites

| Suite | Count | Result |
|---|---|---|
| Extension unit tests (`node --test`): Maps URL parser incl. hostile hosts, version compare, API client (login, single-flight refresh, rotation, `token_expired`, `invalid_token`, revoked, 426, 429, 503, offline/timeout), log sanitising, manifest/permission policy, build contents | 69 | ✅ 69/69 |
| Backend extension tests (`web/tests/07_ExtensionApiTest.php`) | 21 | ✅ |
| All website tests (original 71 + extension 21 + PHP 8.5 forward-compatibility 2 + manual-upgrade path 2) | 96 | ✅ 96/96 (PHP 8.2–8.5) |
| Desktop agent tests (original 208 + UI clipping regression 1) | 209 | ✅ 209/209 |

## Requirement coverage

| Requirement | Verified by |
|---|---|
| Extension installation (load unpacked, MV3) | Playwright loads the built package in Chromium (Linux, Windows), extension service worker starts |
| Login / logout | real E2E Linux + Windows + local; `07` login/logout tests |
| Token refresh | unit tests (single-flight); mock E2E "expired access token refreshed"; `07` rotation + reuse detection |
| Device registration / revocation | `07` (revoke → 403 `extension_revoked`, re-login refused, restore); mock E2E "Access revoked"; admin page revoke form test |
| Website connection / recovery | real E2E connected; mock E2E network outage → Offline → alarm retry restores Connected; 503 maintenance shown and recovered |
| Search context detection | unit parser tests; E2E detects keyword "hotels", location "dwarka", coordinates and zoom from a stubbed Maps URL (no real Google request) |
| Job creation / status / pause / resume / stop | real E2E (Linux, Windows): job 1 → 100 % completed; job 2 paused, resumed, cancelled; DB assertions |
| Central job engine and three sources | DB: extension jobs `source_type = CHROME_EXTENSION` alongside `WEB` and `DESKTOP`; Data Management and History source filters (`07`) |
| Duplicate prevention | `07`: identical active job → 409 across sources; Google Place ID de-dup (same ID flagged, different ID not) |
| DEMO never shown as real | DB `live_records = 0`; popup and job labelled DEMO with "simulated … not real Google data" banner |
| Permissions | policy test: exactly `storage`, `activeTab`, `alarms` + datahub host; optional custom-server hosts only |
| Extension update | `07` + mock E2E: update available (latest > installed), 426 below minimum, release notes |
| Reproducible package | CI: freshly built ZIP sha256 == ZIP shipped on the website (`936b1463…db127`) |
| Testing Mode without API keys | every test above runs without any Google credential |
| Manual upgrade of existing site (1.0.0 → 1.1.0) | rehearsal: files extracted over a 1.0.0 install → admin redirected → "Run database migrations" (backup first) → data intact; `08_UpgradePathTest` |

## Browser / OS compatibility (honest scope)

| Environment | Browser | Result |
|---|---|---|
| GitHub Actions `windows-latest` = **Windows Server 2025** build 26100 (same core as Windows 11 24H2) | Chromium 153 (Playwright) | ✅ full real-backend journey |
| GitHub Actions `ubuntu-latest` | Chromium (Playwright) | ✅ full real-backend journey |
| This build container (Linux) | Chromium 158 | ✅ real backend + mock backend |
| **Google Chrome on a real Windows 11 desktop** (owner's PC, production site datahub.akdwk.in) | Chrome stable, extension 1.0.0 | ✅ **Verified by the owner on 2026-12-01:** job #6 "hotel in dwarka" created from the extension (source "Chrome Extension · Chrome on Windows 11 (v1.0.0)"), processed by the production server worker 23/23, 0 failed, labelled DEMO; duplicates correctly flagged against earlier jobs |
| Google Chrome on real Windows 10 | Chrome stable | ⏳ not yet tested — same checklist below |

### Manual checklist for real Windows 10 / 11 PCs (≈10 minutes each)
1. Download the ZIP from `/extension`, check the SHA-256, extract, open `chrome://extensions` → Developer mode → Load unpacked.
2. Pin the icon; open a Google Maps search ("hotels in Dwarka"); click the icon → sign in.
3. Confirm keyword/location/category → Start Extraction → the progress reaches 100 % and the job shows in Data Management with source "Chrome Extension" and a DEMO badge.
4. Start a large job → Pause → Resume → Stop.
5. On the website, revoke the installation → the popup shows "Access revoked".
6. Raise the minimum version above 1.0.0 → the popup shows "Update required"; set it back.
7. Remove the extension → `chrome://extensions` shows it gone.

## Defects found during this work and fixed
1. Revoked installations got the generic `invalid_token` instead of `extension_revoked` (the check order is now device first) — `07`.
2. The extension login limit (10 / 5 min per IP) was too strict for offices sharing one IP; it is now 30, and the account lockout still applies.
3. **Production incident 8ecec1a3ea06:** PHP 8.5 deprecates `curl_close()`, and the error handler turned the deprecation notice into a 500. The calls are removed, deprecations are logged instead of thrown, a guard test was added, and PHP 8.4/8.5 are in CI.
4. Windows-only harness issues: a dynamic `import()` needs a `file://` URL, and Git Bash paths are converted for `php.exe`.
5. A second E2E job could finish before "Stop" was clicked; the test now uses a broad search so a running job is stopped.
