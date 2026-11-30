# AK DataHub — Chrome Extension API (v1)

Binding contract between the website (`web/`) and the AK DataHub Chrome Extension (`extension/`).
Base URL: `https://datahub.akdwk.in/api/v1` (configurable in the extension options).

Envelope (same as the rest of the API):
`{"success": true, "data": {...}}` / `{"success": false, "error": {"code": "...", "message": "..."}}`

## Principles
- The extension authenticates **as the website user** (same `users`, roles and permissions). There is no separate account system.
- Each browser installation is an **extension device** (`chrome_extension_devices`), identified by a random `installation_id` (UUID v4) the extension generates once and keeps in `chrome.storage.local`.
- Tokens: opaque random strings, stored server-side only as hashes.
  - access token `akdx_…`: 1 hour, sent as `Authorization: Bearer`.
  - refresh token `akdy_…`: 30 days, **rotated on every refresh**; presenting an already-rotated refresh token revokes every session of that device (theft detection).
- The extension **never submits business records**. It sends only the user's search context (keyword, location, category, the Maps URL it was read from). Records are produced by the backend provider (Mock Data Engine in Testing Mode → `DEMO`; Google Places API in Live Mode → `LIVE`).
- No credentials or secrets are embedded in the extension.

## Errors the extension must handle
| HTTP | code | Meaning / extension behaviour |
|---|---|---|
| 401 | `invalid_credentials` | wrong email/password on login |
| 401 | `token_expired` | access token expired → call `/extension/auth/refresh` once, retry |
| 401 | `invalid_token` | token unknown/revoked → clear tokens, show login |
| 403 | `extension_revoked` | admin revoked this installation → clear tokens, show "Access revoked" |
| 403 | `forbidden` | user lacks permission (e.g. `extraction.create`) |
| 409 | `duplicate_job` | identical active job exists (`error.job_uuid`) |
| 422 | `validation_failed` | `error.fields` |
| 422 | `provider_not_configured` | Live Mode requested without Google Places key |
| 426 | `upgrade_required` | installed version < minimum supported (`error.min_version`, `error.latest_version`) |
| 429 | `rate_limited` | respect `Retry-After` |
| 503 | `maintenance` | website updating → retry later |

Every request from the extension sends `X-Extension-Version: <manifest version>`.

## Endpoints

### POST `/extension/auth/login` (no auth)
```json
{"email": "user@example.com", "password": "…",
 "device": {"installation_id": "uuid-v4", "name": "Chrome on Office-PC", "browser": "Chrome",
            "browser_version": "131.0.0.0", "os": "Windows 11", "extension_version": "1.0.0"}}
```
→ `200`
```json
{"access_token": "akdx_…", "access_expires_at": "2026-12-01T10:00:00Z", "refresh_token": "akdy_…",
 "device_id": "uuid", "user": {"uuid": "…", "name": "…", "email": "…", "permissions": ["extraction.create", "…"]},
 "version": {"installed": "1.0.0", "latest": "1.0.0", "min_supported": "1.0.0", "update_available": false, "release_notes": "…", "download_url": "https://datahub.akdwk.in/extension"},
 "server_time": 1764500000}
```
Login is rate limited (30 per 5 min per IP, plus the account lockout and IP brute-force limits shared with the website) and uses the same lockout rules as the website.
Logging in again from the same installation reuses the device row and revokes its older sessions.

### POST `/extension/auth/refresh` (no auth)
`{"refresh_token": "akdy_…"}` → same token fields as login (`access_token`, `access_expires_at`, `refresh_token`).

### POST `/extension/auth/logout` (bearer)
Revokes the current session. `{"logged_out": true}`

### GET `/extension/status` (bearer)
```json
{"user": {...}, "device": {"device_id": "uuid", "name": "…", "status": "active"},
 "version": {...same as login...},
 "mode": "testing", "live_available": false,
 "categories": [{"id": 1, "name": "Hotels"}, …],
 "server_time": 1764500000, "dashboard_url": "https://datahub.akdwk.in/dashboard"}
```
Also records a heartbeat (last seen, extension version).

### POST `/extension/jobs` (bearer, permission `extraction.create`)
```json
{"mode": "demo", "category_id": 1, "keyword": "hotels", "location": "Dwarka",
 "city": "Dwarka", "state": "Gujarat", "limit": 100,
 "context": {"url": "https://www.google.com/maps/search/hotels+in+dwarka/@22.24,68.96,13z",
             "query": "hotels in dwarka", "latitude": 22.24, "longitude": 68.96, "zoom": 13}}
```
`location` is free text (city/district/state); the server maps it to its location filters.
`context.url` must be a Google Maps URL or omitted; only the host, path and query are stored.
→ `201` job object (see below). Jobs are processed by the central engine (server worker by default).

### GET `/extension/jobs` (bearer) — recent jobs created from **this installation** (max 20)
### GET `/extension/jobs/{uuid}` (bearer)
### POST `/extension/jobs/{uuid}/pause` · `/resume` · `/cancel` (bearer, permission `extraction.manage`)

Job object:
```json
{"uuid": "…", "id": 12, "name": "Hotels in Dwarka", "status": "running", "mode": "demo",
 "source_type": "CHROME_EXTENSION", "data_type": "DEMO", "category": "Hotels", "keyword": "hotels",
 "location": "Dwarka", "total": 40, "processed": 25, "failed": 1, "duplicates": 0, "progress": 62.5,
 "created_at": "…", "completed_at": null, "url": "https://datahub.akdwk.in/jobs/<uuid>"}
```

### POST `/extension/logs` (bearer)
`{"entries": [{"level": "info|warning|error", "event": "popup_opened", "message": "…"}]}` (max 50 entries, no page content or personal data).

### GET `/extension/version` (no auth)
`{"latest": "1.0.0", "min_supported": "1.0.0", "release_notes": "…", "download_url": "…", "released_at": "…"}`
