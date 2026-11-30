# AK DataHub

**Extract. Organize. Analyze.** — a business data extraction platform made of two connected applications:

| Component | Technology | Role |
|---|---|---|
| Web platform (`datahub.akdwk.in`) | PHP 8.2+, MySQL 8 / MariaDB 10.6+, Bootstrap 5, vanilla JS | Central control: jobs, data, devices, exports, analytics, updates |
| Desktop Agent (Windows 10/11) | Python 3.12+, PySide6, PyInstaller, Inno Setup | Worker: receives jobs, processes records, streams results back |

## Testing Mode first

Everything works **without any third-party API key**. The internal **Mock Data Engine** provides a database-backed simulated dataset. Records extracted from it are always stored, shown and exported as `DEMO`. Live Mode (Google Places API) is a pluggable provider that stays disabled until a key is configured.

## Documentation

- [User Guide](/docs/user-guide) — daily use of every page
- [REST API](/docs/api) — endpoints for users and integrations
- [Desktop Agent Protocol](/docs/agent-protocol) — signed device protocol
- [Security](/docs/security) — controls and threat model
- [Deployment](/docs/deployment) — hosting, cron, workers, HTTPS
- [Backup & Restore](/docs/backup)
- [Auto Update](/docs/updates) — signed GitHub releases, rollback
- [VPS Remote Browser](/docs/vps-browser) — Google Chrome on your own VPS, controlled from the website

## Architecture

```
 Browser ──HTTPS──▶ public/index.php ─▶ Router ─▶ Controllers ─▶ Services ─▶ MySQL
                                                     │                 ▲
 Desktop Agent ──signed HTTPS (/api/v1/agent/*)──────┘                 │
 bin/worker.php (cron/daemon) ── queue, server-side jobs, scheduler ───┘
```

Extraction flow: **create job → provider stages source items → agent/server claims job → leases batches → normalises → submits → server re-validates, de-duplicates, stores → live progress → completed**.
