# User Guide

## Signing in
Open `/login`. Five failed attempts lock the account for 15 minutes. Use **My profile** to change your name, theme or password (changing the password signs out other sessions and revokes API tokens).

## Dashboard & Analytics
Cards and charts are computed from live database rows and refresh every 30 seconds: total/completed/running/failed jobs, DEMO and LIVE record counts, connected/disconnected devices, categories and exported files; daily jobs, category and city distribution, job success rate, device activity and processing performance (records per minute).

## Extraction Center
1. Choose **Testing Mode** (Mock Data Engine). Live Mode is enabled only after a Google Places key is added in API Settings.
2. Pick a category (optional subcategory), keyword and/or business name.
3. Set the location: country, state, district, city, postal code, a list of *multiple locations* separated by `;`, or coordinates + radius. "Pick a saved location" fills the fields.
4. Choose the record count and minimum rating.
5. Choose **Desktop agent** (optionally a specific device) or **Server worker**.
6. Click **Start Extraction**. The job page shows live progress (Server-Sent Events with polling fallback), the job log, failed records and the latest results.

Job actions: **Pause**, **Resume**, **Cancel**, **Retry** (re-queues failed/cancelled jobs and failed records) and **Delete**. Identical active jobs are rejected to prevent duplicates.

## Mock Data Engine
Generate simulated datasets (any size, optional category filter and seed), import CSV/JSON test datasets, view batches and purge the source pool. Generated data is fictional: phone numbers use the unallocated `555xx` prefix, websites use the reserved `example.com` domain. ~1 % of generated rows are deliberately invalid so failure handling can be tested.

## Data Management
DEMO and LIVE datasets are separated by tabs. Search (name, address, phone, website), filter by category, city, rating and duplicates, sort columns, change page size, select rows for bulk export or delete, and open record details (with duplicate matches). Duplicates are detected by normalised name + phone + city.

## Export Center
Export **selected records**, **current search** (from Data Management), **current category**, **current job** or **all permitted records** to CSV (UTF-8 with BOM), Excel XLSX or JSON. Exports above the configured threshold run in the background; you get a notification when they are ready. Download links are tied to your account and expire (default 24 h). Spreadsheet formula injection is neutralised.

## Categories & Locations
20 default categories are created at install. Add unlimited custom categories and subcategories, edit icons/keywords/order, deactivate or delete. Locations hold the city catalogue with coordinates used by quick-fill and radius search.

## Desktop Agents
1. Click **Generate pairing code** — an 8-character code valid for 10 minutes, shown once.
2. In the Windows agent, click **Pair device** and enter the server URL and code.
3. The device appears as *Connected* with version, worker status, CPU/RAM, last heartbeat and current job.

Per device: rename, restart/pause/resume worker, check for update, disconnect, **revoke access** (invalidates all tokens, frees its jobs) and **remove registration**. Publish signed agent releases for auto-update in the *Agent releases* panel.

## Administration
- **Users / Roles & Permissions** — RBAC with Super Admin, Administrator, Operator, Viewer and custom roles; permission matrix editor.
- **API Settings** — platform mode, Google Places key (encrypted), quota, usage log.
- **Update Manager / Backup Manager** — see the dedicated guides.
- **System Logs** — system log, audit trail, queue & scheduler, workers.
- **System Settings** — batch size, limits, timeouts, export expiry, backup retention/encryption, maintenance mode, scheduled tasks.
- **Dev Progress** — development task tracker, auto-refresh every 120 s.
