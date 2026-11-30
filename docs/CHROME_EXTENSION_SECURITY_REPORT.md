# Chrome Extension Security & Compliance Report — AK DataHub Extension 1.0.0

Scope: `extension/` (Manifest V3 client), `/api/v1/extension/*` (backend), migration `0002_chrome_extension`.

## 1. Permissions (least privilege)

| Requested | Why | Not requested (and why not needed) |
|---|---|---|
| `storage` | session token, installation id, settings | `tabs` — `activeTab` already exposes the active tab URL after the user clicks the extension |
| `activeTab` | read the URL of the tab the user is on **when they open the popup** | `scripting` / content scripts — nothing is injected into pages |
| `alarms` | refresh job status / heartbeat once a minute | `<all_urls>`, `webRequest`, `cookies`, `history` |
| host `https://datahub.akdwk.in/*` | the only server it talks to | — |
| optional `https://*/*`, `http://localhost/*`, `http://127.0.0.1/*` | requested at runtime **only** for a custom server URL the user enters in Options; unused grants are removed | — |

Enforced by `extension/build/policy.mjs` (release build fails otherwise) and `tests/unit/manifest.test.mjs`. No remote code, no `eval`/`new Function`, no inline scripts (MV3 default CSP), no `console.log` of data.

## 2. Google Maps compliance
- The extension reads **only the active tab's URL** — no DOM, no page content, no network interception, no CAPTCHA/anti-bot bypass, no hidden data, no personal data.
- It never submits business records. The only payload is the search context the user confirmed (keyword, location, category, limit, Maps URL host/path/query and coordinates from that URL). Verified in E2E (`job payload = search context only`).
- The server validates the context URL: HTTPS Google Maps hosts only (`google.com.evil.example`, plain-http and non-Maps Google pages are rejected — `07_ExtensionApiTest`).
- Real business data can only come from the backend's official **Google Places API** integration (disabled until an administrator adds a key). Testing Mode uses the Mock Data Engine; the server forces `data_type = DEMO` for those jobs and the popup labels them "simulated DEMO data, not real Google data". An extension cannot mark records LIVE (`07_ExtensionApiTest`, `db-assertions`: `live_records = 0`).

## 3. Authentication & sessions

| Control | Implementation | Verified by |
|---|---|---|
| Same accounts / RBAC as the website | `Auth::attempt` (lockout, IP limit) + permissions (`extraction.create`, `extraction.manage`) | `07`: viewer can sign in but gets 403 creating jobs |
| No hard-coded credentials | users sign in; nothing secret in the package | policy test, code review |
| Opaque tokens, hashed at rest | `akdx_` access (1 h) / `akdy_` refresh (30 d), HMAC-SHA256 hashes in `chrome_extension_sessions` | `07`: tokens absent from DB |
| Refresh rotation + theft detection | every refresh rotates; reuse of a rotated token revokes all sessions of the installation | `07` + unit tests (single-flight refresh under 5 concurrent calls) |
| Logout / session expiry | server-side revocation; expired tokens → `token_expired` → one refresh | `07`, unit + E2E |
| Device registration & revocation | one `chrome_extension_devices` row per installation; admin revoke ends all sessions immediately and blocks re-login (`extension_revoked`), restore re-enables | `07`, E2E mock "Access revoked" |
| Minimum version gate | `426 upgrade_required` for installations below `extension.min_version` | `07`, mock E2E |
| Token storage in Chrome | access token in `chrome.storage.session` (memory, cleared when the browser closes); refresh token + installation id in `chrome.storage.local`; password never stored | E2E storage assertion |
| Isolation | an installation can only read/control jobs it created; cannot touch website jobs or other installations' jobs | `07` |
| Source integrity | job `source_type` is set server-side; the website API ignores client-supplied `source_type` | `07` "cannot spoof job source" |
| Rate limiting | login 30/5 min/IP (+ website lockout), refresh 60/5 min, 300 req/min per installation | `07`, middleware |
| Logs | events only (≤ 50 per request, 500-char messages, sanitised event names); no page content, tokens or personal data; retained 90 days | `07`, unit test for log sanitising |

## 4. Residual risks
- `chrome.storage.local` is not encrypted at rest; a malware-level attacker on the PC could read the refresh token. Mitigations: 30-day expiry, rotation with reuse detection, admin revocation, no password stored.
- Custom (unpacked) installations do not auto-update; administrators can force upgrades with the minimum supported version. Publishing on the Chrome Web Store would enable Chrome's signed automatic updates.
- The `popup.html?tab=<id>` hook (used by automation) only selects which tab the popup describes; reading a URL still requires `activeTab` or host permission, so it grants nothing extra.
- Live Mode (Google Places) has not been exercised (no API key, by design); review Google Maps Platform terms, quotas and caching/retention limits before enabling.
