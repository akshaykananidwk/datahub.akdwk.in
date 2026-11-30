# AK DataHub Desktop Agent

A Windows desktop worker for [datahub.akdwk.in](https://datahub.akdwk.in). It pairs with
the website once and then runs in the background. It claims processing jobs, normalises the
records in memory, and submits the results. A heartbeat reports health and receives remote
commands, and the agent can update itself with signed installers.

The binding contract with the website is [`docs/AGENT_PROTOCOL.md`](../docs/AGENT_PROTOCOL.md).

## Layout

```
desktop/
  akdatahub_agent/          the agent package
    main.py, __main__.py    CLI / entry point (GUI by default, --headless, --pair, --wipe-credentials)
    version.py              __version__ = "1.0.0"
    config.py               non-secret settings (JSON in %APPDATA%\AKDataHub\config.json)
    credentials.py          secrets in the OS credential store via keyring (Windows Credential Manager / DPAPI)
    signing.py              HMAC-SHA256 request signing (protocol section 3)
    api_client.py           signed HTTP client: refresh/rotation, revocation, 429, backoff, TLS verification
    processor.py            pure normalisation rules (protocol section 5)
    worker.py               claim -> lease -> process -> submit loop
    heartbeat.py            heartbeat + command execution/acks + reconnect loop
    runtime.py              orchestrator shared by GUI and headless mode
    status.py               thread-safe status object read by the UI
    updater_client.py       update check / download / verify / hand-over to the updater
    update_verify.py        SHA-256 + Ed25519 verification (shared with the updater)
    update_keys.py          embedded release public key
    startup.py              HKCU\...\Run "start with Windows"
    single_instance.py      one agent per user (avoids refresh-token races)
    logging_setup.py        rotating log file with secret redaction
    sysinfo.py              CPU/RAM metrics, OS string, machine fingerprint
    ui/                     PySide6 window, dialogs, tray, QSS theme, icon painter
  updater/akdh_updater.py   separate updater program (verify, back up, install, roll back)
  build/                    PyInstaller specs, Inno Setup script, build.ps1
  tools/                    gen_keypair.py, sign_release.py
  assets/                   icon.png / icon.ico (+ make_icon.py to regenerate)
  tests/                    pytest suite incl. a mock server implementing the protocol
```

## Requirements

* Windows 10/11 x64, Python 3.12+ (to run from source or to build)
* `pip install -r requirements.txt` (PySide6-Essentials, requests, psutil, keyring, cryptography)
* `pip install -r requirements-dev.txt` for tests
* For the installer: [Inno Setup 6.3+](https://jrsoftware.org/isinfo.php) (`choco install innosetup`)

`requirements.txt` uses **PySide6-Essentials**. It has the same `PySide6` import name as the
full PySide6 package but leaves out the large add-on modules, such as WebEngine, so the
installer is much smaller. Install the full `PySide6` package instead if you prefer it.

## Running from source

```powershell
cd desktop
python -m venv .venv; .\.venv\Scripts\Activate.ps1
pip install -r requirements.txt -r requirements-dev.txt

python -m akdatahub_agent                 # GUI (pairing dialog opens if not paired)
python -m akdatahub_agent --minimized     # GUI, start in the system tray
python -m akdatahub_agent --pair ABCD-EFGH --server https://datahub.akdwk.in --name Office-PC-1
python -m akdatahub_agent --headless      # heartbeat + worker, no GUI (Ctrl+C to stop)
python -m akdatahub_agent --pair ABCD-EFGH --server https://datahub.akdwk.in --name PC --headless
python -m akdatahub_agent --wipe-credentials
```

The installed `AKDataHubAgent.exe` takes the same arguments. Run it from a console to see the
CLI output, because the windowed exe attaches to the parent console.

Exit codes: `0` ok, `1` pairing/wipe failed, `2` not paired (headless), `3` credentials became
invalid (re-pair required), `4` another instance is already running.

### Pairing

1. On the website open **Desktop Agents → Generate Pairing Code**. The code is valid for 10 minutes.
2. In the agent click **Pair device**, or use `--pair`. Enter the server URL, the code
   (`XXXX-XXXX`, the hyphen is optional) and a device name.
3. The access token, refresh token, signing secret and device id are stored **only** in the
   Windows Credential Manager.

**Unpair (Disconnect)** stops the agent and deletes the local credentials. Revoke the device
on the website as well. If the server reports `device_revoked`, or rejects a token refresh,
the agent wipes its credentials and shows *Re-pair required*.

### Settings

`%APPDATA%\AKDataHub\config.json` holds: `server_url`, `device_name`, `run_at_startup`,
`start_minimized`, `minimize_to_tray`, `heartbeat_interval`. The server can change the
heartbeat interval through `next_heartbeat_seconds`. You can change the server URL only while
the device is unpaired. Logs go to `%APPDATA%\AKDataHub\logs\agent.log` (rotating, 5 x 1 MB).
The updater writes `updater.log` and `installer.log` there, and keeps its history in
`%APPDATA%\AKDataHub\update_history.json`.

## Tests

```bash
cd desktop
QT_QPA_PLATFORM=offscreen python -m pytest -q        # PowerShell: $env:QT_QPA_PLATFORM="offscreen"
```

The suite starts `tests/mock_server.py`, a threaded `http.server` that implements the
protocol. It covers:

* signature, timestamp-window and nonce-replay checks
* refresh rotation with reuse detection
* revocation
* the job engine
* fault injection for 5xx and 429 errors

The tests cover the signing known vectors (verified independently with `openssl`), all
processor rules, the API client flows, the worker end to end (complete, pause, cancel, fail,
outage, restart, revocation), heartbeat commands and reconnects, update verification (tampered
file, wrong key), the updater's backup, install and rollback steps, the release tools, a
subprocess `--pair --headless` run and an offscreen UI smoke test. On Linux, Qt needs
`libegl1` for the offscreen platform.

## Building the EXEs and the installer (Windows)

```powershell
cd desktop
.\build\build.ps1 -InstallDeps                                  # tests, PyInstaller, Inno Setup
.\build\build.ps1 -SigningKeyFile C:\keys\release_signing_key.pem  # + embed public key + sign
.\build\build.ps1 -UpdatePublicKey <base64> -SkipTests            # embed a key without signing
```

Outputs:

* `dist\AKDataHubAgent\AKDataHubAgent.exe`: windowed, one-folder build (`build/agent.spec`)
* `dist\akdh_updater.exe`: console-less one-file build (`build/updater.spec`)
* `dist\installer\AKDataHubAgentSetup-<version>.exe`, plus `SHA256SUMS`, plus `.sig.json` when signed

What the installer (`build/installer.iss`) does:

* installs to `{autopf}\AKDataHub`. That is a per-user install under
  `%LOCALAPPDATA%\Programs\AKDataHub` by default, so no UAC prompt appears and silent
  self-updates work. An all-users install under Program Files can be chosen in the dialog.
* adds a Start menu entry, an optional desktop icon, and an optional *Start with Windows*
  task (an `HKCU\...\Run` value).
* removes the Run value on uninstall, then offers to delete the stored credentials (it runs
  `AKDataHubAgent.exe --wipe-credentials`) and the settings and logs.

### CI

`.github/workflows/desktop-build.yml` runs on `windows-latest`. It sets up Python 3.12 and
installs the requirements plus PyInstaller. Then it runs the tests, installs Inno Setup with
choco, runs `build.ps1` and uploads the installer as an artifact. On a tag `agent-vX.Y.Z` it
also checks that the tag matches `version.py`, and publishes a GitHub release with the
installer, `SHA256SUMS` and the signature JSON.

If the repository secret `AGENT_SIGNING_KEY` (the PEM private key) is set, the build derives
the public key from it, embeds that key in both exes and signs the installer. Without the
secret, the build still succeeds but **self-update is disabled** in that build.

## Release signing and publishing an update

1. Run this once, offline: `python tools/gen_keypair.py --out release_signing_key.pem`. It
   prints `public_key_b64`. Store the PEM safely, for example as the `AGENT_SIGNING_KEY` CI
   secret, and never commit it. `*.pem` is git-ignored.
2. Build with the key, either through CI or with `build.ps1 -SigningKeyFile`. Or sign an
   existing installer:
   `python tools/sign_release.py --key release_signing_key.pem --file dist\installer\AKDataHubAgentSetup-1.1.0.exe --version 1.1.0`
   The output is JSON: `{"file", "version", "sha256", "signature", "public_key"}`.
3. Upload the installer to an HTTPS URL. Enter `version`, `download_url`, `sha256` and
   `signature` on the website, which serves them from `GET /agent/updates/latest`.

The signature is Ed25519 over the lowercase SHA-256 hex string (protocol section 6).

### Update flow

1. **Check.** The agent calls the signed `GET /agent/updates/latest?current=<version>`. It only
   accepts versions that are strictly newer.
2. **Download and verify.** The installer is downloaded over HTTPS to a new temp directory.
   The agent checks its SHA-256 and its Ed25519 signature against the public key embedded at
   build time.
3. **Hand over.** The agent stops its worker, copies `akdh_updater.exe` into the temp
   directory, launches it detached and exits. The installer can then replace every file,
   because neither exe is running from the install directory.
4. **Install.** The updater:
   * waits for the agent PID to exit
   * verifies SHA-256 and the signature again
   * copies the app directory to `<app-dir>.bak`
   * runs `setup.exe /VERYSILENT /SUPPRESSMSGBOXES /NORESTART /SP- /DIR=<app-dir>`
   * checks that `AKDataHubAgent.exe` exists and that `version.txt` shows the expected version
5. **Finish.** If anything failed, the updater restores the backup. It records the result in
   `update_history.json` and relaunches the agent (`--minimized`).

A *Check for updates* button runs the same flow and asks for confirmation first. The
`check_update` server command runs it without asking.

## Security notes

* **Secrets** (`access_token`, `refresh_token`, `signing_secret`, `device_id`) are stored only
  in the Windows Credential Manager through `keyring`, protected by DPAPI for the logged-in
  user, one entry per secret (`AKDataHub Desktop Agent/<name>`). They are never written to
  files or logs. `MemorySecretBackend` exists only for tests and is never selected
  automatically.
* **No business data on disk.** Leased records exist only in memory during one batch. The UI
  shows only status, job name and progress. Logs contain counts and identifiers, never
  records. A redaction filter masks bearer tokens and token-like strings as a second line of
  defence.
* **Transport.** HTTPS only, and `verify=True` on every request. Plain HTTP is accepted only
  for `localhost`/`127.0.0.1`, for development and tests. Redirects are not followed for API
  calls, and download redirects must stay on HTTPS.
* **Signed requests.** HMAC-SHA256 over `METHOD\nPATH\nTIMESTAMP\nNONCE\nBODY_SHA256`. The
  path is relative to `/api/v1` and includes the query string. Every attempt, including each
  retry, uses a fresh 16-byte CSPRNG nonce and timestamp. The agent tracks the clock offset
  from `server_time`, and retries once after `clock_skew`.
* **Token rotation is single-flight.** Concurrent `token_expired` responses cause exactly one
  refresh, because reusing a rotated refresh token makes the server revoke the device. A
  single-instance lock stops two agents from sharing the same credentials.
* **Updates.** Nothing is installed unless both the SHA-256 and the Ed25519 signature verify,
  and the updater checks them again just before it runs the installer. The public key is
  compiled into the build. It deliberately cannot be overridden from the user-writable config.
  A build without a key refuses every update.
* **Startup.** The agent uses a per-user `HKCU\Software\Microsoft\Windows\CurrentVersion\Run`
  value named `AKDataHubAgent`, and no admin rights are needed.

## How the protocol rules are interpreted

These cases are not spelled out in the protocol. The agent handles them as follows:

* Empty strings after trimming become `null`, except `name`: an empty name fails the item
  with `missing_name`.
* Title Case upper-cases a letter at the start of a word, after a space, `-`, `/` or `(`. It
  does not upper-case after an apostrophe, so `o'reilly's` becomes `O'reilly's`.
* `phone`: the digits are extracted. A leading `91` is removed from 12 digits, and a leading
  `0` from 11 digits. If 10 digits remain and they do not start with `0`, the number is
  formatted as `+91 XXXXX XXXXX`. Anything else stays as-is, with whitespace collapsed.
* `rating` is rounded half up, so `4.25` becomes `4.3`. A rating that cannot be parsed
  becomes `null`.
* A missing or unparseable `review_count` becomes `0`.
* `data_type` is copied byte-for-byte. It is not trimmed and never upgraded.
* Only the documented result fields are sent. Unknown input fields are dropped.
* A 401 other than a signature, clock or replay error triggers at most one refresh-and-retry.
  This covers `invalid_token` responses from a request that raced another thread's rotation.
  A refresh rejected with any 4xx wipes the credentials and requires re-pairing.
* Network outages and 5xx/429 responses never fail a job. The worker waits and continues. If
  the server releases the job meanwhile (404/409/410), the agent drops the job. Other API
  errors fail the job after 3 consecutive attempts, through `/log` and `/fail`.
* A server-side `paused` keeps the job claimed and polls every 10 s, reporting
  `worker_status` `busy`. A local pause, from the UI, the tray or the `pause_worker` command,
  stops leasing after the current batch and reports `paused`.
* `restart_worker` drops the in-memory state of the current job and claims again. The server
  hands back the job that is locked to the device.
* `disconnect` is acked first, and then the credentials are wiped.
* `heartbeat.last_error` is sent once, then cleared. The UI keeps its notification list.
