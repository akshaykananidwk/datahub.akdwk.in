# Chrome Extension

The **AK DataHub Chrome Extension** is the third interface to the same AK DataHub backend, next to the website and the Windows Desktop Agent.

| Interface | Creates jobs | Processes jobs | Source label |
|---|---|---|---|
| Website / REST API | ✔ | server worker | `WEB` |
| Windows Desktop Agent | — | ✔ (claims & processes) | `DESKTOP` (records it processed) |
| Chrome Extension | ✔ (from a Google Maps search) | server worker or desktop agent | `CHROME_EXTENSION` |

All three use the same users, roles and permissions, the same `extraction_jobs` engine and the same `business_records` table. Data Management and Extraction History filter by source.

## What the extension does
1. You open a Google Maps search in Chrome (e.g. *hotels in Dwarka*) and click the AK DataHub icon.
2. The extension reads **only the tab address** (`activeTab`) and suggests keyword and location. You confirm or edit them and pick a category.
3. **Start Extraction** creates a job on AK DataHub. The backend produces the records:
   - Testing Mode → Mock Data Engine, always labelled **DEMO** (simulated, fictional businesses).
   - Live Mode → official **Google Places API**, only when an administrator has configured a key.
4. The popup shows live progress, processed/failed counts and last sync; results open in Data Management.

The extension never reads Google Maps page content, never scrapes, never bypasses CAPTCHA or authentication and never uploads business records — it sends only the search context you confirmed.

## Install · Update · Uninstall
See **Chrome Extension** in the sidebar (`/extension`) for the download, SHA-256 and step-by-step instructions (Developer mode → Load unpacked). Chrome requires the user's own action to install; a website cannot install or update an extension silently. Custom installations are updated by replacing the folder and clicking *reload* in `chrome://extensions`; a Chrome Web Store listing would update automatically.

## Administration (`/extensions`)
- Installed / active / disconnected / revoked installations, registered users, jobs and records from the extension.
- Per-installation revoke (signs out immediately, blocks re-login), restore and remove.
- Publish versions with release notes; set the **minimum supported version** (older installations get `426 upgrade_required`).
- Extension logs (events only — no page content, no personal data, no tokens).

## Security
- Same login, lockout and rate limits as the website; tokens are opaque, hashed server-side, access 1 h, refresh 30 days with rotation and reuse detection.
- Permissions: `storage`, `activeTab`, `alarms`, host `https://datahub.akdwk.in/*` (custom servers only via an optional permission prompt). No `scripting`, `tabs`, `<all_urls>`, `webRequest` or cookies.
- Server enforces job source and data type: an extension cannot mark records LIVE, cannot submit records and cannot touch other installations' jobs.
- API reference: [Extension API](/docs/extension-api).
