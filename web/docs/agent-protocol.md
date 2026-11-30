# AK DataHub — Desktop Agent Protocol (v1)

This is the binding contract between the website (`web/`) and the
AK DataHub Desktop Agent (`desktop/`). Both sides are implemented and
tested against this document.

Base URL: `https://datahub.akdwk.in/api/v1` (configurable in the agent).

## 1. Envelope

Every response is JSON:

```json
{"success": true,  "data": { ... }}
{"success": false, "error": {"code": "invalid_signature", "message": "Human readable"}}
```

HTTP status codes: 200/201 success, 400 validation, 401 auth, 403 revoked /
forbidden, 404, 409 conflict, 422 validation, 429 rate limited
(`Retry-After` header), 5xx server.

## 2. Pairing (unsigned, one time)

1. Admin opens **Desktop Agents → Generate Pairing Code** on the website.
   A one-time 8 character code (A–Z, 2–9, no ambiguous chars, displayed as
   `XXXX-XXXX`) is valid for 10 minutes. The hyphen is optional when sent.
2. Agent calls:

`POST /devices/pair`

```json
{
  "pairing_code": "ABCD-EFGH",
  "device_name": "Office-PC-1",
  "hostname": "DESKTOP-123",
  "os": "Windows 11 Pro 10.0.22631",
  "agent_version": "1.0.0",
  "machine_fingerprint": "sha256 hex of stable machine identifiers"
}
```

Response `201`:

```json
{
  "device_id": "uuid",
  "access_token": "opaque string",
  "access_expires_at": "2026-11-30T14:00:00Z",
  "refresh_token": "opaque string",
  "signing_secret": "base64 (32 bytes)",
  "heartbeat_interval": 30,
  "server_time": 1764500000
}
```

The agent must store `access_token`, `refresh_token` and `signing_secret`
only in the OS credential store (Windows Credential Manager / DPAPI).

## 3. Signed requests (everything after pairing)

Headers on every device request:

| Header | Value |
|---|---|
| `Authorization` | `Bearer <access_token>` (omitted for `/devices/refresh`) |
| `X-Device-Id` | device uuid |
| `X-Timestamp` | unix seconds (UTC) |
| `X-Nonce` | 32 lowercase hex chars (16 random bytes), never reused |
| `X-Signature` | lowercase hex HMAC-SHA256 (see below) |
| `Content-Type` | `application/json` |

String to sign (fields joined with `\n`):

```
METHOD            e.g. POST (upper case)
PATH              path relative to the API base, starting with "/", including
                  the query string if any, e.g. /agent/jobs/12/batch
TIMESTAMP         same value as X-Timestamp
NONCE             same value as X-Nonce
BODY_SHA256       lowercase hex sha256 of the exact raw body bytes ("" body → sha256 of empty string)
```

`signature = hex(HMAC_SHA256(key = base64decode(signing_secret), msg = string_to_sign))`

Server rejects: timestamp outside ±300 s (`clock_skew`), reused nonce
(`replay_detected`), bad signature (`invalid_signature`), expired access
token (`token_expired` → agent must refresh), revoked device
(`device_revoked`, HTTP 403 → agent must wipe credentials and show
"Re-pair required").

### Token refresh (rotation)

`POST /devices/refresh` — signed, **no** Authorization header.

```json
{"refresh_token": "..."}
```

Response: same fields as pairing except `device_id`/`signing_secret`
(`access_token`, `access_expires_at`, `refresh_token`). The old refresh
token is invalidated immediately (rotation). Reuse of an old refresh token
revokes all tokens of the device (theft detection).

## 4. Heartbeat & commands

`POST /devices/heartbeat` every `heartbeat_interval` seconds:

```json
{
  "agent_version": "1.0.0",
  "worker_status": "idle | busy | paused | error | stopped",
  "cpu_percent": 12.5,
  "ram_percent": 41.2,
  "ram_used_mb": 6521,
  "current_job_id": 12,
  "uptime_seconds": 3600,
  "last_error": null
}
```

Response:

```json
{
  "server_time": 1764500000,
  "next_heartbeat_seconds": 30,
  "device_name": "Office-PC-1",
  "commands": [
    {"id": 5, "type": "restart_worker", "payload": {}},
    {"id": 6, "type": "pause_worker", "payload": {}},
    {"id": 7, "type": "resume_worker", "payload": {}},
    {"id": 8, "type": "disconnect", "payload": {}},
    {"id": 9, "type": "check_update", "payload": {}}
  ]
}
```

After executing a command: `POST /devices/commands/{id}/ack`
`{"status": "done" | "failed", "message": "optional"}`.

`GET /devices/status` → `{device_id, name, status, agent_version, last_heartbeat_at, revoked}`.

## 5. Job processing

### Claim

`POST /agent/jobs/next` body `{}` →
`{"job": null}` or

```json
{"job": {
  "id": 12, "uuid": "...", "name": "Hotels in Dwarka",
  "mode": "demo",              // demo | live
  "provider": "mock",          // mock | google_places
  "params": {"category": "Hotels", "keyword": "hotel", "city": "Dwarka", "limit": 100, "...": "..."},
  "total": 100,
  "batch_size": 25
}}
```

Only one job is claimed at a time per device. The job is locked to the
device; if no batch/heartbeat arrives for 5 minutes the server releases it.

### Lease a batch

`POST /agent/jobs/{id}/batch` body `{}` →

```json
{
  "status": "running",            // running | paused | cancelled | completed
  "batch_id": "uuid or null",
  "items": [
    {"source_ref": "mock:000123", "name": "  hotel sea breeze ", "category": "Hotels",
     "address": "...", "phone": "98250 00012", "website": "example.com/seabreeze",
     "rating": "4.3", "review_count": "120", "city": "dwarka", "state": "Gujarat",
     "country": "India", "postal_code": "361335", "latitude": 22.24, "longitude": 68.96,
     "business_status": "OPERATIONAL", "data_type": "DEMO"}
  ],
  "remaining": 75
}
```

- `paused`: no items; agent waits (poll every 10 s) without releasing the job.
- `cancelled`: agent stops and becomes idle.
- `completed`: nothing left; agent calls `/complete`.

### Processing (agent side, in memory only)

For each item the agent must:

1. Trim/collapse whitespace on all strings; Title Case `name`, `city`, `state`.
2. Normalise `phone` to `+91 XXXXX XXXXX` when it contains 10 digits (strip a leading 0/91); keep as-is otherwise.
3. Normalise `website`: add `https://` when no scheme; lowercase host; empty → null.
4. `rating` → float clamped 0–5 rounded 1 dp; `review_count` → int ≥ 0.
5. `latitude`/`longitude` → float or null (valid ranges).
6. `data_type` is copied through **unchanged** (`DEMO` for mock data). The agent never upgrades DEMO to LIVE.
7. An item without a `name` after trimming is a failure (`"error": "missing_name"`).

Business records are never written to disk by the agent.

### Submit

`POST /agent/jobs/{id}/results`

```json
{
  "batch_id": "...",
  "results": [ { "source_ref": "...", "name": "...", "category": "...", "address": "...",
                 "phone": "...", "website": "...", "rating": 4.3, "review_count": 120,
                 "city": "...", "state": "...", "country": "...", "postal_code": "...",
                 "latitude": 22.24, "longitude": 68.96, "business_status": "OPERATIONAL",
                 "data_type": "DEMO" } ],
  "failed": [ {"source_ref": "...", "error": "missing_name"} ],
  "duration_ms": 420
}
```

→ `{"accepted": 24, "duplicates": 0, "failed": 1, "processed": 50, "total": 100, "job_status": "running"}`

### Finish / fail / log

- `POST /agent/jobs/{id}/complete` `{}` → `{"job_status": "completed"}`
- `POST /agent/jobs/{id}/fail` `{"error": "message"}` → job marked failed (retryable from website).
- `POST /agent/jobs/{id}/log` `{"level": "info|warning|error", "message": "..."}`

## 6. Agent updates

`GET /agent/updates/latest?current=1.0.0` (signed) →

```json
{"available": true, "version": "1.1.0", "download_url": "https://.../AKDataHubAgentSetup-1.1.0.exe",
 "sha256": "hex", "signature": "base64 ed25519 signature of the sha256 hex string", "notes": "..."}
```

The updater verifies the Ed25519 signature with the public key embedded at
build time and the SHA-256 of the downloaded file before running it.
`{"available": false}` when up to date.
