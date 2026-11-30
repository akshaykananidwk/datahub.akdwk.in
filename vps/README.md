# AK DataHub VPS Browser Worker

The VPS Browser Worker runs allowlisted browser workflows for the AK DataHub
website on an Ubuntu VPS. It uses a real Google Chrome driven by Playwright.
It only makes **outbound HTTPS** requests to the website, and nothing listens
on the VPS.

The binding contract is [`docs/VPS_PROTOCOL.md`](../docs/VPS_PROTOCOL.md). It
builds on [`docs/AGENT_PROTOCOL.md`](../docs/AGENT_PROTOCOL.md), which covers
pairing, HMAC signing, token refresh, heartbeat and commands.

## Install (one command)

On the website, open **VPS Browser Manager**, then **Generate Pairing Code**. Then run on the VPS:

```bash
sudo bash vps/scripts/install-vps.sh --server https://datahub.akdwk.in --code XXXX-XXXX --name "VPS 1"
```

| Option | Meaning |
|---|---|
| `--server URL` | Website base URL. The worker appends `/api/v1`. |
| `--code CODE` | One-time pairing code, valid for 10 minutes (alias `--pairing-code`). |
| `--name NAME` | Device name shown on the website. The default is the hostname. |
| `--release-key B64` | Ed25519 public key that signs worker releases, pinned root-owned in `/opt/akdh-vps/release_public_key`. The default is `web/database/seeds/release_signing_public_key.txt` from this checkout. Without a key, signed automatic updates are disabled. |
| `--headed` | Run Chrome headed on a private Xvfb display (installs `xvfb`). |
| `--no-chrome` | Do not install Google Chrome. Playwright Chromium is used if Chrome is absent. |
| `--skip-pair` | Install everything but do not pair. Pair later with `akdh-vps pair ...`. |
| `--repair` | Pair again even if credentials already exist. |
| `--force` | Continue on an unsupported OS. |

The installer is idempotent, so it is safe to re-run. It does the following:

1. Checks the OS. Ubuntu 24.04 is supported. Ubuntu 22.04 gets a warning and continues. Any other OS is refused unless you pass `--force`.
2. Installs the apt packages: `ca-certificates curl gnupg unzip python3 python3-venv`, plus fonts.
3. Installs **Google Chrome Stable** from Google's signed apt repo. The keyring goes in `/etc/apt/keyrings/google-chrome.gpg` and the repo is pinned with `signed-by`.
4. Creates the system user `akdhvps` with no login shell.
5. Sets up `/opt/akdh-vps`, which is root-owned so the worker cannot modify its own code:
   - `app/` holds the package
   - `venv/` holds the pinned `requirements.txt`
   - `scripts/` holds the scripts
   - `/usr/local/bin/akdh-vps` is the CLI wrapper and always runs as `akdhvps`
6. Writes `/etc/akdh-vps/config.json` and pairs, running as `akdhvps`. Credentials go to `/etc/akdh-vps/credentials.json` with mode `600` and owner `akdhvps`.
7. Installs the services:
   - **systemd** (PID 1 is systemd):
     - `akdh-vps-worker.service` runs with `User=akdhvps`, `Restart=always`, `RestartSec=5` and the hardening options `NoNewPrivileges`, `ProtectSystem=strict`, `ReadWritePaths=/etc/akdh-vps /var/lib/akdh-vps /var/log/akdh-vps`, `PrivateTmp`, `ProtectHome` and `RestrictSUIDSGID`.
     - `akdh-vps-browser-update.path` and `.service` run as root. They start `update-worker.sh --browser-only` when the flag file appears.
   - **Containers** (no systemd):
     - supervisor runs `/etc/supervisor/conf.d/akdh-vps.conf` with `user=akdhvps` and `autorestart=true`.
     - A root cron entry (`/etc/cron.d/akdh-vps-browser-update`) watches for the flag every minute.
8. Runs `health-check.sh` and prints a summary.

## Architecture

```
akdh_vps/
  config.py     paths, config.json, server config (from heartbeat), credentials store (mode 600)
  signing.py    HMAC-SHA256 request signing (identical to the desktop agent)
  api.py        signed client: refresh rotation (single-flight), revocation wipe,
                429 Retry-After, jittered backoff, offline detection
  telemetry.py  psutil cpu/ram/disk, uptime, internet check (HTTPS HEAD to server + DNS google.com),
                chrome/python/playwright versions
  browser.py    BrowserManager: one persistent Playwright + Chrome process on a dedicated thread,
                a new isolated BrowserContext per job session, timeouts, crash detection + restart
                (idle watchdog), health_check(), PNG/JPEG screenshots, session cleanup, headless/headed
  workflows.py  the 3 allowlisted workflows, Maps URL builder, URL-context parser, domain allowlist
  worker.py     heartbeat thread + job loop, persisted job state, offline resume
  commands.py   allowlisted remote commands
  __main__.py   CLI
```

Each worker process runs these threads:

- **heartbeat**: sends `POST /devices/heartbeat` every `heartbeat_interval` seconds. Each heartbeat carries telemetry and applies the server `config` (for example `allowed_domains`, `headless` and `screenshot_quality`). It also executes commands and acknowledges them. If the heartbeat carries no config, the worker uses `GET /vps/config`.
- **job loop** (main thread):
  1. Claims a job with `POST /vps/jobs/next {"active_job_ids": []}`.
  2. Runs `job.steps` one by one and sends `/progress` after each step. Step names are reported exactly as the job lists them.
  3. Honours `continue=false`. On `paused` it polls `{"step":"waiting"}` every 10 s. On `cancelled` it closes the session and goes idle.
  4. Uploads screenshots.
  5. Finishes with `/complete`, or with `/fail` and `retryable` set.
- **browser**: owns Playwright, because its sync API is thread-bound. All browser calls are marshalled onto this thread.

### Workflows

There are only three workflows, each built from fixed steps. The allowed step names are `launch`, `navigate`, `wait_load`, `check`, `screenshot`, `context` and `finish`.

| Workflow | What it does |
|---|---|
| `open_url` | Opens the URL and records load status, timing, final URL, HTTP status, title and a screenshot. |
| `google_maps_search` | Opens `https://www.google.com/maps/search/<urlencoded query>`. The search context (query, keyword, location, lat and lng) is parsed **from the URL only**. |
| `page_check` | Same as `open_url`, plus consent and CAPTCHA detection based on URL, title and status only. |

Any unknown workflow or step name is refused with `/fail`, `retryable: false`.

### Offline and resume

- The current job is persisted in `/var/lib/akdh-vps/current_job.json` after every step.
- If the server is unreachable, the worker keeps the browser state and the job file. It retries the same report with jittered exponential backoff (capped at 60 s), then continues where it stopped.
- If the process restarts while offline, the persisted job is resumed on start. Screenshots that were already acknowledged are not uploaded again.
- The final `/complete` or `/fail` is persisted *before* it is sent. It is re-sent after a lost response, and a `409 not_claimed` answer is treated as already finalised. This prevents double completion.
- A job the server released (`409`) is dropped locally. The server may hand it out again as a new attempt.

### Failure classification (`/fail`)

| Error | `retryable` |
|---|---|
| Network errors on page load (`net::ERR_*`) | true |
| Timeouts | true |
| Browser crash or launch failure | true |
| Domain not in the allowlist (start URL, redirect, final URL) | false |
| Invalid workflow or steps | false |

## Commands

The website sends commands in the heartbeat response. They are matched by name against a strict allowlist, and no command ever runs a shell.

| Command | Effect |
|---|---|
| `start_worker` / `stop_worker` | Resume or pause the job loop. The heartbeat keeps running, and a running job is finished first. |
| `restart_worker` | Sends the ack, then the process exits with code **75**. systemd or supervisor restarts it, and a running job is persisted and resumed. |
| `restart_browser` | Restarts Chrome. If a job is running, the restart waits until the job ends. |
| `health_check` | Launches Chrome and takes a screenshot of `about:blank`. The ack message is a compact JSON summary (at most 500 chars), for example `{"ok":true,"worker":"idle","browser":"idle","browser_ok":true,"chrome":"158…","pw":"1.65.2","py":"3.12.3","net":true,"cpu":3.1,"ram":7.2,"disk":18.6,…}`. |
| `update_worker` | Writes `/var/lib/akdh-vps/update-worker.request` for the published signed release. The root helper verifies the signature before installing anything. |
| `update_browser` | Only writes `/var/lib/akdh-vps/update-browser.request`. The root path unit or cron then runs `update-worker.sh --browser-only`, which runs `apt-get install --only-upgrade google-chrome-stable` and restarts the worker. |
| `disconnect` | Sends the ack, wipes the credentials and stops. The process then waits for a new pairing. |

## CLI

```bash
akdh-vps status [--json]             # pairing, worker status, persisted job, allowed domains
akdh-vps health [--json]             # chrome, venv, playwright, real Chrome launch + screenshot, server, credentials
akdh-vps pair --server URL --code XXXX-XXXX [--name NAME] [--force]
akdh-vps unpair                      # wipe local credentials (also revoke on the website)
akdh-vps run                         # what the service runs
```

When run by root, the wrapper re-executes itself as `akdhvps`.
`python -m akdh_vps run` refuses to start as uid 0. The hidden `--allow-root-for-tests` flag exists only for the test suite.

## Scripts (`/opt/akdh-vps/scripts`, also `vps/scripts`)

| Script | Purpose |
|---|---|
| `install-vps.sh` | Installer (see above). |
| `configure-browser.sh` | Sets local browser options and restarts the worker. Options: `--headless` or `--headed`, `--timeout SECONDS`, `--channel chrome\|chromium`, `--sandbox auto\|on\|off`, `--screenshot-format jpeg\|png`. A `headless` value pushed by the website takes precedence. |
| `start-worker.sh` / `stop-worker.sh` | Start or stop the service, using systemd or supervisor. |
| `health-check.sh [--json] [--allow-unpaired] [--no-browser]` | Checks that Chrome is present (with its version), the venv works, headless Chrome launches as `akdhvps` and can screenshot `about:blank`, the server is reachable, credentials are present with mode 600, and the service status. Exits non-zero on failure. |
| `update-worker.sh SOURCE --sha256 HEX` | Manual update from a local zip/dir or URL (downloads require `--sha256`). Atomic swap, rolls back if the new package fails to import. |
| `update-worker.sh --from-request` | **Signed automatic update** (root, via `akdh-vps-worker-update.path` or cron). Verifies sha256 and the Ed25519 signature against the root-owned pinned key `/opt/akdh-vps/release_public_key` before installing. See `docs/VPS_PROTOCOL.md` §3. |
| `update-worker.sh --browser-only` | Upgrades Google Chrome and restarts the worker. |
| `uninstall-vps.sh [--keep-data] [--remove-chrome] [--yes]` | Removes the services, app, user and data. |

## Security model

- **Compliance boundary**:
  - The browser only navigates, waits for load, reads the URL, HTTP status and title, and takes screenshots.
  - It never reads business listings or any other page DOM content, and never calls hidden endpoints.
  - It never clicks, types or interacts in any way.
  - It uses no stealth or anti-detection plugins, no proxy rotation and no user-agent override; Chrome's own UA is used.
  - Consent and CAPTCHA pages are **reported** with their status and a screenshot. They are never solved or bypassed.
- **Domain allowlist**:
  - The worker uses the server's `allowed_domains` and enforces them on the start URL, on every main-frame navigation (including redirects and JS navigations) and on the final URL.
  - Main-frame navigations to other hosts are aborted, and the job fails with `domain_not_allowed`.
  - A host matches only exactly or as a true subdomain: `maps.google.com` matches `google.com`, but `google.com.evil.example`, `evilgoogle.com`, `google.com@evil.example` and userinfo URLs do not.
  - IP addresses and `localhost` only match an identical entry.
- **Never root**:
  - The worker, pairing and Chrome all run as the unprivileged `akdhvps` user.
  - Chrome's own sandbox is used when the host allows it (`chrome_sandbox: auto`). Otherwise the worker falls back with a warning.
- **Credentials**:
  - Credentials are stored in `/etc/akdh-vps/credentials.json` with mode 600 and owner `akdhvps`, and are written atomically.
  - On revocation (`403 device_revoked`) or a rejected refresh, the file is overwritten and then deleted.
- **Transport**:
  - Only HTTPS is allowed (plain `http://` only for loopback test servers), and TLS is always verified.
  - Redirects are never followed for API calls.
  - Every request is HMAC-signed with a fresh nonce.
- **No secrets in logs**: tokens, signing secrets, pairing codes and screenshot data are never logged, and a redaction filter scrubs anything token-like. Logs are written to `/var/log/akdh-vps/worker.log` and rotated at 5 MB × 5.

## Viewing a headed session (optional, admin only)

VNC is **not** installed. To watch a headed session:

1. Set headed mode with `sudo /opt/akdh-vps/scripts/configure-browser.sh --headed`. Chrome then runs on a private Xvfb display that does not listen on TCP.
2. Install a VNC server bound to **localhost only**, attached to that display:

   ```bash
   sudo apt-get install -y x11vnc
   # find the display: ps -ef | grep Xvfb   (e.g. :95)
   sudo -u akdhvps x11vnc -display :95 -localhost -rfbport 5900 -nopw -viewonly -once
   ```
3. From your workstation, tunnel over SSH and connect the VNC viewer to `localhost:5900`:

   ```bash
   ssh -N -L 5900:127.0.0.1:5900 admin@your-vps
   ```

Never expose VNC on a public interface or open port 5900 in the firewall. `-viewonly` prevents accidental interaction, and `-once` exits after you disconnect.

## Troubleshooting

| Symptom | Check |
|---|---|
| `health: FAILED`, `browser_launch` | Run `sudo /opt/akdh-vps/scripts/health-check.sh` and `tail /var/log/akdh-vps/worker.log`. Small VPSes need at least 1 GB RAM free. Try `configure-browser.sh --sandbox off` if the sandbox cannot start. |
| `server` not reachable | Check outbound HTTPS to the site with `curl -I https://datahub.akdwk.in/`, and check DNS and the firewall. |
| Not paired / `device_revoked` | Generate a new code on the website, then run `sudo akdh-vps pair --server https://… --code XXXX-XXXX --force`. |
| `clock_skew` | The worker compensates for drift automatically, but you should still install NTP (`timedatectl set-ntp true`). |
| Jobs fail with `domain_not_allowed` | Add the domain on the website (VPS Browser Manager → allowed domains). |
| Service status | systemd: `systemctl status akdh-vps-worker` and `journalctl -u akdh-vps-worker`. Containers: `supervisorctl status akdh-vps-worker`. |
| Browser update never runs | systemd: `systemctl status akdh-vps-browser-update.path`. Containers: check that `cron` is running and read `/var/log/akdh-vps-system/browser-update.log`. |

## Uninstall

```bash
sudo bash /opt/akdh-vps/scripts/uninstall-vps.sh --yes             # everything except Chrome
sudo bash /opt/akdh-vps/scripts/uninstall-vps.sh --yes --keep-data # keep config/credentials/state/logs
sudo bash /opt/akdh-vps/scripts/uninstall-vps.sh --yes --remove-chrome
```

Revoke the device on the website as well.

## Development and tests

```bash
cd vps
python3 -m venv .venv && .venv/bin/pip install -r requirements-dev.txt
.venv/bin/python -m pytest -q tests
```

The tests start a local **mock website** (`tests/mock_server.py`), which implements the VPS protocol and verifies signatures, nonces, tokens and rotation. They also start a **local test page server** (`tests/page_server.py`) with normal, redirect, off-allowlist redirect, slow, maps and CAPTCHA pages. Tests drive the **real browser**: Google Chrome if it is installed, otherwise Playwright Chromium (`.venv/bin/playwright install chromium`).

To run the worker against any server, for example a local backend on `http://127.0.0.1:PORT`, without root and without touching `/etc`:

```bash
export AKDH_VPS_HOME=/tmp/akdh-e2e          # -> $AKDH_VPS_HOME/etc/{config,credentials}.json, state/, log/
cd vps
python -m akdh_vps pair --server http://127.0.0.1:PORT --code XXXX-XXXX --name "VPS 1"
python -m akdh_vps run                       # Ctrl-C to stop
python -m akdh_vps status --json
```

Plain `http://` is accepted only for `localhost`, `127.0.0.1` and `::1`. If you run as root inside a container, add `--allow-root-for-tests` to `pair` and `run`. You can tune the following keys in `$AKDH_VPS_HOME/etc/config.json`:

- `pause_poll_seconds`
- `job_poll_seconds`
- `heartbeat_interval`
- `screenshot_format` (`jpeg` or `png`)
- `browser_channel` (`chrome` or `chromium`)

`AKDH_VPS_CONFIG_DIR`, `AKDH_VPS_STATE_DIR` and `AKDH_VPS_LOG_DIR` override single directories.
