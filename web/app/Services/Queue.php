<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Persistent MySQL-backed queue with locking (SELECT … FOR UPDATE SKIP LOCKED),
 * retries with backoff, timeouts and duplicate prevention (unique_key).
 * The push/reserve/complete/fail interface is deliberately small so a Redis
 * driver can replace it later.
 */
final class Queue
{
    public static function push(string $handler, array $payload, string $queue = 'default', ?string $uniqueKey = null, int $delaySeconds = 0, int $maxAttempts = 3): ?int
    {
        try {
            return DB::insert('queue_jobs', [
                'queue' => $queue, 'handler' => $handler, 'payload' => json_encode($payload), 'status' => 'pending',
                'max_attempts' => $maxAttempts, 'unique_key' => $uniqueKey,
                'available_at' => date('Y-m-d H:i:s', time() + $delaySeconds), 'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\PDOException $e) {
            if ($uniqueKey !== null && str_contains($e->getMessage(), 'Duplicate')) {
                return null; // already queued
            }
            throw $e;
        }
    }

    public static function reserve(string $workerId, array $queues = ['default', 'jobs', 'exports', 'maintenance']): ?array
    {
        return DB::transaction(function () use ($workerId, $queues) {
            $in = implode(',', array_fill(0, count($queues), '?'));
            // recover jobs whose worker died (timeout)
            DB::query("UPDATE queue_jobs SET status = 'pending', reserved_at = NULL, reserved_by = NULL, error = CONCAT(COALESCE(error,''), '\n[timeout]')
                       WHERE status = 'running' AND reserved_at < NOW() - INTERVAL timeout_seconds SECOND");
            $job = DB::one("SELECT * FROM queue_jobs WHERE status = 'pending' AND queue IN ($in) AND available_at <= NOW() ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED", $queues);
            if (!$job) {
                return null;
            }
            DB::query("UPDATE queue_jobs SET status = 'running', reserved_at = NOW(), reserved_by = ?, attempts = attempts + 1 WHERE id = ?", [$workerId, $job['id']]);
            $job['attempts'] = (int)$job['attempts'] + 1;
            $job['payload'] = json_decode((string)$job['payload'], true) ?: [];
            return $job;
        });
    }

    public static function complete(int $id): void
    {
        DB::query("UPDATE queue_jobs SET status = 'done', finished_at = NOW(), unique_key = NULL WHERE id = ?", [$id]);
    }

    public static function fail(array $job, string $error): void
    {
        $final = (int)$job['attempts'] >= (int)$job['max_attempts'];
        $backoff = min(3600, 30 * (2 ** max(0, (int)$job['attempts'] - 1)));
        DB::query(
            "UPDATE queue_jobs SET status = ?, error = ?, reserved_at = NULL, reserved_by = NULL, available_at = ?, finished_at = ?, unique_key = IF(? = 'failed', NULL, unique_key) WHERE id = ?",
            [$final ? 'failed' : 'pending', mb_substr($error, 0, 5000), date('Y-m-d H:i:s', time() + $backoff), $final ? date('Y-m-d H:i:s') : null, $final ? 'failed' : 'pending', $job['id']]
        );
    }

    public static function cancel(int $id): void
    {
        DB::query("UPDATE queue_jobs SET status = 'cancelled', finished_at = NOW(), unique_key = NULL WHERE id = ? AND status = 'pending'", [$id]);
    }

    public static function stats(): array
    {
        return DB::all('SELECT queue, status, COUNT(*) c FROM queue_jobs GROUP BY queue, status');
    }
}
