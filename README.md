# AK DataHub

**Extract. Organize. Analyze.** · https://datahub.akdwk.in · Powered by akdwk.in

AK DataHub is a business data extraction platform made of two connected parts. A **PHP/MySQL web platform** is the central control panel. A **Windows desktop agent** (Python/PySide6) installs on any number of PCs, pairs securely with the website, processes extraction jobs and streams results back.

> **Testing Mode first.** Everything runs without any API key, using the built-in, database-backed **Mock Data Engine**. Simulated records are always labelled `DEMO`. The Google Places provider is implemented for future **Live Mode** and stays disabled until a key is added.

## Repository layout
| Path | Contents |
|---|---|
| `web/` | Website: `app/` (core, services, controllers), `views/`, `public/` (doc root), `database/migrations`, `bin/` (installer, worker, migrate, make-release), `tests/`, `docs/` |
| `desktop/` | Desktop agent: `akdatahub_agent/`, separate `updater/`, `build/` (PyInstaller + Inno Setup + build.ps1), `tools/` (release signing), `tests/` |
| `docs/` | Agent protocol contract, testing report, production readiness report |
| `.github/workflows/` | `web-ci.yml`, `web-release.yml` (signed web releases), `desktop-build.yml` (Windows EXE + installer) |

## Quick start (local)
```bash
cd web
php bin/install.php --db-name=akdatahub --db-user=root --db-pass= \
  --admin-email=admin@example.com --admin-password='ChangeMe12345' --url=http://127.0.0.1:8080 --demo=2500
PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8080 -t public public/index.php   # web
php bin/worker.php                                                            # background worker
```
Or upload `web/` to the server and open `/install` (the browser installer).

Desktop agent from source (Windows):
```powershell
cd desktop; pip install -r requirements.txt; python -m akdatahub_agent
```
Build the EXE and installer with `desktop\build\build.ps1`, or with the `desktop-build.yml` workflow on a Windows runner.

## Tests
```bash
cd web && AKDH_TEST_DB=akdh_test AKDH_TEST_DB_USER=root AKDH_TEST_DB_PASS=… php tests/run.php   # 70 tests
cd desktop && QT_QPA_PLATFORM=offscreen python -m pytest -q                                      # 208 tests
```

## Documentation
These are also browsable in the app at `/docs`:
- [User guide](web/docs/user-guide.md)
- [REST API](web/docs/api.md)
- [Agent protocol](docs/AGENT_PROTOCOL.md)
- [Security](web/docs/security.md)
- [Deployment](web/docs/deployment.md)
- [Backup](web/docs/backup.md)
- [Auto update](web/docs/updates.md)
- [Desktop agent](desktop/README.md)
- [Testing report](docs/TESTING_REPORT.md)
- [Production readiness](docs/PRODUCTION_READINESS.md)
