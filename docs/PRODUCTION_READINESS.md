# Production Readiness Report — AK DataHub v1.0.0

Status date: 2026-11-30.

**Overall:** the web platform and the desktop agent source are feature-complete for Testing Mode and verified by automated tests. Three items still need resources this build environment did not have: a Windows build/run, production hosting access, and external credentials. Each one is listed below.

## Deliverables

| # | Deliverable | Status | Location |
|---|---|---|---|
| 1 | Website source code | ✅ Complete, tested | `web/` |
| 2 | Python desktop agent source | ✅ Complete, tested on Linux | `desktop/akdatahub_agent/` |
| 3 | Windows EXE | ⚠️ Build tooling ready, **not built here** | `desktop/build/agent.spec`, `.github/workflows/desktop-build.yml` |
| 4 | Windows installer | ⚠️ Inno Setup script ready, **not compiled here** | `desktop/build/installer.iss` |
| 5 | Desktop updater | ✅ Separate executable, verification + rollback tested | `desktop/updater/akdh_updater.py` |
| 6 | MySQL migrations | ✅ | `web/database/migrations/` |
| 7 | One-click installer | ✅ Browser + headless, verified on an empty DB | `/install`, `web/bin/install.php` |
| 8 | GitHub auto update | ✅ Tested with signed local packages; live GitHub fetch needs a published release | `web/app/Services/UpdateService.php`, `web-release.yml` |
| 9 | Backup & rollback | ✅ Encrypted backups, restore, auto-rollback tested | `BackupService.php` |
| 10 | Admin dashboard | ✅ | `/dashboard` |
| 11 | Mock Data Engine | ✅ | `/mock-data`, `MockDataEngine.php` |
| 12 | Extraction engine | ✅ | `JobService.php`, `Providers/` |
| 13 | Device connection system | ✅ Real agent ↔ server E2E verified | `DeviceAuth.php`, `DeviceService.php` |
| 14 | Export module | ✅ CSV / XLSX / JSON | `ExportService.php` |
| 15 | REST API documentation | ✅ | `web/docs/api.md` |
| 16 | Security documentation | ✅ | `web/docs/security.md` |
| 17 | Deployment guide | ✅ | `web/docs/deployment.md` |
| 18 | Backup guide | ✅ | `web/docs/backup.md` |
| 19 | Testing report | ✅ | `docs/TESTING_REPORT.md` |
| 20 | Production readiness report | ✅ | this file |

## Blocked items and what unblocks them

| Item | Why it is blocked | How to unblock |
|---|---|---|
| Windows EXE and installer | This environment is Linux only | Push the repo and run the **Desktop agent build** workflow (Windows runner), or run `desktop\build\build.ps1` on Windows. Then test install, pairing, tray, start with Windows and uninstall on a real PC. |
| Agent self-update | No signing key is embedded yet, so the build refuses all updates (fail-safe) | Run `python desktop/tools/gen_keypair.py` and store the private key as the `AGENT_SIGNING_KEY` secret. The CI build embeds the public key. |
| Website signed releases | Needs the `AKDH_RELEASE_KEY` repository secret | Run `php web/bin/make-release.php --keygen`, add the secret, and paste the public key into Update Manager. |
| Deployment to datahub.akdwk.in | No hosting or SSH access | Follow `web/docs/deployment.md` (upload, `/install`, cron). |
| Live Mode | No Google Places API key, by design | Add the key in API Settings and enable the provider. Run a small live job to verify the field mapping. |

## Go-live checklist
- [ ] Document root points to `web/public`; HTTPS certificate active; `force_https` enabled.
- [ ] `/install` completed; `/install` returns 404 afterwards.
- [ ] Worker running (cron or systemd); System Logs → Workers shows it.
- [ ] `config/config.php` backed up offline (it holds `app.key`).
- [ ] Update Manager: repository configured, release public key set.
- [ ] Scheduled daily backup enabled; one manual backup downloaded off-site.
- [ ] Desktop installer built by CI and tested on a Windows 10 and a Windows 11 PC.
- [ ] Admin password rotated from any temporary value; extra users created with least-privilege roles.

## Known limitations
- **Concurrent SSE streams.** The live-progress stream holds one PHP worker for up to 25 s per open job page. On very small shared-hosting plans, keep few job pages open, or rely on the automatic polling fallback.
- **Pure-PHP database dump.** Backups use a pure-PHP dump, which is suitable up to a few million rows. For larger datasets, also schedule `mysqldump` at the server level.
- **Single tenant in the UI.** Every core table has a `tenant_id`, but tenant management is not built.
- **Orphan device on failed local credential save.** If the agent pairs but cannot save its credentials locally, the device stays registered on the server until an admin revokes it. On Windows, Credential Manager is always available.
- **Queue backend.** The queue runs on MySQL. The `Queue` interface is small, so a Redis driver can replace it later.
