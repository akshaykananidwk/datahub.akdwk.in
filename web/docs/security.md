# Security

| Area | Control | Where |
|---|---|---|
| Transport | HTTPS enforced (`security.force_https`, HSTS via `.htaccess`); agent refuses non-HTTPS except loopback | `public/index.php`, `public/.htaccess`, agent `config.py` |
| SQL injection | PDO prepared statements everywhere, emulation off; identifiers validated; sort columns allow-listed; LIKE wildcards escaped | `Core/DB.php`, `Services/RecordQuery.php` |
| XSS | All output through `e()`; strict CSP `script-src 'self'` (no inline scripts); Markdown renderer escapes HTML and unsafe links | `helpers.php`, `Core/Response.php` |
| CSRF | Per-session token on every state-changing form and AJAX call (`X-CSRF-Token`); SameSite=Lax cookies | `Core/Csrf.php`, `Core/Middleware.php` |
| Passwords | `password_hash()` (bcrypt, auto-rehash); min 10 chars with letters + digits; timing-equalised unknown-user path | `Core/Auth.php` |
| Login protection | IP rate limit (20 / 15 min), lockout after 5 failures for 15 min, audit of failures | `Core/Auth.php`, `Core/RateLimiter.php` |
| Sessions | HttpOnly, SameSite, Secure on HTTPS, strict mode, ID regeneration on login, idle timeout, invalidated on password change | `Core/Session.php` |
| RBAC | Permission middleware on every route; only Super Admin can grant Super Admin; users cannot edit their own roles/status | `routes.php`, `AdminController` |
| API tokens | Random 256-bit tokens, stored as HMAC-SHA256 hashes; 1 h access / 30 d refresh; rotation with reuse detection | `Core/Auth.php`, `AuthApi.php` |
| Device auth | One-time pairing codes (10 min, hashed, rate limited); per-device access/refresh tokens with rotation and theft detection; HMAC-SHA256 request signatures over method, path, timestamp, nonce and body hash; ±300 s clock window; nonce replay table; instant revocation | `Services/DeviceAuth.php`, `DeviceService.php` |
| Agent trust | Server re-normalises every submitted record, enforces DEMO/LIVE from the provider, ignores items outside the leased batch, rejects devices that do not own the job | `JobService::submitResults` |
| Secrets at rest | GitHub token, Google key and device signing secrets encrypted with XSalsa20-Poly1305 (libsodium) using keys derived from `app.key`; never rendered (masked) and redacted from logs/audit | `Core/Crypto.php`, `Core/Audit.php` |
| Desktop credentials | Stored only in Windows Credential Manager (DPAPI) via `keyring`; no admin token or DB credential exists in the EXE | `desktop/akdatahub_agent/credentials.py` |
| File uploads | Size limits, extension + MIME (finfo) checks, stored outside web root, never executed | `ExtractionController::mockImport`, `SystemController::uploadUpdate` |
| Downloads | Exports in `storage/` (not web-accessible), per-user, hashed expiring tokens, formula-injection neutralised | `ExportService.php` |
| Backups | XChaCha20-Poly1305 secretstream encryption, tamper/truncation detection | `Crypto::encryptFile` |
| Updates | Ed25519-signed `SHA256SUMS`, checksum verification, allowlist, protected files, path traversal checks, automatic rollback | `UpdateService.php` |
| Errors | Generic message + reference ID to users; details only in `storage/logs` and System Logs | `Core/ErrorHandler.php` |
| Audit | Logins, failures, permission denials, job/device/user/settings/backup/update actions with IP and user agent | `Core/Audit.php` |
| Headers | CSP, X-Content-Type-Options, X-Frame-Options, Referrer-Policy, Permissions-Policy | `Core/Response.php` |

## Operational recommendations
- Keep `config/config.php` (contains `app.key`) backed up offline; losing it makes encrypted secrets and backups unrecoverable.
- Keep the release signing secret key offline or only in the `AKDH_RELEASE_KEY` CI secret.
- Point the web server document root at `web/public/`.
- Run the worker as a non-root user.
