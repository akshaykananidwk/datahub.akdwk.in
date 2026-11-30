<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use PDO;

/**
 * Pure-PHP logical MySQL dump/restore (no mysqldump binary needed on shared hosting).
 * Statements are separated by a sentinel line so restore never has to parse SQL.
 */
final class DbDumper
{
    public const SEP = "\n-- AKDH-STMT-END\n";

    public static function dump(string $file, array $skipDataFor = ['rate_limits', 'device_nonces']): array
    {
        $fh = fopen($file, 'wb');
        if (!$fh) {
            throw new \RuntimeException('Cannot write database dump');
        }
        fwrite($fh, '-- AK DataHub database dump ' . date('c') . self::SEP);
        fwrite($fh, 'SET FOREIGN_KEY_CHECKS=0' . self::SEP);
        $tables = DB::column('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"');
        $rowsTotal = 0;
        $pdo = DB::pdo();
        foreach ($tables as $t) {
            DB::assertIdentifier($t);
            $create = DB::one("SHOW CREATE TABLE `$t`");
            fwrite($fh, "DROP TABLE IF EXISTS `$t`" . self::SEP);
            fwrite($fh, $create['Create Table'] . self::SEP);
            if (in_array($t, $skipDataFor, true)) {
                continue;
            }
            $stmt = $pdo->query("SELECT * FROM `$t`", PDO::FETCH_ASSOC);
            $buf = [];
            $cols = null;
            while ($row = $stmt->fetch()) {
                $cols ??= '`' . implode('`,`', array_keys($row)) . '`';
                $buf[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row)) . ')';
                $rowsTotal++;
                if (count($buf) >= 200) {
                    fwrite($fh, "INSERT INTO `$t` ($cols) VALUES " . implode(',', $buf) . self::SEP);
                    $buf = [];
                }
            }
            if ($buf) {
                fwrite($fh, "INSERT INTO `$t` ($cols) VALUES " . implode(',', $buf) . self::SEP);
            }
        }
        fwrite($fh, 'SET FOREIGN_KEY_CHECKS=1' . self::SEP);
        fclose($fh);
        return ['tables' => count($tables), 'rows' => $rowsTotal];
    }

    /** Restore a dump. Tables that exist now but are absent from the dump (e.g. created by a failed migration) are dropped. */
    public static function restore(string $file, bool $dropExtraTables = true): int
    {
        $seen = [];
        $fh = fopen($file, 'rb');
        if (!$fh) {
            throw new \RuntimeException('Cannot read database dump');
        }
        $pdo = DB::pdo();
        $buffer = '';
        $n = 0;
        $sepTrim = trim(self::SEP);
        while (($line = fgets($fh)) !== false) {
            if (rtrim($line, "\r\n") === $sepTrim) {
                $sql = trim($buffer);
                $buffer = '';
                if ($sql !== '' && !str_starts_with($sql, '-- AK DataHub')) {
                    if (preg_match('/^DROP TABLE IF EXISTS `([A-Za-z0-9_]+)`$/', $sql, $m)) {
                        $seen[$m[1]] = true;
                    }
                    $pdo->exec($sql);
                    $n++;
                }
                continue;
            }
            $buffer .= $line;
        }
        fclose($fh);
        if ($dropExtraTables && $seen) {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach (DB::column('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"') as $t) {
                if (!isset($seen[$t])) {
                    DB::assertIdentifier($t);
                    $pdo->exec("DROP TABLE `$t`");
                }
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        return $n;
    }
}
