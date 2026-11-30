# VPS Remote Browser

Run **Google Chrome Stable on your own VPS** and control it from AK DataHub. You submit a search command on the website. The VPS opens Chrome, runs the approved browser workflow and reports status, progress, screenshots and logs back to the website.

- No third-party APIs are used. There is no Google Places API and no paid scraping service.
- Only allowlisted workflows run, and only on the allowed domains you configure.
- The worker never reads business listings from Google Maps pages. It reports page metadata (final URL, HTTP status, title, load time) and the search context parsed **from the URL**.
- There is no CAPTCHA bypass, proxy rotation or anti-bot evasion. If a site shows a consent or verification page, it shows up in the screenshot and the job is handled as normal.

## How it connects

```
 Website (datahub.akdwk.in)  ◀──── signed HTTPS (outbound only) ────  VPS worker (akdhvps user)
   VPS Browser Manager                                                  Python + Playwright
   Remote Browser Extraction                                            Google Chrome Stable
```

- The VPS is a **device of type `vps`**. It uses the same pairing, request signing, token rotation, replay protection and revocation as the Desktop Agent (see [Desktop Agent Protocol](/docs/agent-protocol)). The wire protocol is in `docs/VPS_PROTOCOL.md`.
- The VPS only makes **outbound** HTTPS requests. Nothing listens on the VPS: no remote desktop, no exposed port, no SSH credentials on the website, no MySQL access.
- Commands from the website are a strict allowlist of operation names: `start_worker`, `stop_worker`, `restart_worker`, `restart_browser`, `health_check`, `update_browser`, `disconnect`. Shell commands can never be sent.
- Chrome runs as the dedicated non-root user `akdhvps`. It never runs as root.

## Connect a VPS

1. Open **VPS Browser Manager** and click **Generate VPS pairing code**. The code is valid for 10 minutes, can be used once, and is shown only once.
2. On the VPS (Ubuntu 22.04 or 24.04), run as an administrator:
   ```bash
   git clone https://github.com/akshaykananidwk/datahub.akdwk.in.git akdh && cd akdh
   sudo bash vps/scripts/install-vps.sh --server https://datahub.akdwk.in --code XXXX-XXXX
   ```
   The script does the following:
   - Creates the user `akdhvps`.
   - Installs Google Chrome Stable and Python Playwright into a virtualenv.
   - Pairs with the website and stores credentials in `/etc/akdh-vps/credentials.json` (mode 600).
   - Installs and starts the `akdh-vps-worker` systemd service (Supervisor where systemd is not available).
   - Runs a connection test.
3. The VPS appears in **VPS Browser Manager** as **Online** within one heartbeat.

Other scripts in `vps/scripts/`: `configure-browser.sh`, `start-worker.sh`, `stop-worker.sh`, `health-check.sh`, `update-worker.sh` (`--browser-only` updates Chrome only) and `uninstall-vps.sh`.

## VPS Browser Manager

The list and detail pages show:
- VPS name, IP address, operating system, CPU/RAM/disk usage and internet status.
- Chrome, Python and Playwright versions.
- Worker status, browser status, current job and current URL.
- Last heartbeat, last error and uptime.
- Commands with their results, the worker logs, heartbeats and security events.

Controls on the detail page:

| Control | Effect |
|---|---|
| **Start / Stop / Restart worker** | Controls job processing on the VPS |
| **Restart browser** | Closes Chrome and starts a fresh browser |
| **Health check** | The worker checks Chrome, Playwright, disk and connectivity, then reports the result in the command list |
| **Update browser** | Requests a Chrome update. A root-owned helper on the VPS runs `update-worker.sh --browser-only` |
| **Update worker** | Installs the published signed worker release now |
| **Disconnect** | The worker stops and deletes its credentials. Pair again to reconnect |
| **Revoke** | Invalidates the VPS tokens immediately on the website. Queued browser jobs for that VPS are failed |

**Settings** are applied by every VPS on its next heartbeat:
- headless mode
- browser timeout
- max concurrent jobs
- heartbeat interval
- retry count
- full-page screenshots and JPEG quality
- screenshot retention
- session cleanup after each job
- auto-restart of a crashed browser
- automatic Chrome update
- **allowed domains**

## Remote Browser Extraction

1. Select a **VPS**.
2. Select a **workflow**:
   - **Open Google Maps search**: type a search such as `hotels in dwarka`. The server builds `https://www.google.com/maps/search/hotels%20in%20dwarka`.
   - **Open URL** and **Page load check**: enter a full URL on an allowed domain.
3. Click **Start**. The job page shows live progress as each step is reported by the VPS (`launch → navigate → wait_load → screenshot → context → finish`), plus screenshots, the execution log and the result.
4. **Pause**, **Resume**, **Cancel** and **Retry** are delivered to the worker through its next progress report.

Each job is stored in `extraction_jobs` with source **VPS_BROWSER** and records:
- Job ID, VPS ID and browser session ID
- the search command, status, attempt, progress and error
- created, started and completed times
- references to its screenshots

Reliability rules:
- **Locking.** Only the selected VPS can claim a job, and it is handed to exactly one worker. Concurrent claims are serialised with row locks.
- **Retry.** Retryable failures (network, timeout, browser crash) are retried up to *retry count*, with a fresh browser session each time. After that the job fails.
- **Timeout.** A running job with no progress for *browser timeout + 2 minutes* is retried or failed.
- **Offline.** If the VPS stops sending heartbeats, its job is returned to the queue. **An offline job is never marked completed.** When the VPS reconnects, it first re-claims its unfinished job.
- **Duplicate jobs.** An identical active job on the same VPS is refused.
- **Domain policy.** The URL is checked against the allowed domains on the server before the job is queued. The worker checks again after each navigation, and the server fails the job if the browser leaves the allowed domains.

## Worker updates (signed)

- **Chrome:** **Update browser** upgrades Google Chrome Stable from Google's signed apt repository.
- **Worker:** worker releases are Ed25519-signed with your release key:
  ```bash
  AKDH_RELEASE_KEY=<base64 secret key> php bin/make-vps-worker-release.php   # prints version, sha256, signature
  ```
  Upload the zip (for example to a GitHub release) and publish it under **VPS Browser Manager → VPS worker release**.
  - The website checks the signature against the release public key set in **Update Manager**.
  - Idle workers then install the release automatically, or when you press **Update worker** on a VPS.
  - On the VPS a root helper verifies the signature again, against the key pinned at install time, before installing.
  - If the new version fails to start, the helper rolls back.

  Unsigned or tampered packages are never installed. Details: `docs/VPS_PROTOCOL.md` §3.

## Screenshots

- Stored in `storage/screenshots/`, outside the web root. They are excluded from backups.
- PNG and JPEG only, verified by content. Maximum 5 MB each and 30 per job.
- Served only to signed-in users with the **View VPS browsers** permission, through `/remote-browser/screenshots/{id}` with `Cache-Control: no-store`.
- Deleted automatically after the retention period (the `prune_screenshots` scheduled task).

## Permissions

| Permission | Granted to | Allows |
|---|---|---|
| `vps.view` | Admin, Operator, Viewer | View VPS browsers, browser jobs and screenshots |
| `vps.manage` | Admin | Pair VPS, run browser jobs, send worker commands, change settings |

## Troubleshooting

| Symptom | Check |
|---|---|
| VPS stays offline | On the VPS run `sudo bash vps/scripts/health-check.sh`. Check that outbound HTTPS to the website works and that the server clock is correct (requests must be within ±5 minutes) |
| `invalid_url` when creating a job | Add the domain to **Allowed domains** in VPS Browser Manager → Settings |
| Job keeps retrying | Open the job's execution log. A browser that cannot start usually means Chrome is missing: run `sudo bash vps/scripts/configure-browser.sh` |
| `device_revoked` in the worker log | The VPS was revoked. Generate a new code and run the install script again with `--code` |
