# REST API v1

Base URL: `https://datahub.akdwk.in/api/v1`. All responses use the envelope
`{"success": true, "data": …}` / `{"success": false, "error": {"code", "message"}}`.

## Authentication
- **Browser** calls use the session cookie plus the `X-CSRF-Token` header (value from `<meta name="csrf-token">`).
- **Integrations** obtain bearer tokens:

| Method | Path | Body | Notes |
|---|---|---|---|
| POST | `/auth/login` | `{email, password}` | → `access_token` (1 h), `refresh_token` (30 d). Rate limited 10 / 5 min / IP |
| POST | `/auth/refresh` | `{refresh_token}` | rotates both tokens; reuse of an old refresh token revokes all tokens |
| POST | `/auth/logout` | — | revokes the user's tokens |
| GET | `/auth/me` | — | user, roles, permissions |

Send `Authorization: Bearer <access_token>`. Authenticated users are limited to 300–600 requests/min (`429` + `Retry-After`).

## Jobs
| Method | Path | Permission |
|---|---|---|
| GET | `/jobs?status=&ids=&page=&per_page=` | extraction.view |
| POST | `/jobs` | extraction.create |
| GET | `/jobs/{uuid}` | extraction.view |
| GET | `/jobs/{uuid}/logs` | extraction.view |
| GET | `/jobs/{uuid}/results?page=&per_page=` | data.view |
| POST | `/jobs/{uuid}/pause` · `/resume` · `/cancel` · `/retry` | extraction.manage |
| GET | `/stream/jobs?ids=` | Server-Sent Events progress stream |

`POST /jobs` body (all optional except at least one filter is recommended):

```json
{"mode": "demo", "name": "Hotels in Dwarka", "category_id": 1, "subcategory": null,
 "keyword": "hotel", "business_name": null, "country": "India", "state": "Gujarat",
 "district": null, "city": "Dwarka", "postal_code": null, "locations": ["Rajkot", "Jamnagar"],
 "latitude": 22.24, "longitude": 68.96, "radius_km": 10, "min_rating": 4,
 "limit": 100, "execution_target": "agent", "device_id": "<device uuid>"}
```

Errors: `409 duplicate_job` (identical active job), `422 provider_not_configured` (live mode without key), `422 validation_failed` (`error.fields`).

## Other endpoints
| Method | Path | Permission |
|---|---|---|
| GET | `/categories` · `/locations` | authenticated |
| GET | `/dashboard/stats` | dashboard.view |
| GET | `/devices` | devices.view |
| POST | `/devices/pairing-codes` | devices.manage |
| POST | `/devices/revoke` `{device_id}` | devices.manage |
| GET | `/notifications` | authenticated |
| GET | `/updates/check` · POST `/updates/apply` | updates.manage |
| GET | `/progress` | progress.view |

## Desktop agent endpoints
`/devices/pair`, `/devices/refresh`, `/devices/heartbeat`, `/devices/status`, `/devices/commands/{id}/ack`, `/agent/jobs/next`, `/agent/jobs/{id}/batch|results|complete|fail|log`, `/agent/updates/latest` — see [Desktop Agent Protocol](/docs/agent-protocol).

## Example
```bash
TOKEN=$(curl -s -X POST https://datahub.akdwk.in/api/v1/auth/login -H 'Content-Type: application/json' \
  -d '{"email":"you@example.com","password":"…"}' | jq -r .data.access_token)
curl -s -X POST https://datahub.akdwk.in/api/v1/jobs -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' -d '{"keyword":"restaurant","city":"Ahmedabad","limit":50}'
```
