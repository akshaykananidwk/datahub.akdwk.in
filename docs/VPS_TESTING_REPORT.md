# AK DataHub — VPS Remote Browser Testing Report

**Status: developed and verified end-to-end on real Ubuntu 24.04 machines (GitHub Actions runner and a development container). Not yet tested on the owner's own VPS. The website at datahub.akdwk.in and the owner's VPS have not been changed.**

| | |
|---|---|
| Commits | `5ebf39f` (worker), `403487e`, `983a036` (CI fix), website backend 1.2.0 |
| Branch | `claude/ak-datahub-platform-71zzq4` |
| Date | 2026-11-30 |

## 1. Automated test suites

| Suite | Result | Where |
|---|---|---|
| PHP (website), all suites incl. `09_VpsBrowserTest.php` (26 VPS tests) | **123/123 passed**, also under `open_basedir` | local; GitHub *Web platform CI* run 46507390410 (PHP 8.2–8.5) |
| VPS worker pytest (real Google Chrome 158, mock website, local pages) | **95/95 passed** as root locally; **93 passed + 2 root-only skipped** on CI | GitHub *VPS Remote Browser* run 46508284802 |
| shellcheck (all VPS scripts) | clean | run 46508284802 |
| Chrome extension, production verification (unchanged components) | passed | runs 46507390408, 46507390627 |

## 2. Real end-to-end (`ci/vps-e2e.sh`)

The website (real installer, MySQL, background worker) is driven against the VPS worker installed by the real `install-vps.sh`, with Google Chrome Stable running as the non-root user `akdhvps`.

| # | Step | GitHub Actions (Ubuntu 24.04, **systemd**) run 46508284802 | Container (Ubuntu 24.04, supervisor) |
|---|---|---|---|
| 1 | Website installed and started | ✅ | ✅ |
| 2 | Pairing code generated on the website; `install-vps.sh` installs **Google Chrome Stable 158.0.8127.88** from Google's signed apt repo, Python venv and Playwright 1.65.2, pairs, starts the service; installer health check | ✅ | ✅ |
| 3 | VPS online on the website with Chrome/Python/Playwright versions and CPU/RAM/disk | ✅ | ✅ |
| 4 | **Open URL** job submitted through the website form as admin; Chrome follows a redirect; HTTP 200, title "Test Page" | ✅ | ✅ |
| 5 | Job page shows **completed** and the **screenshot** (1366×768) over authenticated HTTP; anonymous access is blocked (302) | ✅ | ✅ |
| 6 | **Google Maps search** "hotels in dwarka" in real Chrome: final URL `google.com/maps/search/hotels%20in%20dwarka`, title "hotels in dwarka - Google Maps", HTTP 200, rendered screenshot, context keyword=hotels, location=dwarka | ✅ | ✅ |
| 7 | Website commands `health_check` and `restart_browser` acknowledged; arbitrary command refused | ✅ | ✅ |
| 8 | **Worker restart mid-job** (stop-worker.sh / start-worker.sh during a 15 s page load): job re-claimed, completed exactly once | ✅ | ✅ |
| 9 | **Website outage** for 45 s: worker retries, reconnects, completes a job queued during the outage | ✅ | ✅ |
| 10 | VPS `health-check.sh` OK; database integrity OK; browser jobs created **0 business records** | ✅ | ✅ |
| 11 | **Signed automatic update**: forged Ed25519 request rejected by the root helper (nothing installed); website refuses to publish a forged release; genuine signed release 1.0.1 installed automatically, worker restarted, reported 1.0.1, processed a job | ✅ | ✅ |
| 12 | **Revocation** on the website: worker wipes its credentials | ✅ | ✅ |

Evidence (JSON, screenshots, logs; no secrets) is in `docs/evidence/vps/github-ci/` and `docs/evidence/vps/local/`.

## 3. Defects found and fixed during testing
1. **Google Maps screenshots showed only the empty tile grid.** The screenshot was taken at the `load` event, before Maps rendered. The worker now waits a bounded settle period (network idle, up to 15 s, then 1.5 s). A regression test (`test_screenshot_waits_for_script_rendered_content`) fails on the old code and passes on the fix.
2. **Worker updates were not signed.** Automatic updates now require an Ed25519 signature, which is verified on the website and again by the root helper against a root-owned pinned key.
3. **Root helpers wrote logs and results in directories the service user can write to** (symlink privilege escalation). Logs moved to root-owned `/var/log/akdh-vps-system/`. The result file is written with `O_EXCL|O_NOFOLLOW` and the request is read with `O_NOFOLLOW`. The pinned key lives in root-owned `/opt/akdh-vps/`.
4. **CI:** shellcheck could not follow `common.sh`, and a pytest failure could have been hidden by `| tee`. Fixed with `-P scripts` and `pipefail`.

## 4. Still to do (owner)
- **Acceptance on your own VPS.** Run the install command from VPS Browser Manager once version 1.2.0 is deployed to the website. Until then, the VPS Remote Browser is *not* declared complete.
- **Deploy website 1.2.0** (migration 0003) to datahub.akdwk.in. This needs your authorization and is not done.
- **Production release-signing keys** (`tools/setup-signing-keys.sh`). Signed worker updates use the same key. Until it exists, publish no worker release; installs simply have automatic updates disabled.

## 5. Notes
- Google may show a consent or "unusual traffic" page in some regions. The worker reports it (`page_state`) with a screenshot and never interacts with it.
- The worker never reads listings from page content. Screenshots are images only.
