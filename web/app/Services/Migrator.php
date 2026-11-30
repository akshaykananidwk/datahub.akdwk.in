<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Versioned migrations: database/migrations/NNNN_name.php each return an array of
 * SQL statements. Applied versions are tracked in `migrations` with a checksum.
 */
final class Migrator
{
    public function __construct(private string $dir = AKDH_ROOT . '/database/migrations')
    {
    }

    public function ensureTable(): void
    {
        DB::query('CREATE TABLE IF NOT EXISTS migrations (
            version VARCHAR(10) NOT NULL PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            checksum CHAR(64) NOT NULL,
            applied_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    /** @return array<string,array{version:string,name:string,file:string}> */
    public function available(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*.php') ?: [] as $f) {
            if (preg_match('/^(\d{4})_([a-z0-9_]+)\.php$/', basename($f), $m)) {
                $out[$m[1]] = ['version' => $m[1], 'name' => $m[2], 'file' => $f];
            }
        }
        ksort($out);
        return $out;
    }

    public function applied(): array
    {
        $this->ensureTable();
        return DB::column('SELECT version FROM migrations ORDER BY version');
    }

    public function pending(): array
    {
        $applied = array_flip($this->applied());
        return array_values(array_filter($this->available(), fn($m) => !isset($applied[$m['version']])));
    }

    /** Apply all pending migrations. Returns list of applied versions. */
    public function migrate(?callable $log = null): array
    {
        $done = [];
        foreach ($this->pending() as $m) {
            $statements = require $m['file'];
            if (!is_array($statements)) {
                throw new \RuntimeException("Migration {$m['version']} did not return statements");
            }
            foreach ($statements as $i => $sql) {
                try {
                    DB::pdo()->exec($sql);
                } catch (\PDOException $e) {
                    throw new \RuntimeException("Migration {$m['version']} statement #$i failed: " . $e->getMessage(), 0, $e);
                }
            }
            DB::insert('migrations', [
                'version' => $m['version'],
                'name' => $m['name'],
                'checksum' => hash_file('sha256', $m['file']),
                'applied_at' => date('Y-m-d H:i:s'),
            ]);
            $done[] = $m['version'] . '_' . $m['name'];
            $log && $log("Applied migration {$m['version']}_{$m['name']}");
        }
        return $done;
    }

    /** Cheap per-request check: number of migration files vs applied rows. */
    public static function hasPendingCached(): bool
    {
        static $result = null;
        if ($result !== null) {
            return $result;
        }
        $files = count(glob(AKDH_ROOT . '/database/migrations/*.php') ?: []);
        try {
            $applied = (int)DB::scalar('SELECT COUNT(*) FROM migrations');
        } catch (\Throwable) {
            return $result = false; // DB unreachable or not installed: handled elsewhere
        }
        return $result = $files > $applied;
    }

    public function currentVersion(): ?string
    {
        $a = $this->applied();
        return $a ? end($a) : null;
    }
}
