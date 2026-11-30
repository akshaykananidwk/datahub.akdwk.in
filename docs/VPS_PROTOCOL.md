# AK DataHub — VPS Remote Browser Protocol (v1)

Binding contract between the website (`web/`) and the **AK DataHub VPS Browser Worker** (`vps/`).

## 1. Identity, authentication, transport
A VPS is a **device** of type `vps` in the existing device system. It uses **exactly** the Desktop Agent protocol (`docs/AGENT_PROTOCOL.md`) for:
- pairing (`POST /devices/pair`) — the pairing code is generated on the website under **VPS Browser Manager** and is bound to type `vps`; the response is identical,
- signed requests (HMAC-SHA256 over `METHOD\nPATH\nTIMESTAMP\nNONCE\nBODY_SHA256`, ±300 s, nonce replay protection),
- token refresh with rotation (`POST /devices/refresh`),
- heartbeat + commands (`POST /devices/heartbeat`, `POST /devices/commands/{id}/ack`),
- revocation (`403 device_revoked`).

The VPS only makes **outbound HTTPS** requests to the website. Nothing listens on the VPS. Credentials live in `/etc/akdh-vps/credentials.json` (mode 600, owner `akdhvps`).

### Heartbeat body (VPS adds these fields)
```json
{"agent_version": "1.0.0", "worker_status": "idle|busy|paused|error|stopped",
 "cpu_percent": 12.5, "ram_percent": 41.2, "ram_used_mb": 1500, "disk_percent": 37.0,
 "uptime_seconds": 3600, "current_job_id": 12, "last_error": null,
 "vps": {"hostname": "vps-1", "os": "Ubuntu 24.04.1 LTS", "public_ip": null,
         "internet_ok": true, "chrome_version": "131.0.6778.85", "python_version": "3.12.3",
         "playwright_version": "1.49.1", "browser_status": "running|idle|stopped|error",
         "current_url": "https://…", "headless": true}}
```
Heartbeat response adds `"config"` (applied by the worker on every heartbeat):
```json
{"config": {"headless": true, "browser_timeout_seconds": 60, "max_concurrent_jobs": 1,
            "heartbeat_interval": 30, "retry_count": 2, "screenshot_full_page": false,
            "screenshot_quality": 80, "session_cleanup": true, "auto_restart": true,
            "allowed_domains": ["google.com", "example.com", …]}}
```

### Commands (strict allowlist — never shell)
`start_worker`, `stop_worker`, `restart_worker`, `restart_browser`, `health_check`, `update_browser`, `disconnect`.
Ack message for `health_check` is a short JSON summary string. `update_browser` only writes the flag file
`/var/lib/akdh-vps/update-browser.request`; a root-owned systemd path unit / cron runs `update-worker.sh --browser-only`.

## 2. Browser jobs
Website jobs with `source_type = VPS_BROWSER` are assigned to one VPS. Desktop agents never receive them.

`POST /vps/jobs/next` `{}` → `{"job": null}` or
```json
{"job": {"id": 12, "uuid": "…", "workflow": "open_url|google_maps_search|page_check",
         "command": "hotels in dwarka" | "https://example.com/", "url": "https://…resolved start URL…",
         "steps": ["launch", "navigate", "wait_load", "screenshot", "context", "finish"],
         "browser_session_id": "uuid", "timeout_seconds": 60, "attempt": 1}}
```
The server resolves and validates `url` (https/http only, host must match `allowed_domains`; private/loopback hosts only when explicitly allowlisted). The worker must still re-check the final URL after redirects against the same allowlist and stop if it leaves it.

`POST /vps/jobs/{id}/progress`
```json
{"step": "navigate", "step_index": 2, "steps_total": 6, "message": "Loaded in 1.2 s",
 "current_url": "https://…", "http_status": 200, "log": [{"level": "info", "message": "…"}]}
```
→ `{"job_status": "running|paused|cancelled", "continue": true|false}`. When `continue` is false the worker stops after the current step: `paused` → wait (poll `/progress` every 10 s with `{"step":"waiting"}`), `cancelled` → close the session and become idle.

`POST /vps/jobs/{id}/screenshot` — body `{"step": "screenshot", "image_base64": "<PNG or JPEG>", "mime": "image/png", "width": 1366, "height": 768, "url": "https://…"}` (≤ 5 MB decoded) → `{"screenshot_id": "uuid"}`.

`POST /vps/jobs/{id}/complete`
```json
{"result": {"final_url": "https://…", "http_status": 200, "title": "…", "load_ms": 1234,
            "search_context": {"query": "hotels in dwarka", "keyword": "hotels", "location": "dwarka",
                               "latitude": null, "longitude": null}},
 "duration_ms": 5234}
```
Only page metadata and the search context parsed **from the URL** are reported. The worker never reads business listings from page content.

`POST /vps/jobs/{id}/fail` `{"error": "…", "retryable": true}` — retryable failures (network, timeout, browser crash) are re-queued by the server up to `retry_count`; others fail the job.

A job whose VPS stops reporting for `jobs.stale_after` seconds is released back to the queue (never marked completed). A VPS that comes back online re-claims its unfinished job first.

Errors: as AGENT_PROTOCOL (`not_claimed` 409, `invalid_url` 422, `device_revoked` 403, `wrong_device_type` 403 when a desktop agent calls `/vps/*`).

## 3. Signed automatic worker updates
The worker never installs code itself. It does not own `/opt/akdh-vps`, and it never runs as root.

1. An administrator builds and signs a release with the website's release key (the same Ed25519 key as website updates):
   `AKDH_RELEASE_KEY=… php web/bin/make-vps-worker-release.php` → `akdh-vps-worker-X.Y.Z.zip` + `{version, sha256, signature}`.
   The signature covers `"akdh-vps-worker\n<version>\n<sha256 of the zip>"`.
2. The release is published in **VPS Browser Manager → VPS worker release** (`updates.manage` permission). The website **verifies the signature** against the trusted public key in Update Manager and refuses anything else (`bad_signature`, `no_public_key`).
3. The heartbeat `config` carries `"worker_release": {version, download_url, sha256, signature}` and `"auto_update_worker": bool`.
4. When the advertised version is newer and the worker is idle (or on the allowlisted `update_worker` command), the worker writes `/var/lib/akdh-vps/update-worker.request`.
5. A **root** helper runs `update-worker.sh --from-request`, triggered by the systemd path unit `akdh-vps-worker-update.path` (cron when systemd is absent). The helper:
   - reads the request with `O_NOFOLLOW`, validates it strictly and consumes it;
   - downloads the archive (https only; plain http only for localhost) and checks the sha256;
   - **verifies the Ed25519 signature** with the public key pinned at install time in root-owned `/opt/akdh-vps/release_public_key` (`install-vps.sh --release-key`);
   - checks that the archive version equals the signed version;
   - installs, import-checks the new package, **rolls back** if it fails, and restarts the worker.
6. The result is written with `O_EXCL|O_NOFOLLOW` to `/var/lib/akdh-vps/update-worker.result`. The worker does not retry a release (same signature) that failed. Root-helper logs go to root-owned `/var/log/akdh-vps-system/`.

A compromised worker or website can therefore make the VPS install only releases signed with the offline release key.
