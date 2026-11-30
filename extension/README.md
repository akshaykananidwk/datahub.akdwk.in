# AK DataHub — Chrome Extension (Manifest V3)

Start AK DataHub extraction jobs from your own Google Maps search, follow their progress and jump to the website — without leaving the browser.

- Client side of the binding contract [`docs/EXTENSION_API.md`](../docs/EXTENSION_API.md) (Extension API v1).
- No runtime dependencies, no remote code, no build step needed to run it: the source folder *is* the unpacked extension.
- Chrome 116+ (also works in Chromium-based browsers such as Edge and Brave).

## Features
| Area | What it does |
|---|---|
| Sign in | Email + password of your **website account** (same users, roles and permissions). The password is sent once to `/extension/auth/login` and never stored. Each browser is registered as an *extension device* with a random `installation_id`. |
| Connection status | `Connected`, `Offline`, `Revoked`, `Update required`, `Maintenance`, `Signed out` — in the popup header and the options page. |
| Version | Installed version, latest version, release notes, "update available" badge and a link to the download page (`/extension` on the server). `426 upgrade_required` blocks job actions until you update. |
| Search context | When you open the popup on a Google Maps tab, the extension parses **only the tab's URL** locally: keyword, location, coordinates, zoom (e.g. `…/maps/search/hotels+in+dwarka/@22.24,68.96,13z` → keyword `hotels`, location `dwarka`). Keyword and location stay editable; the category list comes from `/extension/status`. |
| Jobs | Testing Mode (**DEMO** — simulated records from the server's Mock Data Engine) or Live Mode (only when the server reports `live_available`). Record limit, Start Extraction, active job panel with Pause / Resume / Stop, progress bar, processed, errors, duplicates, last sync and the **data type returned by the server** (`DEMO` / `LIVE`). Recent jobs of this browser. Links to Dashboard, Data Management and the job page. |
| Background | Service worker with a 1-minute alarm: status heartbeat, polling of the active job, upload of client logs, automatic recovery after being offline. Toolbar badge shows the active job's progress (blue running, amber paused, green completed, red failed/offline). |
| UI | 380 px premium blue/white popup, dark mode via `prefers-color-scheme`, loading/empty states, toasts, keyboard and screen-reader labels. |

## Permissions (and why)
| Permission | Why it is needed |
|---|---|
| `storage` | Keeps the session (access token in `chrome.storage.session`, i.e. memory only), refresh token, installation id, server URL, device name and cached status in `chrome.storage.local`. |
| `activeTab` | Lets the extension read the **URL** of the tab you are on, **only after you click the toolbar icon**. That URL is parsed locally for your search context. |
| `alarms` | One alarm per minute for heartbeat, job progress and reconnecting after an outage (service workers cannot keep timers). |
| host `https://datahub.akdwk.in/*` | Calls the AK DataHub API. |
| optional hosts `https://*/*`, `http://localhost/*`, `http://127.0.0.1/*` | **Not granted at install.** Requested at runtime with `chrome.permissions.request` only for the one origin you enter as a custom server in Options (self-hosted or local development). Unused origins are removed again. |

Not requested: `scripting`, `tabs`, `<all_urls>`, `webRequest`, `declarativeNetRequest`, `cookies`, content scripts.

**Why `scripting` is not needed:** the extension never injects code or CSS into any page and never reads a page's DOM. The only information taken from Google Maps is the address bar URL of the active tab, which `activeTab` + `chrome.tabs.get` already provide after your click. Everything else happens on the AK DataHub server.

## Privacy & compliance
- Reads nothing from Google Maps except the active tab's URL (your own search), after you open the popup. No content scripts, no DOM access, no network interception, no CAPTCHA or authentication bypass, no automated browsing of Google.
- Never sends business records. A job request contains only search context: keyword, location (free text — the server maps it to its city/district/state filters), category, record limit, mode, and the Maps URL (protocol, host, path and query — the fragment is dropped) with the coordinates/zoom parsed from it. Records are produced by the backend provider (Mock Data Engine → `DEMO`, Google Places API → `LIVE`).
- Testing Mode results are labelled **DEMO** in the form, the job panel, the recent list and the badge tooltip; the UI always shows the `data_type` returned by the server and never presents simulated records as real Google data.
- No credentials or secrets in the code. Tokens are never logged. The password is never stored.
- Client logs (`/extension/logs`) contain only event names and short technical messages; tokens, e-mail addresses, URLs and long numbers are stripped before upload.
- "Clear local data" in Options signs out and deletes everything the extension stored.

## Install (custom install from ZIP)
1. Download `akdatahub-chrome-extension-<version>.zip` from the website's **Extension** page (`https://datahub.akdwk.in/extension`) and verify the SHA-256 shown there.
2. Extract the ZIP to a permanent folder (e.g. `Documents\AK DataHub Extension`). Do not delete that folder afterwards — Chrome loads the extension from it.
3. Open `chrome://extensions`, switch on **Developer mode** (top right).
4. Click **Load unpacked** and select the extracted folder (the one containing `manifest.json`).
5. Pin AK DataHub from the puzzle-piece menu, click it and sign in with your website account.
6. Self-hosted / local server: open the extension's **Options** (gear icon), enter the server URL (`https://…`, or `http://127.0.0.1:<port>` / `http://localhost:<port>` for development) and allow access when Chrome asks.

## Update
- **Custom install:** when the popup shows *Update available*, download the new ZIP, replace the contents of the extension folder with the new files (same folder path), then click the **reload** icon on the AK DataHub card in `chrome://extensions`. Your sign-in, server URL and installation id are kept.
- **Chrome Web Store install:** updates are installed automatically by Chrome (or immediately via `chrome://extensions` → Developer mode → **Update**).

## Uninstall
`chrome://extensions` → AK DataHub → **Remove** (or right-click the toolbar icon → *Remove from Chrome*). Chrome deletes all extension storage. To also remove the device from the website, an administrator can revoke it there (an installation that was revoked shows **Access revoked**).

## Development
```bash
cd extension
npm test                 # unit tests (node --test, no installs)
npm run build            # dist/akdatahub-chrome-extension-<v>/ + .zip + .zip.sha256
npm run build:test       # dist/test/akdatahub-chrome-extension-<v>-TEST-ONLY/ (automation only)
npm run e2e              # Playwright E2E against the in-process mock backend
npm run mock-server      # mock backend on http://127.0.0.1:8099 for manual testing
npm run icons            # re-render icons/*.png from the AK mark (Playwright)
```
Playwright is used only by the E2E and icon scripts (dev time) and is resolved from the global install (`NODE_PATH=$(npm root -g)`).

Layout:
```
manifest.json  popup.html  options.html  css/  icons/
src/background.js          service worker: router, alarms, badge, logs
src/popup.js  src/options.js
src/lib/maps.js            pure Google Maps URL parser
src/lib/api.js             ApiClient (refresh single-flight, typed errors, timeouts)
src/lib/storage.js         chrome.storage wrappers (injectable), server URL validation
src/lib/jobs.js            badge / progress / category matching / log sanitising
src/lib/version.js         semver compare
src/lib/messaging.js       page → worker messaging
build/                     build.mjs, policy.mjs (manifest + source policy), zip.mjs
tests/unit/                maps, version, api, lib, manifest policy, build
tests/e2e/                 helpers.mjs, mock-server.mjs, run-mock.mjs, run-real.mjs
```

### Test build (never shipped)
`--test-build` writes a separately named variant to `dist/test/` whose manifest is renamed *"AK DataHub (TEST BUILD - not for distribution)"* and **adds** host permissions `http://127.0.0.1/*` and `https://www.google.com/maps/*`, so automation can talk to a local server without a permission prompt and read a (stubbed) Maps tab URL without a toolbar click. The release validator rejects that manifest; only the release ZIP in `dist/` is distributable.

Test hook: `popup.html?tab=<tabId>` makes the popup describe that tab (a popup opened as a normal tab by automation has no other active tab). It grants nothing — URL access still depends on `activeTab` (or the test build's host permission).

### E2E against the real backend
```bash
AKDH_SERVER=http://127.0.0.1:8099 AKDH_EMAIL=admin@example.com AKDH_PASSWORD='…' \
EVIDENCE=/tmp/evidence AKDH_CLI="php ../ci/akdh-cli.php" NODE_PATH=$(npm root -g) \
node tests/e2e/run-real.mjs
```
The run builds the test variant, stubs `https://www.google.com/maps/**` with a local page (no real Google request; other Google hosts are aborted), sets the server in Options, logs in, checks the detected keyword/location/coordinates, picks a category, runs a DEMO job to 100 % (the backend worker must be running), pauses/resumes/stops a second job, checks the recent list and logs out, screenshotting every state into `EVIDENCE`. With `AKDH_CLI` set it runs `$AKDH_CLI ${AKDH_CLI_JOB_CMD:-extension-job} <uuid>` after each job step and stores the output as evidence (asserting `data_type`=DEMO / `source_type`=CHROME_EXTENSION when present). For more DB assertions import `runUserJourney` and pass a `hook(name, {uuid})`.

`run-mock.mjs` runs the same journey against `tests/e2e/mock-server.mjs` plus backend-controlled cases: wrong password, access-token expiry → refresh rotation, log and storage hygiene, `X-Extension-Version` on every call, duplicate job, alarm heartbeat/polling with the popup closed, network outage and recovery, `426`, `503`, revoked installation and server down.

## Chrome Web Store publishing checklist
- [ ] `npm test && npm run build` — upload `dist/akdatahub-chrome-extension-<version>.zip` (never anything from `dist/test/`).
- [ ] Bump `version` in `manifest.json` (and `package.json`) for every upload; publish the same version as `latest` on the website.
- [ ] **Single purpose:** "Lets signed-in AK DataHub users start and monitor data-extraction jobs on their AK DataHub account using the search keyword and location from the Google Maps page they are viewing."
- [ ] **Permission justifications:** `storage` — session and settings; `activeTab` — read the URL of the current tab after the user clicks the icon to prefill the search; `alarms` — periodic status/progress refresh; host `datahub.akdwk.in` — the service's API; optional hosts — only for a self-hosted server the user enters.
- [ ] **Remote code:** "No, I am not using remote code."
- [ ] **Data usage:** collects authentication information (account email/password, sent to the AK DataHub server only to sign in) and website content limited to the active tab URL; not sold, not used for unrelated purposes, not used for creditworthiness. Certify the developer-programme policies.
- [ ] **Privacy policy URL:** a public page on the website (e.g. `https://datahub.akdwk.in/privacy` — provided by the website, `web/views/pages/privacy.php`) that describes the extension data handling above.
- [ ] Store listing: name "AK DataHub", short description = manifest description, detailed description, category *Productivity*, language.
- [ ] Graphics: 128×128 icon (`icons/icon128.png`), at least one screenshot **1280×800** (or 640×400) PNG/JPEG, small promo tile **440×280**, optional marquee **1400×560**.
- [ ] Support/homepage URL `https://datahub.akdwk.in`; contact e-mail verified on the developer account.
- [ ] Distribution: public or unlisted / trusted testers for internal rollout.
