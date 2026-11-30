<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Uuid;

/**
 * Application file + database backups. Archives are encrypted at rest with
 * XChaCha20-Poly1305 (libsodium secretstream) using a key derived from the app key.
 */
final class BackupService
{
    /** Directories/files never included in file backups (large or regenerable). */
    private const EXCLUDE = ['storage/backups', 'storage/exports', 'storage/updates', 'storage/tmp', 'storage/cache', 'storage/screenshots', '.git', 'node_modules'];

    public function __construct(private string $root = AKDH_ROOT)
    {
    }

    public function dir(): string
    {
        return $this->root . '/storage/backups';
    }

    public function create(string $type = 'full', string $reason = 'manual', ?int $userId = null): array
    {
        if (!in_array($type, ['files', 'database', 'full'], true)) {
            throw HttpException::validation(['type' => 'Invalid backup type']);
        }
        $uuid = Uuid::v4();
        $encrypt = Settings::bool('backup.encrypt', true);
        $id = DB::insert('backups', ['uuid' => $uuid, 'type' => $type, 'reason' => $reason, 'app_version' => trim((string)@file_get_contents($this->root . '/VERSION')), 'encrypted' => $encrypt ? 1 : 0, 'status' => 'running', 'created_by' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        $dir = $this->dir() . '/' . $uuid;
        @mkdir($dir, 0770, true);
        try {
            $filesPath = $dbPath = null;
            $size = 0;
            $sums = [];
            if ($type === 'files' || $type === 'full') {
                $zip = $dir . '/files.zip';
                $this->zipFiles($zip);
                $filesPath = $this->finalize($zip, $encrypt);
                $size += filesize($filesPath);
                $sums[] = hash_file('sha256', $filesPath);
            }
            if ($type === 'database' || $type === 'full') {
                $sql = $dir . '/database.sql';
                DbDumper::dump($sql);
                $dbPath = $this->finalize($sql, $encrypt);
                $size += filesize($dbPath);
                $sums[] = hash_file('sha256', $dbPath);
            }
            DB::update('backups', [
                'files_path' => $filesPath ? $this->rel($filesPath) : null, 'db_path' => $dbPath ? $this->rel($dbPath) : null,
                'size_bytes' => $size, 'sha256' => implode(',', $sums), 'status' => 'completed',
            ], 'id = :id', ['id' => $id]);
            Audit::log('backup.created', 'backup', $uuid, ['type' => $type, 'reason' => $reason]);
            $this->enforceRetention();
            return DB::one('SELECT * FROM backups WHERE id = ?', [$id]);
        } catch (\Throwable $e) {
            DB::update('backups', ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)], 'id = :id', ['id' => $id]);
            throw $e;
        }
    }

    private function finalize(string $plain, bool $encrypt): string
    {
        if (!$encrypt) {
            return $plain;
        }
        Crypto::encryptFile($plain, $plain . '.enc');
        unlink($plain);
        return $plain . '.enc';
    }

    private function rel(string $abs): string
    {
        return substr($abs, strlen($this->root) + 1);
    }

    private function zipFiles(string $zipPath): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create backup archive');
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($this->root) + 1));
            foreach (self::EXCLUDE as $ex) {
                if ($rel === $ex || str_starts_with($rel, $ex . '/')) {
                    continue 2;
                }
            }
            if ($file->isDir()) {
                $zip->addEmptyDir($rel);
            } elseif ($file->isFile() && $file->isReadable()) {
                $zip->addFile($file->getPathname(), $rel);
            }
        }
        $zip->close();
    }

    /** Decrypt a stored artifact to a temporary plain file. */
    public function plainCopy(string $relPath): string
    {
        $abs = $this->root . '/' . $relPath;
        if (!is_file($abs)) {
            throw new \RuntimeException('Backup artifact missing: ' . basename($relPath));
        }
        if (!str_ends_with($abs, '.enc')) {
            return $abs;
        }
        $tmp = $this->root . '/storage/tmp/restore-' . bin2hex(random_bytes(6));
        @mkdir(dirname($tmp), 0770, true);
        Crypto::decryptFile($abs, $tmp);
        return $tmp;
    }

    /**
     * Restore a backup. $onlyPaths restricts file restore to given top-level prefixes
     * (used by update rollback). Protected files in storage/ are never touched.
     */
    public function restore(array $backup, bool $files = true, bool $database = true, ?array $onlyPaths = null): array
    {
        $report = [];
        if ($files && $backup['files_path']) {
            $zipFile = $this->plainCopy($backup['files_path']);
            $zip = new \ZipArchive();
            if ($zip->open($zipFile) !== true) {
                throw new \RuntimeException('Backup archive is corrupt');
            }
            $count = 0;
            $inBackup = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $inBackup[(string)$zip->getNameIndex($i)] = true;
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                if (str_ends_with($name, '/') || !UpdateService::safeRelPath($name) || str_starts_with($name, 'storage/')) {
                    continue;
                }
                if ($onlyPaths !== null && !UpdateService::matchesAny($name, $onlyPaths)) {
                    continue;
                }
                $dest = $this->root . '/' . $name;
                @mkdir(dirname($dest), 0775, true);
                file_put_contents($dest, $zip->getFromIndex($i));
                $count++;
            }
            $zip->close();
            if ($onlyPaths !== null) {
                // point-in-time restore: application files that did not exist when the backup
                // was taken (e.g. added by a later release) are removed. Protected paths are never touched.
                $removed = 0;
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($this->root) + 1));
                    if ($f->isFile() && !isset($inBackup[$rel]) && UpdateService::matchesAny($rel, $onlyPaths)
                        && !UpdateService::matchesAny($rel, UpdateService::PROTECTED) && !str_starts_with($rel, 'storage/')
                        && !str_ends_with($rel, '.akdh-new') && @unlink($f->getPathname())) {
                        $removed++;
                    }
                }
                $report['files_removed'] = $removed;
            }
            if ($zipFile !== $this->root . '/' . $backup['files_path']) {
                @unlink($zipFile);
            }
            $report['files_restored'] = $count;
        }
        if ($database && $backup['db_path']) {
            $sql = $this->plainCopy($backup['db_path']);
            $report['statements'] = DbDumper::restore($sql);
            // the dump was taken while this backup's own row still said "running";
            // put the completed record back so the backup stays usable after the restore
            $row = array_intersect_key($backup, array_flip(['id', 'uuid', 'type', 'reason', 'app_version', 'files_path', 'db_path', 'size_bytes', 'sha256', 'encrypted', 'status', 'error', 'created_by', 'created_at']));
            DB::query('DELETE FROM backups WHERE id = ?', [$backup['id']]);
            DB::insert('backups', $row);
            if ($sql !== $this->root . '/' . $backup['db_path']) {
                @unlink($sql);
            }
        }
        DB::query('UPDATE backups SET restored_at = NOW() WHERE id = ?', [$backup['id']]);
        Audit::log('backup.restored', 'backup', $backup['uuid'], $report);
        return $report;
    }

    public function delete(array $backup): void
    {
        foreach (['files_path', 'db_path'] as $k) {
            if ($backup[$k]) {
                @unlink($this->root . '/' . $backup[$k]);
            }
        }
        @rmdir($this->dir() . '/' . $backup['uuid']);
        DB::query('UPDATE backups SET deleted_at = NOW() WHERE id = ?', [$backup['id']]);
        Audit::log('backup.deleted', 'backup', $backup['uuid']);
    }

    public function enforceRetention(): void
    {
        $keep = max(2, (int)Settings::get('backup.retention', 10));
        $old = DB::all('SELECT * FROM backups WHERE deleted_at IS NULL AND status = "completed" AND reason <> "pre_update" ORDER BY id DESC LIMIT 1000 OFFSET ' . $keep);
        foreach ($old as $b) {
            $this->delete($b);
        }
        // keep the 3 most recent pre-update backups for rollback
        foreach (DB::all('SELECT * FROM backups WHERE deleted_at IS NULL AND status = "completed" AND reason = "pre_update" ORDER BY id DESC LIMIT 1000 OFFSET 3') as $b) {
            $this->delete($b);
        }
    }
}
