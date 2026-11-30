<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/** Builds the filtered business_records query shared by Data Management and Export. */
final class RecordQuery
{
    public const SORTABLE = ['name', 'category_name', 'city', 'state', 'rating', 'review_count', 'extracted_at', 'id'];

    /** @return array{0:string,1:array} */
    public static function where(array $f, int $tenantId): array
    {
        $w = ['r.tenant_id = ?', 'r.deleted_at IS NULL'];
        $a = [$tenantId];
        $type = strtoupper((string)($f['data_type'] ?? 'DEMO'));
        if (in_array($type, ['DEMO', 'LIVE'], true)) {
            $w[] = 'r.data_type = ?';
            $a[] = $type;
        }
        if (!empty($f['q'])) {
            $w[] = '(r.name LIKE ? OR r.address LIKE ? OR r.phone LIKE ? OR r.website LIKE ?)';
            $like = DB::like((string)$f['q']);
            array_push($a, $like, $like, $like, $like);
        }
        if (!empty($f['source']) && in_array($f['source'], ['WEB', 'DESKTOP', 'CHROME_EXTENSION'], true)) {
            $w[] = 'r.source_type = ?';
            $a[] = $f['source'];
        }
        if (!empty($f['category_id'])) {
            $w[] = 'r.category_id = ?';
            $a[] = (int)$f['category_id'];
        }
        if (!empty($f['city'])) {
            $w[] = 'r.city = ?';
            $a[] = (string)$f['city'];
        }
        if (!empty($f['state'])) {
            $w[] = 'r.state = ?';
            $a[] = (string)$f['state'];
        }
        if (!empty($f['job'])) {
            $w[] = 'j.uuid = ?';
            $a[] = (string)$f['job'];
        }
        if (isset($f['min_rating']) && $f['min_rating'] !== '' && is_numeric($f['min_rating'])) {
            $w[] = 'r.rating >= ?';
            $a[] = (float)$f['min_rating'];
        }
        $dup = (string)($f['duplicates'] ?? 'all');
        if ($dup === 'hide') {
            $w[] = 'r.is_duplicate = 0';
        } elseif ($dup === 'only') {
            $w[] = 'r.is_duplicate = 1';
        }
        if (!empty($f['has_phone'])) {
            $w[] = 'r.phone IS NOT NULL';
        }
        if (!empty($f['has_website'])) {
            $w[] = 'r.website IS NOT NULL';
        }
        if (!empty($f['ids']) && is_array($f['ids'])) {
            $ids = array_values(array_filter($f['ids'], fn($x) => is_string($x) && preg_match('/^[0-9a-f-]{36}$/i', $x)));
            if (!$ids) {
                $ids = ['00000000-0000-0000-0000-000000000000'];
            }
            $w[] = 'r.uuid IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($a, ...$ids);
        }
        return [implode(' AND ', $w), $a];
    }

    public static function from(): string
    {
        return 'business_records r LEFT JOIN extraction_jobs j ON j.id = r.job_id';
    }

    public static function order(array $f): string
    {
        $sort = in_array($f['sort'] ?? '', self::SORTABLE, true) ? $f['sort'] : 'id';
        $dir = strtolower((string)($f['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
        return "r.$sort $dir, r.id DESC";
    }

    public static function count(array $f, int $tenantId): int
    {
        [$w, $a] = self::where($f, $tenantId);
        return (int)DB::scalar('SELECT COUNT(*) FROM ' . self::from() . " WHERE $w", $a);
    }

    public static function page(array $f, int $tenantId, int $page, int $per): array
    {
        [$w, $a] = self::where($f, $tenantId);
        $a[] = $per;
        $a[] = ($page - 1) * $per;
        return DB::all('SELECT r.*, j.uuid AS job_uuid, j.name AS job_name FROM ' . self::from() . " WHERE $w ORDER BY " . self::order($f) . ' LIMIT ? OFFSET ?', $a);
    }

    /** Stream all matching rows in chunks (keyset pagination by id). */
    public static function each(array $f, int $tenantId, callable $fn, int $chunk = 1000): int
    {
        [$w, $a] = self::where($f, $tenantId);
        $lastId = 0;
        $n = 0;
        while (true) {
            $rows = DB::all('SELECT r.*, j.uuid AS job_uuid FROM ' . self::from() . " WHERE $w AND r.id > ? ORDER BY r.id ASC LIMIT $chunk", array_merge($a, [$lastId]));
            if (!$rows) {
                break;
            }
            foreach ($rows as $r) {
                $fn($r, ++$n);
                $lastId = (int)$r['id'];
            }
        }
        return $n;
    }
}
