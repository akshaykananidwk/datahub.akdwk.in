<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Settings;
use App\Core\Uuid;
use App\Services\Providers\ProviderNotConfiguredException;
use App\Services\Providers\ProviderRegistry;

/**
 * Extraction engine. Lifecycle:
 *   create → items staged (provider) → queued → claimed by agent/server worker → running
 *   → batches leased → results submitted (server re-validates) → completed
 * Pause/resume/cancel/retry are state transitions honoured at the next batch lease.
 */
final class JobService
{
    public const LEASE_SECONDS = 300;

    public const SOURCES = ['WEB', 'DESKTOP', 'CHROME_EXTENSION', 'VPS_BROWSER'];

    /** $sourceType is decided by the server-side caller, never taken from request input. */
    public static function create(array $in, ?int $userId, int $tenantId = 1, string $sourceType = 'WEB'): array
    {
        // VPS_BROWSER jobs are created only by VpsService::createJob (no records are staged for them)
        $sourceType = in_array($sourceType, self::SOURCES, true) && $sourceType !== 'VPS_BROWSER' ? $sourceType : 'WEB';
        $mode = ($in['mode'] ?? 'demo') === 'live' ? 'live' : 'demo';
        $provider = ProviderRegistry::forMode($mode);
        if (!$provider->isConfigured()) {
            throw new HttpException(422, 'provider_not_configured', 'Live Mode requires a configured Google Places API key (API Settings). Use Testing Mode until then.');
        }
        $limit = max(1, min((int)Settings::get('jobs.max_limit', 5000), (int)($in['limit'] ?? 100)));
        $category = null;
        if (!empty($in['category_id'])) {
            $category = DB::one('SELECT id, name FROM categories WHERE id = ? AND deleted_at IS NULL', [(int)$in['category_id']]);
            if (!$category) {
                throw HttpException::validation(['category_id' => 'Unknown category']);
            }
        }
        $locations = array_values(array_unique(array_filter(array_map(fn($l) => mb_substr(trim((string)$l), 0, 80), is_array($in['locations'] ?? null) ? $in['locations'] : (preg_split('/[;\n|]+/', (string)($in['locations'] ?? '')) ?: [])))));
        $params = [
            'category_id' => $category['id'] ?? null,
            'category_name' => $category['name'] ?? null,
            'subcategory' => self::opt($in, 'subcategory', 120),
            'keyword' => self::opt($in, 'keyword', 200),
            'business_name' => self::opt($in, 'business_name', 200),
            'country' => self::opt($in, 'country', 80),
            'state' => self::opt($in, 'state', 80),
            'district' => self::opt($in, 'district', 80),
            'city' => self::opt($in, 'city', 80),
            'postal_code' => self::opt($in, 'postal_code', 12),
            'locations' => array_slice($locations, 0, 25),
            'latitude' => isset($in['latitude']) && is_numeric($in['latitude']) && abs((float)$in['latitude']) <= 90 ? (float)$in['latitude'] : null,
            'longitude' => isset($in['longitude']) && is_numeric($in['longitude']) && abs((float)$in['longitude']) <= 180 ? (float)$in['longitude'] : null,
            'radius_km' => isset($in['radius_km']) && is_numeric($in['radius_km']) ? max(0.1, min(500, (float)$in['radius_km'])) : null,
            'min_rating' => isset($in['min_rating']) && is_numeric($in['min_rating']) ? max(0, min(5, (float)$in['min_rating'])) : null,
            'limit' => $limit,
        ];
        $locText = implode(', ', array_filter([$params['city'], $params['district'], $params['state'], $params['postal_code'], ...$params['locations']]));
        $params['location_text'] = $locText;
        $target = ($in['execution_target'] ?? 'agent') === 'server' ? 'server' : 'agent';
        $deviceId = null;
        if ($target === 'agent' && !empty($in['device_id'])) {
            $dev = DB::one('SELECT id FROM desktop_devices WHERE (id = ? OR uuid = ?) AND deleted_at IS NULL AND status <> "revoked"', [(int)$in['device_id'], (string)$in['device_id']]);
            if (!$dev) {
                throw HttpException::validation(['device_id' => 'Selected device is not available']);
            }
            $deviceId = (int)$dev['id'];
        }
        $name = self::opt($in, 'name', 200) ?: trim(($params['keyword'] ?: $params['business_name'] ?: ($category['name'] ?? 'Businesses')) . ($locText ? ' in ' . $locText : ''));
        $dedupe = hash('sha256', json_encode([$mode, $params, $target, $deviceId]));
        $active = DB::one('SELECT uuid FROM extraction_jobs WHERE dedupe_key = ? AND status IN ("queued","running","paused") AND deleted_at IS NULL', [$dedupe]);
        if ($active && empty($in['allow_duplicate'])) {
            throw new HttpException(409, 'duplicate_job', 'An identical job is already active.', ['job_uuid' => $active['uuid']]);
        }
        $uuid = Uuid::v4();
        $now = date('Y-m-d H:i:s');
        $jobId = DB::insert('extraction_jobs', [
            'uuid' => $uuid, 'tenant_id' => $tenantId, 'name' => mb_substr($name, 0, 200), 'mode' => $mode, 'source_type' => $sourceType, 'provider' => $provider->name(),
            'category_id' => $params['category_id'], 'keyword' => $params['keyword'], 'business_name' => $params['business_name'],
            'location_text' => mb_substr($locText, 0, 300) ?: null, 'params' => json_encode($params), 'result_limit' => $limit,
            'execution_target' => $target, 'assigned_device_id' => $deviceId, 'status' => 'queued', 'dedupe_key' => $dedupe,
            'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        self::log($jobId, 'info', 'Job created', ['mode' => $mode, 'provider' => $provider->name(), 'target' => $target, 'source' => $sourceType]);
        if ($provider->isRemote()) {
            Queue::push('stage_job', ['job_id' => $jobId], 'jobs', 'stage:' . $jobId);
            self::log($jobId, 'info', 'Staging queued (remote provider)');
        } else {
            self::stage($jobId);
        }
        Audit::log('job.create', 'extraction_job', $uuid, ['mode' => $mode, 'limit' => $limit]);
        return self::find($jobId);
    }

    private static function opt(array $in, string $k, int $max): ?string
    {
        $v = isset($in[$k]) && !is_array($in[$k]) ? trim((string)$in[$k]) : '';
        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** Stage provider items into extraction_job_items. */
    public static function stage(int $jobId): int
    {
        $job = DB::one('SELECT * FROM extraction_jobs WHERE id = ?', [$jobId]);
        if (!$job) {
            return 0;
        }
        $params = json_decode((string)$job['params'], true) ?: [];
        $params['job_id'] = $jobId;
        $provider = ProviderRegistry::get((string)$job['provider']);
        try {
            $rows = [];
            $seq = 0;
            foreach ($provider->fetch($params, (int)$job['result_limit']) as $item) {
                $item['data_type'] = $provider->dataType();
                $rows[] = ['job_id' => $jobId, 'seq' => ++$seq, 'source_ref' => mb_substr((string)$item['source_ref'], 0, 80), 'payload' => json_encode($item, JSON_UNESCAPED_UNICODE), 'status' => 'pending'];
            }
            DB::transaction(function () use ($rows, $jobId, $seq) {
                DB::query('DELETE FROM extraction_job_items WHERE job_id = ?', [$jobId]);
                DB::insertMany('extraction_job_items', $rows);
                $upd = ['total_records' => $seq, 'updated_at' => date('Y-m-d H:i:s')];
                if ($seq === 0) {
                    $upd += ['status' => 'completed', 'completed_at' => date('Y-m-d H:i:s'), 'error_message' => 'No matching source records for the given filters.'];
                }
                DB::update('extraction_jobs', $upd, 'id = :id', ['id' => $jobId]);
            });
            self::log($jobId, $seq ? 'info' : 'warning', $seq ? "Staged $seq source records" : 'No matching source records');
            if ($seq === 0) {
                Notifier::jobFinished($jobId);
            }
            return $seq;
        } catch (ProviderNotConfiguredException $e) {
            self::markFailed($jobId, $e->getMessage());
            return 0;
        }
    }

    public static function find(int $id): ?array
    {
        $j = DB::one(
            'SELECT j.*, c.name AS category_name, d.name AS device_name, d.uuid AS device_uuid, ad.name AS assigned_device_name, u.name AS created_by_name
             FROM extraction_jobs j
             LEFT JOIN categories c ON c.id = j.category_id
             LEFT JOIN desktop_devices d ON d.id = j.claimed_by_device_id
             LEFT JOIN desktop_devices ad ON ad.id = j.assigned_device_id
             LEFT JOIN users u ON u.id = j.created_by
             WHERE j.id = ? AND j.deleted_at IS NULL',
            [$id]
        );
        return $j ? self::present($j) : null;
    }

    public static function findByUuid(string $uuid): ?array
    {
        $id = DB::scalar('SELECT id FROM extraction_jobs WHERE uuid = ? AND deleted_at IS NULL', [$uuid]);
        return $id ? self::find((int)$id) : null;
    }

    public static function present(array $j): array
    {
        $total = (int)$j['total_records'];
        $done = (int)$j['processed_records'];
        $j['progress'] = $total > 0 ? round(min(100, $done / $total * 100), 1) : ($j['status'] === 'completed' ? 100.0 : 0.0);
        $j['params'] = is_string($j['params']) ? (json_decode($j['params'], true) ?: []) : $j['params'];
        unset($j['dedupe_key']);
        return $j;
    }

    public static function log(int $jobId, string $level, string $message, array $ctx = [], ?int $deviceId = null): void
    {
        DB::insert('extraction_job_logs', ['job_id' => $jobId, 'level' => $level, 'message' => mb_substr($message, 0, 1000), 'context' => $ctx ? json_encode($ctx, JSON_UNESCAPED_UNICODE) : null, 'device_id' => $deviceId, 'created_at' => date('Y-m-d H:i:s')]);
    }

    // ---------------- state transitions (web/API) ----------------

    public static function pause(int $id): array
    {
        return self::transition($id, ['queued', 'running'], 'paused', 'Job paused');
    }

    public static function resume(int $id): array
    {
        $j = DB::one('SELECT started_at FROM extraction_jobs WHERE id = ?', [$id]);
        return self::transition($id, ['paused'], $j && $j['started_at'] ? 'running' : 'queued', 'Job resumed');
    }

    public static function cancel(int $id): array
    {
        $r = self::transition($id, ['queued', 'running', 'paused'], 'cancelled', 'Job cancelled');
        DB::query('UPDATE extraction_job_items SET status = "pending", batch_id = NULL WHERE job_id = ? AND status = "leased"', [$id]);
        DB::update('extraction_jobs', ['completed_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $id]);
        Notifier::jobFinished($id);
        return $r;
    }

    /** Retry: failed items back to pending; failed/cancelled jobs re-queued. */
    public static function retry(int $id): array
    {
        $j = DB::one('SELECT * FROM extraction_jobs WHERE id = ? AND deleted_at IS NULL', [$id]);
        if (!$j) {
            throw new HttpException(404, 'not_found', 'Job not found');
        }
        if ($j['source_type'] === VpsService::SOURCE) {
            return VpsService::retry($id);
        }
        if (!in_array($j['status'], ['failed', 'cancelled', 'completed'], true)) {
            throw new HttpException(409, 'invalid_state', 'Only failed, cancelled or completed jobs can be retried.');
        }
        $failedItems = (int)DB::scalar('SELECT COUNT(*) FROM extraction_job_items WHERE job_id = ? AND status IN ("failed","pending","leased")', [$id]);
        if ($j['status'] === 'completed' && $failedItems === 0) {
            throw new HttpException(409, 'nothing_to_retry', 'This job has no failed records to retry.');
        }
        DB::transaction(function () use ($id, $j) {
            DB::query('UPDATE extraction_job_items SET status = "pending", batch_id = NULL, leased_at = NULL, error = NULL WHERE job_id = ? AND status IN ("failed","leased")', [$id]);
            if ((int)$j['total_records'] === 0 && $j['status'] === 'failed') {
                // staging itself failed (e.g. provider error): stage again
                DB::update('extraction_jobs', ['status' => 'queued'], 'id = :id', ['id' => $id]);
            }
            DB::update('extraction_jobs', [
                'status' => 'queued', 'claimed_by_device_id' => null, 'claimed_at' => null, 'error_message' => null,
                'completed_at' => null, 'attempts' => (int)$j['attempts'] + 1, 'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $id]);
            self::recount($id);
        });
        if ((int)$j['total_records'] === 0) {
            $p = ProviderRegistry::get((string)$j['provider']);
            $p->isRemote() ? Queue::push('stage_job', ['job_id' => $id], 'jobs', 'stage:' . $id . ':' . time()) : self::stage($id);
        }
        self::log($id, 'info', 'Job retried (attempt ' . ((int)$j['attempts'] + 1) . ')');
        Audit::log('job.retry', 'extraction_job', $j['uuid']);
        return self::find($id);
    }

    private static function transition(int $id, array $from, string $to, string $msg): array
    {
        $j = DB::one('SELECT uuid, status FROM extraction_jobs WHERE id = ? AND deleted_at IS NULL', [$id]);
        if (!$j) {
            throw new HttpException(404, 'not_found', 'Job not found');
        }
        if (!in_array($j['status'], $from, true)) {
            throw new HttpException(409, 'invalid_state', "Cannot change a {$j['status']} job to $to.");
        }
        DB::update('extraction_jobs', ['status' => $to, 'updated_at' => date('Y-m-d H:i:s')], 'id = :id AND status = :st', ['id' => $id, 'st' => $j['status']]);
        self::log($id, 'info', $msg);
        Audit::log('job.' . $to, 'extraction_job', $j['uuid']);
        return self::find($id);
    }

    public static function delete(int $id): void
    {
        $j = DB::one('SELECT uuid, status FROM extraction_jobs WHERE id = ?', [$id]);
        if (!$j) {
            return;
        }
        if (in_array($j['status'], ['running', 'queued', 'paused'], true)) {
            throw new HttpException(409, 'invalid_state', 'Cancel the job before deleting it.');
        }
        DB::update('extraction_jobs', ['deleted_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $id]);
        DB::query('DELETE FROM extraction_job_items WHERE job_id = ?', [$id]);
        Audit::log('job.delete', 'extraction_job', $j['uuid']);
    }

    // ---------------- worker side (agents & server worker) ----------------

    /** Claim next job for a device (null = server worker). */
    public static function claimNext(?int $deviceId): ?array
    {
        return DB::transaction(function () use ($deviceId) {
            if ($deviceId !== null) {
                $existing = DB::one('SELECT id FROM extraction_jobs WHERE claimed_by_device_id = ? AND status IN ("running","paused","queued") AND source_type <> "VPS_BROWSER" AND deleted_at IS NULL ORDER BY id LIMIT 1', [$deviceId]);
                if ($existing) {
                    return self::find((int)$existing['id']);
                }
                $row = DB::one(
                    'SELECT id FROM extraction_jobs
                     WHERE status IN ("queued","running") AND execution_target = "agent" AND source_type <> "VPS_BROWSER" AND deleted_at IS NULL AND total_records > 0
                       AND claimed_by_device_id IS NULL AND (assigned_device_id IS NULL OR assigned_device_id = ?)
                     ORDER BY (assigned_device_id IS NULL), id LIMIT 1 FOR UPDATE SKIP LOCKED',
                    [$deviceId]
                );
            } else {
                $row = DB::one(
                    'SELECT id FROM extraction_jobs
                     WHERE status IN ("queued","running") AND execution_target = "server" AND source_type <> "VPS_BROWSER" AND deleted_at IS NULL AND total_records > 0
                       AND (claimed_at IS NULL OR claimed_at < NOW() - INTERVAL ' . self::LEASE_SECONDS . ' SECOND OR last_activity_at < NOW() - INTERVAL ' . self::LEASE_SECONDS . ' SECOND)
                     ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED'
                );
            }
            if (!$row) {
                return null;
            }
            $now = date('Y-m-d H:i:s');
            DB::query(
                'UPDATE extraction_jobs SET claimed_by_device_id = ?, claimed_at = ?, last_activity_at = ?, status = IF(status = "queued", "running", status), started_at = COALESCE(started_at, ?), updated_at = ? WHERE id = ?',
                [$deviceId, $now, $now, $now, $now, $row['id']]
            );
            self::log((int)$row['id'], 'info', $deviceId ? 'Claimed by desktop agent' : 'Claimed by server worker', [], $deviceId);
            return self::find((int)$row['id']);
        });
    }

    /** @return array{status:string,batch_id:?string,items:array,remaining:int} */
    public static function leaseBatch(int $jobId, ?int $deviceId, int $size): array
    {
        $j = DB::one('SELECT * FROM extraction_jobs WHERE id = ? AND deleted_at IS NULL', [$jobId]);
        if (!$j) {
            throw new HttpException(404, 'not_found', 'Job not found');
        }
        if ($deviceId !== null && (int)$j['claimed_by_device_id'] !== $deviceId) {
            throw new HttpException(409, 'not_claimed', 'This job is not claimed by this device.');
        }
        DB::update('extraction_jobs', ['last_activity_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $jobId]);
        if (in_array($j['status'], ['paused', 'cancelled', 'completed', 'failed'], true)) {
            return ['status' => $j['status'] === 'failed' ? 'cancelled' : $j['status'], 'batch_id' => null, 'items' => [], 'remaining' => self::remaining($jobId)];
        }
        $size = max(1, min(200, $size));
        $batchId = Uuid::v4();
        $devClause = $deviceId === null ? 'leased_to_device_id IS NULL' : 'leased_to_device_id = ' . (int)$deviceId;
        DB::query(
            "UPDATE extraction_job_items SET status = 'leased', batch_id = ?, leased_to_device_id = ?, leased_at = NOW(), attempts = attempts + 1
             WHERE job_id = ? AND (status = 'pending' OR (status = 'leased' AND ($devClause OR leased_at < NOW() - INTERVAL " . self::LEASE_SECONDS . " SECOND)))
             ORDER BY seq LIMIT $size",
            [$batchId, $deviceId, $jobId]
        );
        $items = DB::all('SELECT source_ref, payload FROM extraction_job_items WHERE batch_id = ? ORDER BY seq', [$batchId]);
        if (!$items) {
            return ['status' => 'completed', 'batch_id' => null, 'items' => [], 'remaining' => 0];
        }
        return [
            'status' => 'running',
            'batch_id' => $batchId,
            'items' => array_map(fn($r) => json_decode((string)$r['payload'], true), $items),
            'remaining' => self::remaining($jobId),
        ];
    }

    public static function remaining(int $jobId): int
    {
        return (int)DB::scalar('SELECT COUNT(*) FROM extraction_job_items WHERE job_id = ? AND status IN ("pending","leased")', [$jobId]);
    }

    /**
     * Persist processed results. Every record is re-normalised server-side and its
     * data_type is forced from the job's provider (an agent can never turn DEMO into LIVE).
     */
    public static function submitResults(int $jobId, ?int $deviceId, string $batchId, array $results, array $failed): array
    {
        return DB::transaction(function () use ($jobId, $deviceId, $batchId, $results, $failed) {
            $job = DB::one('SELECT * FROM extraction_jobs WHERE id = ? FOR UPDATE', [$jobId]);
            if (!$job) {
                throw new HttpException(404, 'not_found', 'Job not found');
            }
            if ($deviceId !== null && (int)$job['claimed_by_device_id'] !== $deviceId) {
                throw new HttpException(409, 'not_claimed', 'This job is not claimed by this device.');
            }
            $items = [];
            foreach (DB::all('SELECT id, source_ref FROM extraction_job_items WHERE job_id = ? AND batch_id = ? AND status = "leased"', [$jobId, $batchId]) as $it) {
                $items[$it['source_ref']] = (int)$it['id'];
            }
            if (!$items) {
                throw new HttpException(409, 'batch_not_leased', 'Unknown or expired batch.');
            }
            $dataType = ProviderRegistry::get((string)$job['provider'])->dataType();
            $accepted = 0;
            $dups = 0;
            $failedN = 0;
            $now = date('Y-m-d H:i:s');
            foreach ($results as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $ref = (string)($r['source_ref'] ?? '');
                if (!isset($items[$ref])) {
                    continue; // not part of this lease — ignore
                }
                [$rec, $err] = RecordNormalizer::normalize($r, $dataType);
                if ($rec === null) {
                    DB::query('UPDATE extraction_job_items SET status = "failed", error = ? WHERE id = ?', [$err, $items[$ref]]);
                    $failedN++;
                    unset($items[$ref]);
                    continue;
                }
                $hash = RecordNormalizer::dedupeHash($rec);
                // provider identifier (e.g. Google Place ID) wins over the fuzzy hash when available
                $placeId = ($job['provider'] === 'google_places' && str_starts_with((string)$rec['source_ref'], 'gp:')) ? mb_substr(substr((string)$rec['source_ref'], 3), 0, 255) : null;
                $dupOf = $placeId !== null
                    ? DB::scalar('SELECT id FROM business_records WHERE tenant_id = ? AND data_type = ? AND provider_place_id = ? AND deleted_at IS NULL AND is_duplicate = 0 ORDER BY id LIMIT 1', [(int)$job['tenant_id'], $dataType, $placeId])
                    : DB::scalar('SELECT id FROM business_records WHERE tenant_id = ? AND data_type = ? AND dedupe_hash = ? AND deleted_at IS NULL AND is_duplicate = 0 ORDER BY id LIMIT 1', [(int)$job['tenant_id'], $dataType, $hash]);
                $recordSource = $job['source_type'] === 'CHROME_EXTENSION' ? 'CHROME_EXTENSION' : ($deviceId !== null ? 'DESKTOP' : 'WEB');
                $catId = $job['category_id'];
                if (!$catId && $rec['category_name']) {
                    $catId = DB::scalar('SELECT id FROM categories WHERE name = ? AND deleted_at IS NULL LIMIT 1', [$rec['category_name']]);
                }
                DB::insert('business_records', [
                    'uuid' => Uuid::v4(), 'tenant_id' => (int)$job['tenant_id'], 'job_id' => $jobId, 'category_id' => $catId ?: null,
                    'name' => $rec['name'], 'category_name' => $rec['category_name'], 'address' => $rec['address'], 'phone' => $rec['phone'],
                    'website' => $rec['website'], 'rating' => $rec['rating'], 'review_count' => $rec['review_count'], 'city' => $rec['city'],
                    'state' => $rec['state'], 'country' => $rec['country'], 'postal_code' => $rec['postal_code'], 'latitude' => $rec['latitude'],
                    'longitude' => $rec['longitude'], 'business_status' => $rec['business_status'], 'source' => $job['provider'],
                    'source_type' => $recordSource, 'source_ref' => $rec['source_ref'], 'provider_place_id' => $placeId,
                    'data_type' => $dataType, 'dedupe_hash' => $hash,
                    'is_duplicate' => $dupOf ? 1 : 0, 'duplicate_of' => $dupOf ?: null, 'processed_by_device_id' => $deviceId,
                    'extracted_at' => $now, 'created_at' => $now,
                ]);
                DB::query('UPDATE extraction_job_items SET status = "done", error = NULL WHERE id = ?', [$items[$ref]]);
                unset($items[$ref]);
                $accepted++;
                $dupOf && $dups++;
            }
            foreach ($failed as $f) {
                $ref = (string)($f['source_ref'] ?? '');
                if (isset($items[$ref])) {
                    DB::query('UPDATE extraction_job_items SET status = "failed", error = ? WHERE id = ?', [mb_substr((string)($f['error'] ?? 'failed'), 0, 255), $items[$ref]]);
                    unset($items[$ref]);
                    $failedN++;
                }
            }
            if ($items) {
                // items in the lease but missing from the submission go back to the queue
                DB::query('UPDATE extraction_job_items SET status = "pending", batch_id = NULL WHERE id IN (' . implode(',', array_map('intval', $items)) . ')');
            }
            DB::query('UPDATE extraction_jobs SET duplicate_records = duplicate_records + ?, last_activity_at = NOW(), updated_at = NOW() WHERE id = ?', [$dups, $jobId]);
            $counts = self::recount($jobId);
            return ['accepted' => $accepted, 'duplicates' => $dups, 'failed' => $failedN, 'processed' => $counts['processed'], 'total' => $counts['total'], 'job_status' => $counts['status']];
        });
    }

    /** Recompute counters from items (source of truth) — progress reflects actual processing. */
    public static function recount(int $jobId): array
    {
        $src = DB::one('SELECT source_type, total_records, processed_records, failed_records, status FROM extraction_jobs WHERE id = ?', [$jobId]);
        if ($src && $src['source_type'] === VpsService::SOURCE) {
            // browser jobs count workflow steps, not items
            return ['total' => (int)$src['total_records'], 'processed' => (int)$src['processed_records'], 'failed' => (int)$src['failed_records'], 'status' => (string)$src['status']];
        }
        $c = DB::one('SELECT COUNT(*) total, SUM(status = "done") done, SUM(status = "failed") failed FROM extraction_job_items WHERE job_id = ?', [$jobId]);
        $total = (int)$c['total'];
        $done = (int)$c['done'];
        $failed = (int)$c['failed'];
        DB::update('extraction_jobs', ['total_records' => $total, 'processed_records' => $done + $failed, 'failed_records' => $failed], 'id = :id', ['id' => $jobId]);
        $status = (string)DB::scalar('SELECT status FROM extraction_jobs WHERE id = ?', [$jobId]);
        return ['total' => $total, 'processed' => $done + $failed, 'failed' => $failed, 'status' => $status];
    }

    public static function complete(int $jobId, ?int $deviceId): array
    {
        $j = DB::one('SELECT * FROM extraction_jobs WHERE id = ?', [$jobId]);
        if (!$j) {
            throw new HttpException(404, 'not_found', 'Job not found');
        }
        if ($deviceId !== null && (int)$j['claimed_by_device_id'] !== $deviceId) {
            throw new HttpException(409, 'not_claimed', 'This job is not claimed by this device.');
        }
        if (in_array($j['status'], ['cancelled', 'completed'], true)) {
            return ['job_status' => $j['status']];
        }
        if (self::remaining($jobId) > 0) {
            throw new HttpException(409, 'items_remaining', 'Job still has unprocessed records.');
        }
        $c = self::recount($jobId);
        DB::update('extraction_jobs', ['status' => 'completed', 'completed_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $jobId]);
        self::log($jobId, 'info', sprintf('Job completed: %d processed, %d failed', $c['processed'], $c['failed']), [], $deviceId);
        Notifier::jobFinished($jobId);
        return ['job_status' => 'completed'];
    }

    public static function markFailed(int $jobId, string $error, ?int $deviceId = null): array
    {
        DB::query('UPDATE extraction_job_items SET status = "pending", batch_id = NULL WHERE job_id = ? AND status = "leased"', [$jobId]);
        DB::update('extraction_jobs', ['status' => 'failed', 'error_message' => mb_substr($error, 0, 1000), 'completed_at' => date('Y-m-d H:i:s'), 'claimed_by_device_id' => null, 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $jobId]);
        self::log($jobId, 'error', 'Job failed: ' . $error, [], $deviceId);
        self::recount($jobId);
        Notifier::jobFinished($jobId);
        return ['job_status' => 'failed'];
    }

    /** Release jobs held by agents that stopped reporting (crash, network loss). */
    public static function releaseStale(): int
    {
        $stale = (int)Settings::get('jobs.stale_after', self::LEASE_SECONDS);
        $rows = DB::all(
            'SELECT j.id FROM extraction_jobs j LEFT JOIN desktop_devices d ON d.id = j.claimed_by_device_id
             WHERE j.status IN ("running","queued") AND j.execution_target = "agent" AND j.claimed_by_device_id IS NOT NULL
               AND j.last_activity_at < NOW() - INTERVAL ? SECOND AND (d.id IS NULL OR d.status <> "online" OR d.last_heartbeat_at < NOW() - INTERVAL ? SECOND)',
            [$stale, $stale]
        );
        foreach ($rows as $r) {
            DB::query('UPDATE extraction_jobs SET claimed_by_device_id = NULL, claimed_at = NULL, processed_records = IF(source_type = "VPS_BROWSER", 0, processed_records) WHERE id = ?', [$r['id']]);
            DB::query('UPDATE extraction_job_items SET status = "pending", batch_id = NULL WHERE job_id = ? AND status = "leased"', [$r['id']]);
            self::log((int)$r['id'], 'warning', 'Released from unresponsive device; job returned to queue');
        }
        return count($rows);
    }

    /** Server-side processing of one batch (execution_target = server). Returns false when nothing left. */
    public static function processServerBatch(int $jobId): bool
    {
        $lease = self::leaseBatch($jobId, null, (int)Settings::get('jobs.batch_size', 25));
        if ($lease['status'] === 'completed') {
            self::complete($jobId, null);
            return false;
        }
        if ($lease['status'] !== 'running') {
            return false;
        }
        $dataType = ProviderRegistry::get((string)DB::scalar('SELECT provider FROM extraction_jobs WHERE id = ?', [$jobId]))->dataType();
        $results = [];
        $failed = [];
        foreach ($lease['items'] as $it) {
            [$rec, $err] = RecordNormalizer::normalize($it, $dataType);
            if ($rec === null) {
                $failed[] = ['source_ref' => $it['source_ref'], 'error' => $err];
            } else {
                $rec['category'] = $rec['category_name'];
                $results[] = $rec;
            }
        }
        self::submitResults($jobId, null, (string)$lease['batch_id'], $results, $failed);
        return true;
    }
}
