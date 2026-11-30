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
 * CSV / XLSX / JSON exports. Small exports run immediately; larger ones are queued
 * for the background worker. Files live in storage/exports (not web-accessible) and
 * are downloaded through an authenticated, expiring, single-user token.
 */
final class ExportService
{
    public const COLUMNS = [
        'sr_no' => 'Sr. No.', 'name' => 'Business Name', 'category_name' => 'Category', 'address' => 'Address', 'phone' => 'Phone',
        'website' => 'Website', 'rating' => 'Rating', 'review_count' => 'Review Count', 'city' => 'City', 'state' => 'State',
        'country' => 'Country', 'postal_code' => 'Postal Code', 'latitude' => 'Latitude', 'longitude' => 'Longitude',
        'business_status' => 'Business Status', 'source' => 'Source', 'source_type' => 'Source Channel', 'data_type' => 'Data Type', 'is_duplicate' => 'Duplicate',
        'extracted_at' => 'Extraction Date', 'uuid' => 'Record ID',
    ];
    public const SCOPES = ['selected', 'search', 'category', 'job', 'all'];

    public static function request(int $userId, int $tenantId, string $format, string $scope, array $filters): array
    {
        if (!in_array($format, ['csv', 'xlsx', 'json'], true)) {
            throw HttpException::validation(['format' => 'Unsupported format']);
        }
        if (!in_array($scope, self::SCOPES, true)) {
            throw HttpException::validation(['scope' => 'Unsupported scope']);
        }
        $filters = self::scopeFilters($scope, $filters);
        $total = RecordQuery::count($filters, $tenantId);
        if ($total === 0) {
            throw new HttpException(422, 'empty_export', 'No records match this export.');
        }
        $uuid = Uuid::v4();
        $id = DB::insert('export_jobs', ['uuid' => $uuid, 'tenant_id' => $tenantId, 'user_id' => $userId, 'format' => $format, 'scope' => $scope, 'filters' => json_encode($filters), 'status' => 'queued', 'total_rows' => $total, 'created_at' => date('Y-m-d H:i:s')]);
        Audit::log('export.requested', 'export_job', $uuid, ['format' => $format, 'scope' => $scope, 'rows' => $total]);
        $threshold = (int)Settings::get('export.sync_threshold', 2000);
        $result = ['uuid' => $uuid, 'total' => $total, 'queued' => $total > $threshold, 'download' => null];
        if ($total <= $threshold) {
            $result['download'] = self::run($id);
        } else {
            Queue::push('export', ['export_id' => $id], 'exports', 'export:' . $id);
        }
        return $result;
    }

    private static function scopeFilters(string $scope, array $f): array
    {
        $base = ['data_type' => $f['data_type'] ?? 'DEMO'];
        return match ($scope) {
            'selected' => $base + ['ids' => array_slice((array)($f['ids'] ?? []), 0, 10000)],
            'search' => array_intersect_key($f, array_flip(['data_type', 'source', 'q', 'category_id', 'city', 'state', 'job', 'min_rating', 'duplicates', 'has_phone', 'has_website'])),
            'category' => $base + ['category_id' => (int)($f['category_id'] ?? 0) ?: -1],
            'job' => $base + ['job' => (string)($f['job'] ?? '') ?: 'none'],
            'all' => $base,
        };
    }

    /** Generate the file. Returns ['url' => download url] relative path. */
    public static function run(int $exportId): array
    {
        $ex = DB::one('SELECT * FROM export_jobs WHERE id = ?', [$exportId]);
        if (!$ex) {
            throw new \RuntimeException('Export not found');
        }
        DB::update('export_jobs', ['status' => 'running', 'started_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $exportId]);
        $filters = json_decode((string)$ex['filters'], true) ?: [];
        $dir = storage_path('exports/' . date('Y/m'));
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException('Export directory not writable');
        }
        $fname = 'akdatahub-' . strtolower((string)($filters['data_type'] ?? 'demo')) . '-' . $ex['scope'] . '-' . date('Ymd-His') . '.' . $ex['format'];
        $path = $dir . '/' . $ex['uuid'] . '.' . $ex['format'];
        try {
            $rows = match ($ex['format']) {
                'csv' => self::writeCsv($path, $filters, (int)$ex['tenant_id']),
                'xlsx' => self::writeXlsx($path, $filters, (int)$ex['tenant_id']),
                'json' => self::writeJson($path, $filters, (int)$ex['tenant_id'], $ex),
            };
        } catch (\Throwable $e) {
            DB::update('export_jobs', ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'completed_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $exportId]);
            @unlink($path);
            throw $e;
        }
        $token = Crypto::token(24);
        $fileUuid = Uuid::v4();
        $mime = ['csv' => 'text/csv; charset=utf-8', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'json' => 'application/json'][$ex['format']];
        DB::insert('exported_files', [
            'uuid' => $fileUuid, 'export_job_id' => $exportId, 'user_id' => $ex['user_id'], 'filename' => $fname,
            'path' => substr($path, strlen(storage_path()) + 1), 'mime' => $mime, 'size_bytes' => filesize($path), 'sha256' => hash_file('sha256', $path),
            'download_token_hash' => Crypto::hash($token), 'expires_at' => date('Y-m-d H:i:s', time() + 3600 * (int)Settings::get('export.expiry_hours', 24)),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        DB::update('export_jobs', ['status' => 'completed', 'total_rows' => $rows, 'completed_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $exportId]);
        if ($ex['user_id']) {
            Notifier::send((int)$ex['user_id'], 'success', 'Export ready: ' . $fname, "$rows records exported.", '/exports');
        }
        return ['file' => $fileUuid, 'url' => '/exports/download/' . $fileUuid . '?token=' . $token, 'rows' => $rows];
    }

    private static function cell(array $r, string $k, int $n): mixed
    {
        return match ($k) {
            'sr_no' => $n,
            'rating' => $r['rating'] !== null ? (float)$r['rating'] : null,
            'review_count' => $r['review_count'] !== null ? (int)$r['review_count'] : null,
            'latitude', 'longitude' => $r[$k] !== null ? (float)$r[$k] : null,
            'is_duplicate' => $r['is_duplicate'] ? 'Yes' : 'No',
            default => $r[$k] ?? null,
        };
    }

    private static function writeCsv(string $path, array $f, int $tenant): int
    {
        $fh = fopen($path, 'wb');
        fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
        fputcsv($fh, array_values(self::COLUMNS), ',', '"', '');
        $n = RecordQuery::each($f, $tenant, function ($r, $n) use ($fh) {
            fputcsv($fh, array_map(fn($k) => XlsxWriter::safe((string)(self::cell($r, $k, $n) ?? '')), array_keys(self::COLUMNS)), ',', '"', '');
        });
        fclose($fh);
        return $n;
    }

    private static function writeXlsx(string $path, array $f, int $tenant): int
    {
        $x = new XlsxWriter($path);
        $x->addRow(array_values(self::COLUMNS), true);
        $n = RecordQuery::each($f, $tenant, function ($r, $n) use ($x) {
            $x->addRow(array_map(fn($k) => self::cell($r, $k, $n), array_keys(self::COLUMNS)));
        });
        $x->close();
        return $n;
    }

    private static function writeJson(string $path, array $f, int $tenant, array $ex): int
    {
        $fh = fopen($path, 'wb');
        $meta = ['generator' => 'AK DataHub', 'exported_at' => date('c'), 'scope' => $ex['scope'], 'data_type' => $f['data_type'] ?? null,
            'notice' => (($f['data_type'] ?? 'DEMO') === 'DEMO') ? 'DEMO data: simulated, fictional businesses generated by the Mock Data Engine. Not real business records.' : null];
        fwrite($fh, '{"meta":' . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ',"records":[');
        $n = RecordQuery::each($f, $tenant, function ($r, $n) use ($fh) {
            $row = [];
            foreach (array_keys(self::COLUMNS) as $k) {
                $row[$k] = self::cell($r, $k, $n);
            }
            fwrite($fh, ($n > 1 ? ',' : '') . "\n" . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        });
        fwrite($fh, "\n]}");
        fclose($fh);
        return $n;
    }

    /** Resolve an authorised download. */
    public static function resolveDownload(string $fileUuid, string $token, int $userId, bool $isAdmin): array
    {
        $f = DB::one('SELECT * FROM exported_files WHERE uuid = ? AND deleted_at IS NULL', [$fileUuid]);
        if (!$f || !hash_equals((string)$f['download_token_hash'], Crypto::hash($token))) {
            throw new HttpException(404, 'not_found', 'Download link is invalid.');
        }
        if (strtotime((string)$f['expires_at']) < time()) {
            throw new HttpException(410, 'expired', 'This download link has expired. Please export again.');
        }
        if ((int)$f['user_id'] !== $userId && !$isAdmin) {
            throw new HttpException(403, 'forbidden', 'This export belongs to another user.');
        }
        $abs = storage_path($f['path']);
        if (!is_file($abs)) {
            throw new HttpException(404, 'not_found', 'Export file no longer exists.');
        }
        DB::query('UPDATE exported_files SET download_count = download_count + 1 WHERE id = ?', [$f['id']]);
        Audit::log('export.downloaded', 'exported_file', $fileUuid);
        return [$abs, $f['filename'], $f['mime']];
    }

    /** New download token for an existing (unexpired) file. */
    public static function newLink(string $fileUuid, int $userId, bool $isAdmin): string
    {
        $f = DB::one('SELECT * FROM exported_files WHERE uuid = ? AND deleted_at IS NULL', [$fileUuid]);
        if (!$f || ((int)$f['user_id'] !== $userId && !$isAdmin)) {
            throw new HttpException(404, 'not_found', 'File not found');
        }
        if (strtotime((string)$f['expires_at']) < time()) {
            throw new HttpException(410, 'expired', 'This export has expired.');
        }
        $token = Crypto::token(24);
        DB::update('exported_files', ['download_token_hash' => Crypto::hash($token)], 'id = :id', ['id' => $f['id']]);
        return '/exports/download/' . $fileUuid . '?token=' . $token;
    }

    public static function cleanupExpired(): int
    {
        $n = 0;
        foreach (DB::all('SELECT id, path FROM exported_files WHERE deleted_at IS NULL AND expires_at < NOW()') as $f) {
            @unlink(storage_path($f['path']));
            DB::update('exported_files', ['deleted_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $f['id']]);
            $n++;
        }
        return $n;
    }
}
