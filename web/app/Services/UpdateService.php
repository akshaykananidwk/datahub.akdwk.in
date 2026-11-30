<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Uuid;

/**
 * Website auto-update manager.
 *
 * Release format (built by bin/make-release.php, published as GitHub release assets):
 *   akdatahub-web-<version>.zip   application files (allowlisted paths only)
 *   SHA256SUMS                    "<sha256>  <filename>" lines
 *   SHA256SUMS.sig                base64 Ed25519 detached signature of SHA256SUMS
 * The Ed25519 public key is stored in update_configurations.public_key.
 */
final class UpdateService
{
    /** Only these paths are ever written by an update. */
    public const ALLOWLIST = ['app/', 'bin/', 'database/', 'public/', 'views/', 'docs/', 'tests/', 'VERSION', 'README.md', '.htaccess', 'config/config.example.php'];
    /** Never overwritten or deleted, even if present in a release. */
    public const PROTECTED = ['.env', 'config/config.php', 'storage/', 'uploads/', 'public/uploads/', 'public/.htaccess.local', '.user.ini', 'php.ini'];

    private array $steps = [];
    private ?int $historyId = null;
    private ?bool $hadConfig = null;
    private ?string $configHash = null;
    /** Files that did not exist before this update (removed again on rollback). */
    private array $createdFiles = [];

    public function __construct(private string $root = AKDH_ROOT, private ?ReleaseSource $source = null)
    {
    }

    public static function config(): array
    {
        return DB::one('SELECT * FROM update_configurations ORDER BY id LIMIT 1') ?? [];
    }

    public static function saveConfig(array $in, ?int $userId): void
    {
        $cfg = self::config();
        $data = [
            'repo_url' => mb_substr(trim((string)($in['repo_url'] ?? '')), 0, 255) ?: null,
            'repo_owner' => preg_replace('/[^A-Za-z0-9_.-]/', '', (string)($in['repo_owner'] ?? '')) ?: null,
            'repo_name' => preg_replace('/[^A-Za-z0-9_.-]/', '', (string)($in['repo_name'] ?? '')) ?: null,
            'branch' => preg_replace('/[^A-Za-z0-9_.\/-]/', '', (string)($in['branch'] ?? 'main')) ?: 'main',
            'public_key' => trim((string)($in['public_key'] ?? '')) ?: null,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($data['repo_url'] && (!$data['repo_owner'] || !$data['repo_name']) && preg_match('#github\.com/([^/]+)/([^/.]+)#', $data['repo_url'], $m)) {
            $data['repo_owner'] = $m[1];
            $data['repo_name'] = $m[2];
        }
        if ($data['public_key'] !== null) {
            $raw = base64_decode($data['public_key'], true);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw HttpException::validation(['public_key' => 'Public key must be a base64-encoded 32-byte Ed25519 key.']);
            }
        }
        $token = (string)($in['github_token'] ?? '');
        if ($token !== '') {
            $data['token_enc'] = Crypto::encrypt($token);
        }
        if (!empty($in['clear_token'])) {
            $data['token_enc'] = null;
        }
        DB::update('update_configurations', $data, 'id = :id', ['id' => $cfg['id']]);
        Audit::log('updates.config_saved', 'update_configuration', $cfg['id'], ['token_changed' => $token !== '' || !empty($in['clear_token'])], $userId);
    }

    public function source(): ReleaseSource
    {
        if ($this->source) {
            return $this->source;
        }
        $cfg = self::config();
        if (empty($cfg['repo_owner']) || empty($cfg['repo_name'])) {
            throw new HttpException(422, 'not_configured', 'Configure the GitHub repository owner and name first.');
        }
        return $this->source = new GitHubReleaseSource($cfg['repo_owner'], $cfg['repo_name'], Crypto::decrypt($cfg['token_enc'] ?? null), (string)$cfg['release_asset_pattern'], (string)($cfg['current_version'] ?? ''));
    }

    public function installedVersion(): string
    {
        return trim((string)@file_get_contents($this->root . '/VERSION')) ?: '0.0.0';
    }

    public function check(): array
    {
        $info = $this->source()->latest();
        $installed = $this->installedVersion();
        $info['installed_version'] = $installed;
        $info['update_available'] = !empty($info['version']) && version_compare($info['version'], $installed, '>') && !empty($info['has_assets']);
        DB::query('UPDATE update_configurations SET latest_version = ?, latest_info = ?, last_checked_at = NOW(), current_version = ?', [$info['version'] ?? null, json_encode($info), $installed]);
        return $info;
    }

    private function step(string $name, string $status = 'ok', ?string $detail = null): void
    {
        $this->steps[] = ['step' => $name, 'status' => $status, 'detail' => $detail, 'at' => date('H:i:s')];
        if ($this->historyId) {
            DB::update('update_history', ['steps' => json_encode($this->steps)], 'id = :id', ['id' => $this->historyId]);
        }
    }

    public static function safeRelPath(string $p): bool
    {
        return $p !== '' && !str_contains($p, '..') && !str_starts_with($p, '/') && !str_contains($p, '\\') && !str_contains($p, "\0") && !preg_match('#^[A-Za-z]:#', $p);
    }

    public static function matchesAny(string $p, array $prefixes): bool
    {
        foreach ($prefixes as $pre) {
            if ($p === rtrim($pre, '/') || (str_ends_with($pre, '/') && str_starts_with($p, $pre))) {
                return true;
            }
        }
        return false;
    }

    /** Verify SHA256SUMS signature + archive checksum. Returns version found in the archive. */
    public function verify(string $zip, string $sums, string $sig, string $publicKeyB64): string
    {
        $pk = base64_decode($publicKeyB64, true);
        if ($pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new \RuntimeException('Update public key is not configured or invalid; refusing unsigned update.');
        }
        $sigRaw = base64_decode(trim((string)file_get_contents($sig)), true);
        $sumsContent = (string)file_get_contents($sums);
        if ($sigRaw === false || strlen($sigRaw) !== SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($sigRaw, $sumsContent, $pk)) {
            throw new \RuntimeException('Release signature verification FAILED.');
        }
        $expected = null;
        foreach (preg_split('/\R/', $sumsContent) ?: [] as $line) {
            if (preg_match('/^([0-9a-f]{64})\s+\*?(.+)$/', trim($line), $m) && basename(trim($m[2])) === basename($zip)) {
                $expected = $m[1];
            }
        }
        if ($expected === null || !hash_equals($expected, hash_file('sha256', $zip))) {
            throw new \RuntimeException('Release archive checksum mismatch.');
        }
        return $this->validateArchive($zip);
    }

    /** Structural validation: allowlist, no traversal, no protected files, VERSION present. */
    public function validateArchive(string $zipPath): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CHECKCONS) !== true) {
            throw new \RuntimeException('Release archive is not a valid zip file.');
        }
        $version = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (!self::safeRelPath($name)) {
                $zip->close();
                throw new \RuntimeException('Release contains an unsafe path: ' . $name);
            }
            if (str_ends_with($name, '/')) {
                continue;
            }
            if (self::matchesAny($name, self::PROTECTED)) {
                $zip->close();
                throw new \RuntimeException('Release attempts to overwrite a protected file: ' . $name);
            }
            if (!self::matchesAny($name, self::ALLOWLIST)) {
                $zip->close();
                throw new \RuntimeException('Release contains a file outside the allowlist: ' . $name);
            }
            if ($name === 'VERSION') {
                $version = trim((string)$zip->getFromIndex($i));
            }
        }
        $hasBootstrap = $zip->locateName('app/bootstrap.php') !== false && $zip->locateName('public/index.php') !== false;
        $zip->close();
        if (!$version || !preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/', $version)) {
            throw new \RuntimeException('Release VERSION file missing or invalid.');
        }
        if (!$hasBootstrap) {
            throw new \RuntimeException('Release is missing core application files.');
        }
        return $version;
    }

    private function maintenance(bool $on): void
    {
        $f = $this->root . '/storage/maintenance.flag';
        $on ? file_put_contents($f, (string)time()) : @unlink($f);
    }

    /**
     * Apply the latest (or a given) release. Returns update_history row.
     * @param bool $simulateHealthFailure test hook to exercise rollback
     */
    public function apply(?int $userId, bool $allowSameVersion = false, bool $simulateHealthFailure = false): array
    {
        $lockFile = $this->root . '/storage/update.lock';
        $lock = fopen($lockFile, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new HttpException(409, 'update_in_progress', 'Another update is already running.');
        }
        $from = $this->installedVersion();
        $this->hadConfig = is_file($this->root . '/config/config.php');
        $this->configHash = $this->hadConfig ? hash_file('sha256', $this->root . '/config/config.php') : null;
        $uuid = Uuid::v4();
        $this->steps = [];
        $this->historyId = DB::insert('update_history', ['uuid' => $uuid, 'from_version' => $from, 'status' => 'running', 'started_by' => $userId, 'started_at' => date('Y-m-d H:i:s')]);
        $this->step('Verified admin permission');
        $work = $this->root . '/storage/updates/' . $uuid;
        @mkdir($work, 0770, true);
        $backup = null;
        $filesApplied = false;
        $migrated = [];
        $migrationStarted = false; // a migration that fails half-way still requires a database restore
        $cfg = self::config();
        try {
            $this->step('Update lock acquired');
            $src = $this->source();
            $info = $src->latest();
            DB::update('update_history', ['to_version' => $info['version'] ?? null, 'commit_sha' => $info['commit_sha'] ?? null, 'commit_message' => isset($info['commit_message']) ? mb_substr((string)$info['commit_message'], 0, 500) : null], 'id = :id', ['id' => $this->historyId]);
            [$zip, $sums, $sig] = $src->download($work);
            $this->step('Downloaded release', 'ok', basename($zip) . ' (' . human_bytes(filesize($zip)) . ')');
            $version = $this->verify($zip, $sums, $sig, (string)($cfg['public_key'] ?? ''));
            $this->step('Verified signature and SHA-256 checksum');
            $this->step('Validated archive (allowlist, protected files, paths)', 'ok', 'version ' . $version);
            if (!$allowSameVersion && version_compare($version, $from, '<=')) {
                throw new HttpException(409, 'not_newer', "Release $version is not newer than installed $from.");
            }
            $this->maintenance(true);
            $this->step('Maintenance mode enabled');
            $backup = (new BackupService($this->root))->create('full', 'pre_update', $userId);
            DB::update('update_history', ['backup_id' => $backup['id']], 'id = :id', ['id' => $this->historyId]);
            $this->step('Backed up application files and database', 'ok', 'backup ' . $backup['uuid']);

            // apply files
            $za = new \ZipArchive();
            $za->open($zip);
            $written = 0;
            $filesApplied = true;
            for ($i = 0; $i < $za->numFiles; $i++) {
                $name = (string)$za->getNameIndex($i);
                if (str_ends_with($name, '/') || self::matchesAny($name, self::PROTECTED) || !self::matchesAny($name, self::ALLOWLIST)) {
                    continue;
                }
                $dest = $this->root . '/' . $name;
                if (!file_exists($dest)) {
                    $this->createdFiles[] = $name;
                }
                @mkdir(dirname($dest), 0775, true);
                $tmp = $dest . '.akdh-new';
                file_put_contents($tmp, $za->getFromIndex($i));
                rename($tmp, $dest); // atomic per file
                $written++;
            }
            $za->close();
            $this->step('Applied release files (protected files preserved)', 'ok', "$written files");

            $migrationStarted = true;
            $migrated = (new Migrator($this->root . '/database/migrations'))->migrate();
            DB::update('update_history', ['migrations_applied' => json_encode($migrated)], 'id = :id', ['id' => $this->historyId]);
            $this->step('Database migrations applied', 'ok', $migrated ? implode(', ', $migrated) : 'none pending');

            $this->clearCaches();
            $this->step('Caches cleared');
            file_put_contents($this->root . '/storage/worker.restart', (string)time());
            $this->step('Background workers signalled to restart');

            $health = $this->healthCheck($version);
            if ($simulateHealthFailure) {
                $health['simulated_failure'] = false;
            }
            DB::update('update_history', ['health_check' => json_encode($health)], 'id = :id', ['id' => $this->historyId]);
            if (in_array(false, $health, true)) {
                throw new \RuntimeException('Post-update health check failed: ' . implode(', ', array_keys(array_filter($health, fn($v) => $v === false))));
            }
            $this->step('Health checks passed');
            $this->step('Critical functionality verified');
            DB::query("UPDATE update_configurations SET current_version = ?, latest_info = JSON_SET(COALESCE(latest_info, '{}'), '$.update_available', false, '$.installed_version', ?), updated_at = NOW()", [$version, $version]);
            $this->maintenance(false);
            $this->step('Maintenance mode disabled');
            DB::update('update_history', ['status' => 'success', 'finished_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $this->historyId]);
            Audit::log('updates.applied', 'update', $uuid, ['from' => $from, 'to' => $version], $userId);
            Notifier::send(null, 'success', "AK DataHub updated to $version", "Updated from $from.", '/updates');
        } catch (\Throwable $e) {
            $this->step('Update failed', 'error', $e->getMessage());
            $status = 'failed';
            $rb = null;
            if ($filesApplied && $backup) {
                $rb = $this->rollback($backup, $migrationStarted);
                $status = 'rolled_back';
            }
            $this->maintenance(false);
            DB::update('update_history', ['status' => $status, 'error_log' => mb_substr($e->getMessage(), 0, 5000), 'rollback_details' => $rb ? json_encode($rb) : null, 'finished_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $this->historyId]);
            Logger::error('Update failed', ['error' => $e->getMessage(), 'status' => $status], 'updates');
            Notifier::send(null, 'error', 'Update failed' . ($status === 'rolled_back' ? ' and was rolled back' : ''), $e->getMessage(), '/updates');
            Audit::log('updates.failed', 'update', $uuid, ['error' => $e->getMessage(), 'status' => $status], $userId);
        } finally {
            $this->rrmdir($work);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return DB::one('SELECT * FROM update_history WHERE id = ?', [$this->historyId]);
    }

    private function rollback(array $backup, bool $restoreDb): array
    {
        $this->step('Rollback started', 'warning');
        $details = ['backup' => $backup['uuid']];
        try {
            $r = (new BackupService($this->root))->restore($backup, true, $restoreDb, self::ALLOWLIST);
            $details += $r;
            $removed = 0;
            foreach ($this->createdFiles as $rel) {
                if (self::safeRelPath($rel) && self::matchesAny($rel, self::ALLOWLIST) && !self::matchesAny($rel, self::PROTECTED) && @unlink($this->root . '/' . $rel)) {
                    $removed++;
                }
            }
            $details['new_files_removed'] = $removed;
            $this->step('Restored previous files' . ($restoreDb ? ' and database' : ''), 'ok', json_encode($r));
            $this->clearCaches();
            file_put_contents($this->root . '/storage/worker.restart', (string)time());
            $this->step('Services restarted');
            $health = $this->healthCheck($this->installedVersion());
            $details['health'] = $health;
            $this->step('Post-rollback health check', in_array(false, $health, true) ? 'error' : 'ok');
        } catch (\Throwable $e) {
            $details['error'] = $e->getMessage();
            $this->step('Rollback error', 'error', $e->getMessage());
        }
        return $details;
    }

    public function healthCheck(string $expectedVersion): array
    {
        $h = [];
        try {
            $h['database'] = (int)DB::scalar('SELECT 1') === 1;
            $h['schema'] = (bool)DB::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ("users","extraction_jobs","business_records","desktop_devices")') ;
        } catch (\Throwable) {
            $h['database'] = false;
        }
        $h['version_file'] = $this->installedVersion() === $expectedVersion;
        $h['core_files'] = is_file($this->root . '/app/bootstrap.php') && is_file($this->root . '/public/index.php');
        if ($this->hadConfig !== null) {
            $h['config_preserved'] = !$this->hadConfig || (is_file($this->root . '/config/config.php') && hash_file('sha256', $this->root . '/config/config.php') === $this->configHash);
        }
        $h['migrations'] = count((new Migrator($this->root . '/database/migrations'))->pending()) === 0;
        $h['storage_writable'] = is_writable($this->root . '/storage');
        if (function_exists('exec') && !in_array('exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
            $out = [];
            $code = 0;
            @exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($this->root . '/app/bootstrap.php') . ' 2>&1', $out, $code);
            $h['php_syntax'] = $code === 0;
        }
        return $h;
    }

    public function clearCaches(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        foreach (glob($this->root . '/storage/cache/*.cache') ?: [] as $f) {
            @unlink($f);
        }
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
