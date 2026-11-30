<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Logger;

/**
 * Background worker: queue jobs, server-side extraction batches and scheduled
 * maintenance. Run as a daemon (`php bin/worker.php`) under systemd/supervisor or
 * every minute from cron (`php bin/worker.php --once --max-time=55`).
 */
final class WorkerRunner
{
    private string $id;
    private int $processed = 0;
    private int $startedAt;

    public function __construct(private ?\Closure $out = null, string $idPrefix = '')
    {
        $this->id = $idPrefix . gethostname() . ':' . getmypid() . ':' . bin2hex(random_bytes(2));
        $this->startedAt = time();
    }

    private function say(string $m): void
    {
        if ($this->out) {
            ($this->out)('[' . date('H:i:s') . "] $m");
        }
    }

    public function run(int $maxSeconds = 0, bool $once = false): void
    {
        $restartFlag = AKDH_ROOT . '/storage/worker.restart';
        $bootMtime = is_file($restartFlag) ? filemtime($restartFlag) : 0;
        $this->say("Worker {$this->id} started");
        while (true) {
            $this->beat('running');
            $did = false;
            $did = $this->runScheduled() || $did;
            $did = $this->runQueue() || $did;
            $did = $this->runServerJobs() || $did;
            clearstatcache();
            if (is_file($restartFlag) && filemtime($restartFlag) > $bootMtime) {
                $this->say('Restart requested (update applied); exiting so the supervisor restarts the worker');
                break;
            }
            if ($maxSeconds > 0 && time() - $this->startedAt >= $maxSeconds) {
                break;
            }
            if ($once && !$did) {
                break;
            }
            if (!$did) {
                sleep(2);
            }
        }
        $this->beat('stopped');
        $this->say('Worker stopped');
    }

    private function beat(string $status): void
    {
        DB::query(
            'INSERT INTO worker_heartbeats (worker_id, hostname, pid, status, jobs_processed, started_at, last_seen_at) VALUES (?,?,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE status = VALUES(status), jobs_processed = VALUES(jobs_processed), last_seen_at = NOW()',
            [$this->id, gethostname(), getmypid(), $status, $this->processed, date('Y-m-d H:i:s', $this->startedAt)]
        );
    }

    public function runQueue(): bool
    {
        $job = Queue::reserve($this->id);
        if (!$job) {
            return false;
        }
        $this->say("Queue #{$job['id']} {$job['handler']} (attempt {$job['attempts']})");
        try {
            match ($job['handler']) {
                'export' => ExportService::run((int)$job['payload']['export_id']),
                'stage_job' => JobService::stage((int)$job['payload']['job_id']),
                'backup' => (new BackupService())->create((string)($job['payload']['type'] ?? 'full'), (string)($job['payload']['reason'] ?? 'manual'), $job['payload']['user_id'] ?? null),
                default => throw new \RuntimeException('Unknown handler ' . $job['handler']),
            };
            Queue::complete((int)$job['id']);
            $this->processed++;
        } catch (\Throwable $e) {
            Queue::fail($job, $e->getMessage());
            Logger::error('Queue job failed', ['id' => $job['id'], 'handler' => $job['handler'], 'error' => $e->getMessage()], 'worker');
            if ($job['handler'] === 'stage_job' && (int)$job['attempts'] >= (int)$job['max_attempts']) {
                JobService::markFailed((int)$job['payload']['job_id'], 'Staging failed: ' . $e->getMessage());
            }
        }
        return true;
    }

    /** Process server-target extraction jobs, a few batches at a time. */
    public function runServerJobs(): bool
    {
        $job = JobService::claimNext(null);
        if (!$job) {
            return false;
        }
        $this->say("Server job #{$job['id']} {$job['name']}");
        try {
            for ($i = 0; $i < 20; $i++) {
                DB::query('UPDATE extraction_jobs SET claimed_at = NOW() WHERE id = ?', [$job['id']]);
                if (!JobService::processServerBatch((int)$job['id'])) {
                    break;
                }
                $this->processed++;
            }
            DB::query('UPDATE extraction_jobs SET claimed_at = NULL WHERE id = ? AND status <> "completed"', [$job['id']]);
        } catch (\Throwable $e) {
            JobService::markFailed((int)$job['id'], $e->getMessage());
        }
        return true;
    }

    public function runScheduled(): bool
    {
        $due = DB::all('SELECT * FROM scheduled_jobs WHERE is_enabled = 1 AND (next_run_at IS NULL OR next_run_at <= NOW()) ORDER BY next_run_at');
        foreach ($due as $s) {
            // optimistic claim so concurrent workers don't double-run
            $claimed = DB::query('UPDATE scheduled_jobs SET next_run_at = ? WHERE id = ? AND (next_run_at IS NULL OR next_run_at <= NOW())', [date('Y-m-d H:i:s', time() + (int)$s['interval_seconds']), $s['id']])->rowCount();
            if (!$claimed) {
                continue;
            }
            $t = microtime(true);
            try {
                $res = self::runTask((string)$s['handler']);
                DB::query('UPDATE scheduled_jobs SET last_run_at = NOW(), last_status = "ok", last_error = NULL, last_duration_ms = ? WHERE id = ?', [(int)((microtime(true) - $t) * 1000), $s['id']]);
                if ($res) {
                    $this->say("Scheduled {$s['name']}: $res");
                }
            } catch (\Throwable $e) {
                DB::query('UPDATE scheduled_jobs SET last_run_at = NOW(), last_status = "error", last_error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 500), $s['id']]);
                Logger::error('Scheduled task failed', ['task' => $s['name'], 'error' => $e->getMessage()], 'worker');
            }
        }
        return false;
    }

    public static function runTask(string $handler): int
    {
        return match ($handler) {
            'device_status_sweep' => DeviceService::sweep(),
            'release_stale_jobs' => JobService::releaseStale() + VpsService::sweepTimeouts(),
            'prune_screenshots' => VpsService::pruneScreenshots(),
            'cleanup_expired_exports' => ExportService::cleanupExpired(),
            'prune_telemetry' => DB::query('DELETE FROM device_heartbeats WHERE created_at < NOW() - INTERVAL 7 DAY')->rowCount()
                + DB::query('DELETE FROM device_nonces WHERE created_at < NOW() - INTERVAL 1 HOUR')->rowCount()
                + DB::query('DELETE FROM queue_jobs WHERE status IN ("done","cancelled") AND finished_at < NOW() - INTERVAL 7 DAY')->rowCount()
                + DB::query('DELETE FROM worker_heartbeats WHERE last_seen_at < NOW() - INTERVAL 1 DAY')->rowCount()
                + DB::query('DELETE FROM api_tokens WHERE expires_at < NOW() - INTERVAL 1 DAY')->rowCount()
                + DB::query('DELETE FROM device_tokens WHERE expires_at < NOW() - INTERVAL 1 DAY')->rowCount()
                + DB::query('DELETE FROM chrome_extension_sessions WHERE refresh_expires_at < NOW() - INTERVAL 1 DAY OR (revoked_at IS NOT NULL AND revoked_at < NOW() - INTERVAL 7 DAY)')->rowCount()
                + DB::query('DELETE FROM chrome_extension_logs WHERE created_at < NOW() - INTERVAL 90 DAY')->rowCount(),
            'scheduled_backup' => (int)(bool)(new BackupService())->create('full', 'scheduled'),
            default => throw new \RuntimeException('Unknown scheduled handler'),
        };
    }

    public function processed(): int
    {
        return $this->processed;
    }

    /** True when a cron/daemon worker (not a browser-triggered run) reported in the last 3 minutes. */
    public static function cronAlive(): bool
    {
        try {
            return (bool)DB::scalar('SELECT COUNT(*) FROM worker_heartbeats WHERE worker_id NOT LIKE "web:%" AND last_seen_at > NOW() - INTERVAL 3 MINUTE');
        } catch (\Throwable) {
            return true; // never block pages on this check
        }
    }

    /** Work currently waiting for a worker. */
    public static function backlog(): array
    {
        return [
            'server_jobs' => (int)DB::scalar('SELECT COUNT(*) FROM extraction_jobs WHERE status IN ("queued","running") AND execution_target = "server" AND deleted_at IS NULL'),
            'queue' => (int)DB::scalar('SELECT COUNT(*) FROM queue_jobs WHERE status = "pending" AND available_at <= NOW()'),
        ];
    }

    /**
     * Cron command for this server. Built from PHP_BINDIR without touching the filesystem:
     * hosts with open_basedir (aaPanel/BT, cPanel CageFS…) forbid even is_file() outside the site.
     */
    public static function suggestedCron(): string
    {
        return rtrim(PHP_BINDIR, '/') . '/php ' . AKDH_ROOT . '/bin/worker.php --once --max-time=55 --quiet';
    }

    public static function status(): array
    {
        return DB::all('SELECT * FROM worker_heartbeats WHERE last_seen_at > NOW() - INTERVAL 10 MINUTE ORDER BY last_seen_at DESC');
    }
}
