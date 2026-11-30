# Backup & Restore

## What is backed up
- **Files**: the whole application directory including `config/config.php`, excluding `storage/backups`, `storage/exports`, `storage/updates`, `storage/tmp`, `storage/cache`.
- **Database**: a pure-PHP logical dump of every table (no `mysqldump` needed).

Both artifacts are encrypted (XChaCha20-Poly1305 secretstream, key derived from `app.key`) unless encryption is disabled in System Settings. They live in `storage/backups/<uuid>/`.

## Creating backups
- **Backup Manager → Create backup**: full, database only or files only; optionally in the background worker.
- **Automatic**: every update takes a full `pre_update` backup; every restore first takes a `pre_restore` backup.
- **Scheduled**: enable *scheduled backup* (daily) in System Settings → Scheduled tasks.

Retention: the newest *N* manual/scheduled backups (setting `backup.retention`, default 10) plus the latest 3 pre-update backups.

## Restoring
Backup Manager → *Restore…* → tick Files and/or Database → type `RESTORE`. File restores only write allowlisted application paths and never touch `storage/`. Database restores replace all tables (tables not in the dump are dropped).

## Off-site copies
Download the encrypted `.enc` artifacts and keep them with an offline copy of `config/config.php` — the key is required to decrypt. Manual decryption on another machine:

```php
<?php // php -r with the app bootstrap loaded and the same config/config.php
App\Core\Crypto::decryptFile('database.sql.enc', 'database.sql');
App\Services\DbDumper::restore('database.sql');
```
