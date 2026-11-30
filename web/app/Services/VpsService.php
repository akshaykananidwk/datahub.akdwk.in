<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Settings;
use App\Core\Uuid;

/**
 * VPS Remote Browser (docs/VPS_PROTOCOL.md).
 * A VPS is a device of type "vps"; browser jobs are extraction_jobs with source_type VPS_BROWSER
 * plus one browser_jobs row. Progress counters on extraction_jobs count workflow steps
 * (total_records = number of steps), so progress always reflects real execution reported by the VPS.
 * Browser jobs never create business records: they only report page metadata and the search
 * context parsed from the URL.
 */
final class VpsService
{
    public const SOURCE = 'VPS_BROWSER';

    /** Strict allowlist of worker operations. Never shell. */
    public const COMMANDS = ['start_worker', 'stop_worker', 'restart_worker', 'restart_browser', 'health_check', 'update_browser', 'update_worker', 'disconnect'];

    public const WORKFLOWS = [
        'google_maps_search' => ['label' => 'Open Google Maps search', 'steps' => ['launch', 'navigate', 'wait_load', 'screenshot', 'context', 'finish']],
        'open_url' => ['label' => 'Open URL', 'steps' => ['launch', 'navigate', 'wait_load', 'screenshot', 'finish']],
        'page_check' => ['label' => 'Page load check', 'steps' => ['launch', 'navigate', 'wait_load', 'finish']],
    ];

    public const MAX_SCREENSHOT_BYTES = 5 * 1024 * 1024;
    public const MAX_SCREENSHOTS_PER_JOB = 30;

    // ---------------------------------------------------------------- settings

    public static function allowedDomains(): array
    {
        $raw = (string)Settings::get('vps.allowed_domains', "google.com\nexample.com");
        $out = [];
        foreach (preg_split('/[\s,]+/', strtolower($raw)) ?: [] as $d) {
            $d = trim($d, ". \t");
            if ($d !== '' && preg_match('/^[a-z0-9.\-:\[\]]+$/', $d)) {
                $out[] = $d;
            }
        }
        return array_values(array_unique($out));
    }

    /** Exact host or a subdomain of an allowlisted domain. IP literals only when listed exactly. */
    public static function hostAllowed(string $host, ?array $allow = null): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '') {
            return false;
        }
        $allow ??= self::allowedDomains();
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        foreach ($allow as $d) {
            $d = trim($d, '[]');
            if ($host === $d || (!$isIp && str_ends_with($host, '.' . $d))) {
                return true;
            }
        }
        return false;
    }

    public static function urlAllowed(string $url): bool
    {
        $p = parse_url($url);
        return is_array($p) && in_array(strtolower($p['scheme'] ?? ''), ['https', 'http'], true)
            && isset($p['host']) && !isset($p['user']) && !isset($p['pass']) && self::hostAllowed((string)$p['host']);
    }

    public static function config(): array
    {
        return [
            'headless' => Settings::bool('vps.headless', true),
            'browser_timeout_seconds' => max(10, min(600, (int)Settings::get('vps.browser_timeout', 60))),
            'max_concurrent_jobs' => max(1, min(5, (int)Settings::get('vps.max_concurrent_jobs', 1))),
            'heartbeat_interval' => (int)Settings::get('devices.heartbeat_interval', 30),
            'retry_count' => max(0, min(5, (int)Settings::get('vps.retry_count', 2))),
            'screenshot_full_page' => Settings::bool('vps.screenshot_full_page', false),
            'screenshot_quality' => max(30, min(100, (int)Settings::get('vps.screenshot_quality', 80))),
            'session_cleanup' => Settings::bool('vps.session_cleanup', true),
            'auto_restart' => Settings::bool('vps.auto_restart', true),
            'auto_update_browser' => Settings::bool('vps.auto_update_browser', false),
            'allowed_domains' => self::allowedDomains(),
            'auto_update_worker' => Settings::bool('vps.auto_update_worker', true),
            // signed worker release; the VPS root helper verifies the Ed25519 signature against the
            // public key pinned at install time before installing anything
            'worker_release' => self::workerRelease(),
        ];
    }

    // ---------------------------------------------------------------- signed worker releases

    public static function releaseMessage(string $version, string $sha256): string
    {
        return "akdh-vps-worker\n$version\n$sha256";
    }

    public static function workerRelease(): ?array
    {
        $r = json_decode((string)Settings::get('vps.worker_release', ''), true);
        return is_array($r) && isset($r['version'], $r['download_url'], $r['sha256'], $r['signature']) ? array_intersect_key($r, array_flip(['version', 'download_url', 'sha256', 'signature', 'published_at'])) : null;
    }

    /** Publish a worker release. The signature must verify against the site's trusted release key. */
    public static function publishWorkerRelease(array $in): array
    {
        $v = trim((string)($in['version'] ?? ''));
        $url = trim((string)($in['download_url'] ?? ''));
        $sha = strtolower(trim((string)($in['sha256'] ?? '')));
        $sig = trim((string)($in['signature'] ?? ''));
        if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,4}$/', $v)) {
            throw HttpException::validation(['version' => 'Use a version like 1.2.0']);
        }
        if (!preg_match('#^https://[^\s]{4,490}$#', $url) && !preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?/#', $url)) {
            throw HttpException::validation(['download_url' => 'Must be an https:// URL']);
        }
        if (!preg_match('/^[0-9a-f]{64}$/', $sha)) {
            throw HttpException::validation(['sha256' => 'Must be 64 hex characters']);
        }
        $raw = base64_decode($sig, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw HttpException::validation(['signature' => 'Must be a base64 Ed25519 signature']);
        }
        $pk = base64_decode((string)DB::scalar('SELECT public_key FROM update_configurations ORDER BY id LIMIT 1'), true);
        if (!$pk || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new HttpException(422, 'no_public_key', 'Set the release signing public key in Update Manager first.');
        }
        if (!sodium_crypto_sign_verify_detached($raw, self::releaseMessage($v, $sha), $pk)) {
            throw new HttpException(422, 'bad_signature', 'Signature does not verify against the trusted release key.');
        }
        $rel = ['version' => $v, 'download_url' => $url, 'sha256' => $sha, 'signature' => $sig, 'published_at' => date('c')];
        Settings::set('vps.worker_release', json_encode($rel, JSON_UNESCAPED_SLASHES));
        Audit::log('vps.worker_release_published', 'vps_worker', $v, ['sha256' => $sha]);
        return $rel;
    }

    // ---------------------------------------------------------------- telemetry

    /** Sanitise the heartbeat "vps" object (only known keys, bounded strings). */
    public static function telemetry(array $in): array
    {
        $v = is_array($in['vps'] ?? null) ? $in['vps'] : [];
        $s = static fn($k, $n = 120) => isset($v[$k]) && is_scalar($v[$k]) ? mb_substr((string)$v[$k], 0, $n) : null;
        $ip = $s('public_ip', 45);
        return [
            'hostname' => $s('hostname'), 'os' => $s('os', 160), 'public_ip' => $ip && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null,
            'internet_ok' => isset($v['internet_ok']) ? (bool)$v['internet_ok'] : null,
            'chrome_version' => $s('chrome_version', 40), 'python_version' => $s('python_version', 40), 'playwright_version' => $s('playwright_version', 40),
            'browser_status' => in_array($v['browser_status'] ?? null, ['running', 'idle', 'stopped', 'error', 'starting'], true) ? $v['browser_status'] : null,
            'current_url' => $s('current_url', 500), 'headless' => isset($v['headless']) ? (bool)$v['headless'] : null,
            'cpu_count' => isset($v['cpu_count']) && is_numeric($v['cpu_count']) ? (int)$v['cpu_count'] : null,
            'ram_total_mb' => isset($v['ram_total_mb']) && is_numeric($v['ram_total_mb']) ? (int)$v['ram_total_mb'] : null,
            'disk_total_gb' => isset($v['disk_total_gb']) && is_numeric($v['disk_total_gb']) ? round((float)$v['disk_total_gb'], 1) : null,
            'reported_at' => date('Y-m-d H:i:s'),
        ];
    }

    // ---------------------------------------------------------------- jobs (website side)

    public static function workflowSteps(string $workflow): array
    {
        return self::WORKFLOWS[$workflow]['steps'] ?? throw HttpException::validation(['workflow' => 'Unknown workflow']);
    }

    /** Resolve the start URL server-side. google_maps_search builds a plain Google Maps search URL. */
    public static function resolveUrl(string $workflow, string $command): string
    {
        $command = trim($command);
        if ($workflow === 'google_maps_search') {
            if (preg_match('#^https?://#i', $command)) {
                $url = $command;
            } else {
                $q = preg_replace('/\s+/', ' ', $command) ?? '';
                if (mb_strlen($q) < 2 || mb_strlen($q) > 200) {
                    throw HttpException::validation(['command' => 'Enter a search such as "hotels in dwarka" (2–200 characters).']);
                }
                $url = 'https://www.google.com/maps/search/' . rawurlencode($q);
            }
        } else {
            $url = $command;
        }
        if (strlen($url) > 1000 || filter_var($url, FILTER_VALIDATE_URL) === false || !self::urlAllowed($url)) {
            throw new HttpException(422, 'invalid_url', 'URL is not allowed. Only http(s) URLs on the allowed domains list (VPS Browser Manager → Settings) can be opened.', ['allowed_domains' => self::allowedDomains()]);
        }
        if ($workflow === 'google_maps_search') {
            $host = strtolower((string)parse_url($url, PHP_URL_HOST));
            if (!preg_match('/(^|\.)google\.[a-z.]+$/', $host) || !str_contains((string)parse_url($url, PHP_URL_PATH), '/maps')) {
                throw new HttpException(422, 'invalid_url', 'A Google Maps search must be a search text or a google.com/maps URL.');
            }
        }
        return $url;
    }

    /** Search context parsed only from the URL (never from page content). */
    public static function searchContext(string $url, string $fallbackQuery = ''): array
    {
        $ctx = ['query' => null, 'keyword' => null, 'location' => null, 'latitude' => null, 'longitude' => null];
        $path = rawurldecode((string)parse_url($url, PHP_URL_PATH));
        if (preg_match('#/maps/(?:search|place)/([^/@]+)#', $path, $m)) {
            $ctx['query'] = trim(str_replace('+', ' ', $m[1]));
        } else {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $qs);
            $ctx['query'] = isset($qs['q']) && is_string($qs['q']) ? trim($qs['q']) : null;
        }
        if (!$ctx['query'] && $fallbackQuery !== '' && !preg_match('#^https?://#i', $fallbackQuery)) {
            $ctx['query'] = $fallbackQuery;
        }
        if (preg_match('#@(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+)#', $path, $m) && abs((float)$m[1]) <= 90 && abs((float)$m[2]) <= 180) {
            $ctx['latitude'] = (float)$m[1];
            $ctx['longitude'] = (float)$m[2];
        }
        if ($ctx['query']) {
            $ctx['query'] = mb_substr($ctx['query'], 0, 200);
            $parts = preg_split('/\s+(?:in|near|at)\s+/i', $ctx['query'], 2) ?: [];
            $ctx['keyword'] = trim($parts[0] ?? '') ?: null;
            $ctx['location'] = isset($parts[1]) ? trim($parts[1]) : null;
        }
        return $ctx;
    }

    public static function vpsDevice(int|string $idOrUuid, int $tenantId): array
    {
        $d = DB::one('SELECT * FROM desktop_devices WHERE (id = ? OR uuid = ?) AND tenant_id = ? AND device_type = "vps" AND deleted_at IS NULL', [is_int($idOrUuid) ? $idOrUuid : 0, (string)$idOrUuid, $tenantId]);
        if (!$d) {
            throw HttpException::validation(['device_id' => 'Select a connected VPS browser']);
        }
        return $d;
    }

    public static function createJob(array $in, ?int $userId, int $tenantId = 1): array
    {
        $workflow = (string)($in['workflow'] ?? '');
        $steps = self::workflowSteps($workflow);
        $command = mb_substr(trim((string)($in['command'] ?? '')), 0, 500);
        if ($command === '') {
            throw HttpException::validation(['command' => 'Search command or URL is required']);
        }
        $dev = self::vpsDevice(is_numeric($in['device_id'] ?? null) ? (int)$in['device_id'] : (string)($in['device_id'] ?? ''), $tenantId);
        if ($dev['status'] === 'revoked') {
            throw HttpException::validation(['device_id' => 'This VPS is revoked. Pair it again first.']);
        }
        $url = self::resolveUrl($workflow, $command);
        $cfg = self::config();
        $dedupe = hash('sha256', json_encode([self::SOURCE, $workflow, $url, (int)$dev['id']]));
        $active = DB::one('SELECT uuid FROM extraction_jobs WHERE dedupe_key = ? AND status IN ("queued","running","paused") AND deleted_at IS NULL', [$dedupe]);
        if ($active && empty($in['allow_duplicate'])) {
            throw new HttpException(409, 'duplicate_job', 'An identical browser job is already active on this VPS.', ['job_uuid' => $active['uuid']]);
        }
        $ctx = self::searchContext($url, $command);
        $name = mb_substr(($workflow === 'google_maps_search' ? 'Maps: ' : self::WORKFLOWS[$workflow]['label'] . ': ') . ($ctx['query'] ?? $url), 0, 200);
        $now = date('Y-m-d H:i:s');
        $uuid = Uuid::v4();
        $jobId = DB::transaction(function () use ($uuid, $tenantId, $name, $workflow, $command, $url, $ctx, $steps, $dev, $dedupe, $userId, $now, $cfg) {
            $jobId = DB::insert('extraction_jobs', [
                'uuid' => $uuid, 'tenant_id' => $tenantId, 'name' => $name, 'mode' => Settings::get('app.mode', 'testing') === 'testing' ? 'demo' : 'live',
                'source_type' => self::SOURCE, 'provider' => 'vps_browser', 'keyword' => $ctx['keyword'] ? mb_substr($ctx['keyword'], 0, 200) : null,
                'location_text' => $ctx['location'] ? mb_substr($ctx['location'], 0, 300) : null,
                'params' => json_encode(['workflow' => $workflow, 'command' => $command, 'url' => $url, 'search_context' => $ctx], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'result_limit' => 0, 'execution_target' => 'agent', 'assigned_device_id' => $dev['id'], 'status' => 'queued',
                'total_records' => count($steps), 'max_attempts' => $cfg['retry_count'] + 1, 'dedupe_key' => $dedupe,
                'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::insert('browser_jobs', [
                'job_id' => $jobId, 'device_id' => $dev['id'], 'workflow' => $workflow, 'command' => $command, 'start_url' => $url,
                'steps' => json_encode($steps), 'timeout_seconds' => $cfg['browser_timeout_seconds'], 'max_retries' => $cfg['retry_count'], 'created_at' => $now,
            ]);
            return $jobId;
        });
        JobService::log($jobId, 'info', 'Browser job created for VPS ' . $dev['name'], ['workflow' => $workflow, 'url' => $url]);
        if ($dev['status'] !== 'online') {
            JobService::log($jobId, 'warning', 'VPS is offline; the job waits in the queue until it reconnects');
        }
        Audit::log('vps.job_create', 'extraction_job', $uuid, ['workflow' => $workflow, 'device' => $dev['uuid']]);
        return self::find($jobId);
    }

    public static function find(int $jobId): ?array
    {
        $j = JobService::find($jobId);
        if (!$j || $j['source_type'] !== self::SOURCE) {
            return null;
        }
        $b = DB::one('SELECT b.*, d.name vps_name, d.uuid vps_uuid, d.status vps_status FROM browser_jobs b JOIN desktop_devices d ON d.id = b.device_id WHERE b.job_id = ?', [$jobId]) ?: [];
        foreach (['steps', 'result'] as $k) {
            $b[$k] = isset($b[$k]) && is_string($b[$k]) ? json_decode($b[$k], true) : ($b[$k] ?? null);
        }
        $j['browser'] = $b;
        return $j;
    }

    /** Web retry: browser jobs restart from the first step with a fresh attempt budget. */
    public static function retry(int $jobId): array
    {
        $j = DB::one('SELECT * FROM extraction_jobs WHERE id = ? AND deleted_at IS NULL', [$jobId]);
        if (!$j || $j['source_type'] !== self::SOURCE) {
            throw new HttpException(404, 'not_found', 'Job not found');
        }
        if (!in_array($j['status'], ['failed', 'cancelled', 'completed'], true)) {
            throw new HttpException(409, 'invalid_state', 'Only failed, cancelled or completed jobs can be retried.');
        }
        DB::update('extraction_jobs', ['status' => 'queued', 'claimed_by_device_id' => null, 'claimed_at' => null, 'error_message' => null, 'completed_at' => null,
            'attempts' => 0, 'processed_records' => 0, 'failed_records' => 0, 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $jobId]);
        DB::update('browser_jobs', ['current_step' => null, 'result' => null, 'finished_at' => null, 'browser_session_id' => null], 'job_id = :id', ['id' => $jobId]);
        JobService::log($jobId, 'info', 'Browser job retried from the website');
        Audit::log('job.retry', 'extraction_job', $j['uuid']);
        return self::find($jobId);
    }

    // ---------------------------------------------------------------- jobs (VPS side)

    public static function requireVps(array $device): void
    {
        if (($device['device_type'] ?? 'desktop') !== 'vps') {
            throw new HttpException(403, 'wrong_device_type', 'This endpoint is only for VPS browser workers.');
        }
    }

    /** Lock a job owned by this VPS (FOR UPDATE inside the caller's transaction). */
    private static function ownJob(array $device, int $jobId): array
    {
        $j = DB::one('SELECT j.*, b.id b_id, b.steps, b.timeout_seconds, b.max_retries, b.browser_session_id, b.command, b.workflow, b.start_url FROM extraction_jobs j JOIN browser_jobs b ON b.job_id = j.id WHERE j.id = ? AND j.deleted_at IS NULL FOR UPDATE', [$jobId]);
        if (!$j) {
            throw new HttpException(404, 'not_found', 'Job not found');
        }
        if ((int)$j['claimed_by_device_id'] !== (int)$device['id']) {
            throw new HttpException(409, 'not_claimed', 'This job is not claimed by this VPS.');
        }
        return $j;
    }

    private static function payload(array $j): array
    {
        return [
            'id' => (int)$j['id'], 'uuid' => $j['uuid'], 'workflow' => $j['workflow'], 'command' => $j['command'], 'url' => $j['start_url'],
            'steps' => is_string($j['steps']) ? json_decode($j['steps'], true) : $j['steps'], 'browser_session_id' => $j['browser_session_id'],
            'timeout_seconds' => (int)$j['timeout_seconds'], 'attempt' => (int)$j['attempts'], 'status' => $j['status'],
            'screenshot' => ['full_page' => Settings::bool('vps.screenshot_full_page', false), 'quality' => (int)Settings::get('vps.screenshot_quality', 80)],
        ];
    }

    /**
     * Claim the next job. A VPS first gets back its own unfinished job (reconnect after a crash or
     * network loss) unless it reports it is already running it in active_job_ids.
     */
    public static function claimNext(array $device, array $activeJobIds = []): ?array
    {
        self::requireVps($device);
        $active = array_map('intval', $activeJobIds);
        return DB::transaction(function () use ($device, $active) {
            $held = DB::all('SELECT j.*, b.steps, b.timeout_seconds, b.browser_session_id, b.command, b.workflow, b.start_url FROM extraction_jobs j JOIN browser_jobs b ON b.job_id = j.id
                WHERE j.claimed_by_device_id = ? AND j.source_type = "VPS_BROWSER" AND j.status IN ("running","paused","queued") AND j.deleted_at IS NULL ORDER BY j.id FOR UPDATE', [$device['id']]);
            foreach ($held as $h) {
                if (!in_array((int)$h['id'], $active, true)) {
                    JobService::log((int)$h['id'], 'info', 'VPS re-claimed its unfinished job after reconnecting', [], (int)$device['id']);
                    DB::query('UPDATE extraction_jobs SET last_activity_at = NOW() WHERE id = ?', [$h['id']]);
                    return self::payload($h);
                }
            }
            if (count($held) >= self::config()['max_concurrent_jobs']) {
                return null;
            }
            while (true) {
                $row = DB::one('SELECT j.id, j.attempts, j.max_attempts FROM extraction_jobs j JOIN browser_jobs b ON b.job_id = j.id
                    WHERE j.source_type = "VPS_BROWSER" AND b.device_id = ? AND j.status IN ("queued","running") AND j.claimed_by_device_id IS NULL AND j.deleted_at IS NULL
                    ORDER BY j.id LIMIT 1 FOR UPDATE SKIP LOCKED', [$device['id']]);
                if (!$row) {
                    return null;
                }
                $attempt = (int)$row['attempts'] + 1;
                if ($attempt > max(1, (int)$row['max_attempts'])) {
                    self::finishFailed((int)$row['id'], 'Gave up after ' . ($attempt - 1) . ' attempts (VPS stopped responding or the browser kept failing)', (int)$device['id']);
                    continue;
                }
                $now = date('Y-m-d H:i:s');
                $session = Uuid::v4();
                DB::query('UPDATE extraction_jobs SET claimed_by_device_id = ?, claimed_at = ?, last_activity_at = ?, status = IF(status = "queued", "running", status), started_at = COALESCE(started_at, ?),
                    attempts = ?, processed_records = 0, error_message = NULL, updated_at = ? WHERE id = ?', [$device['id'], $now, $now, $now, $attempt, $now, $row['id']]);
                DB::query('UPDATE browser_jobs SET browser_session_id = ?, current_step = "launch", started_at = COALESCE(started_at, ?), result = NULL WHERE job_id = ?', [$session, $now, $row['id']]);
                JobService::log((int)$row['id'], 'info', "Claimed by VPS {$device['name']} (attempt $attempt, browser session $session)", [], (int)$device['id']);
                $j = DB::one('SELECT j.*, b.steps, b.timeout_seconds, b.browser_session_id, b.command, b.workflow, b.start_url FROM extraction_jobs j JOIN browser_jobs b ON b.job_id = j.id WHERE j.id = ?', [$row['id']]);
                return self::payload($j);
            }
        });
    }

    public static function progress(array $device, int $jobId, array $in): array
    {
        self::requireVps($device);
        return DB::transaction(function () use ($device, $jobId, $in) {
            $j = self::ownJob($device, $jobId);
            $steps = json_decode((string)$j['steps'], true) ?: [];
            $step = mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)($in['step'] ?? ''))) ?? '', 0, 40);
            $set = ['last_activity_at' => date('Y-m-d H:i:s')];
            $b = [];
            if ($step !== '' && $step !== 'waiting' && in_array($j['status'], ['running'], true)) {
                $idx = array_search($step, $steps, true);
                $done = $idx === false ? (int)$j['processed_records'] : min(count($steps) - 1, $idx + 1);
                $set['processed_records'] = max((int)$j['processed_records'], $done);
                $b['current_step'] = $step;
            }
            $cur = isset($in['current_url']) && is_string($in['current_url']) ? mb_substr($in['current_url'], 0, 1000) : null;
            if ($cur) {
                $b['current_url'] = $cur;
                if (!self::urlAllowed($cur) && !in_array($cur, ['about:blank'], true)) {
                    DB::update('extraction_jobs', $set, 'id = :id', ['id' => $jobId]);
                    self::finishFailed($jobId, 'Navigation left the allowed domains: ' . mb_substr((string)parse_url($cur, PHP_URL_HOST), 0, 120), (int)$device['id']);
                    return ['job_status' => 'failed', 'continue' => false];
                }
            }
            if (isset($in['http_status']) && is_numeric($in['http_status'])) {
                $b['http_status'] = max(0, min(999, (int)$in['http_status']));
            }
            DB::update('extraction_jobs', $set, 'id = :id', ['id' => $jobId]);
            if ($b) {
                DB::update('browser_jobs', $b, 'job_id = :id', ['id' => $jobId]);
            }
            if (!empty($in['message']) && $step !== 'waiting') {
                JobService::log($jobId, 'info', '[vps] ' . ($step ? "$step: " : '') . mb_substr((string)$in['message'], 0, 800), [], (int)$device['id']);
            }
            foreach (array_slice(is_array($in['log'] ?? null) ? $in['log'] : [], 0, 20) as $l) {
                if (is_array($l) && isset($l['message'])) {
                    $lvl = in_array($l['level'] ?? '', ['debug', 'info', 'warning', 'error'], true) ? $l['level'] : 'info';
                    JobService::log($jobId, $lvl, '[vps] ' . mb_substr((string)$l['message'], 0, 800), [], (int)$device['id']);
                }
            }
            return ['job_status' => $j['status'], 'continue' => $j['status'] === 'running'];
        });
    }

    public static function storageDir(): string
    {
        return AKDH_ROOT . '/storage/screenshots';
    }

    public static function screenshot(array $device, int $jobId, array $in): array
    {
        self::requireVps($device);
        $b64 = (string)($in['image_base64'] ?? '');
        if ($b64 === '' || strlen($b64) > (int)ceil(self::MAX_SCREENSHOT_BYTES * 4 / 3) + 4) {
            throw HttpException::validation(['image_base64' => 'Screenshot missing or larger than 5 MB']);
        }
        $bin = base64_decode($b64, true);
        if ($bin === false || strlen($bin) > self::MAX_SCREENSHOT_BYTES) {
            throw HttpException::validation(['image_base64' => 'Invalid base64 image']);
        }
        if (str_starts_with($bin, "\x89PNG\r\n\x1a\n")) {
            [$mime, $ext] = ['image/png', 'png'];
        } elseif (str_starts_with($bin, "\xFF\xD8\xFF")) {
            [$mime, $ext] = ['image/jpeg', 'jpg'];
        } else {
            throw HttpException::validation(['image_base64' => 'Only PNG or JPEG screenshots are accepted']);
        }
        $size = @getimagesizefromstring($bin);
        if (!$size || $size[0] < 1 || $size[1] < 1 || $size[0] > 10000 || $size[1] > 40000) {
            throw HttpException::validation(['image_base64' => 'Not a valid image']);
        }
        return DB::transaction(function () use ($device, $jobId, $in, $bin, $mime, $ext, $size) {
            $j = self::ownJob($device, $jobId);
            if (!in_array($j['status'], ['running', 'paused'], true)) {
                throw new HttpException(409, 'invalid_state', 'Job is ' . $j['status']);
            }
            if ((int)DB::scalar('SELECT COUNT(*) FROM browser_screenshots WHERE job_id = ?', [$jobId]) >= self::MAX_SCREENSHOTS_PER_JOB) {
                throw new HttpException(429, 'too_many_screenshots', 'Screenshot limit for this job reached');
            }
            $uuid = Uuid::v4();
            $rel = $j['uuid'] . '/' . $uuid . '.' . $ext;
            $dir = self::storageDir() . '/' . $j['uuid'];
            if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
                throw new HttpException(500, 'storage_error', 'Cannot store screenshot');
            }
            if (@file_put_contents(self::storageDir() . '/' . $rel, $bin, LOCK_EX) !== strlen($bin)) {
                throw new HttpException(500, 'storage_error', 'Cannot store screenshot');
            }
            $step = mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)($in['step'] ?? 'screenshot'))) ?: 'screenshot', 0, 40);
            DB::insert('browser_screenshots', [
                'uuid' => $uuid, 'job_id' => $jobId, 'device_id' => $device['id'], 'step' => $step, 'path' => $rel, 'mime' => $mime,
                'size_bytes' => strlen($bin), 'width' => $size[0], 'height' => $size[1],
                'url' => isset($in['url']) && is_string($in['url']) ? mb_substr($in['url'], 0, 1000) : null, 'sha256' => hash('sha256', $bin), 'created_at' => date('Y-m-d H:i:s'),
            ]);
            DB::query('UPDATE extraction_jobs SET last_activity_at = NOW() WHERE id = ?', [$jobId]);
            JobService::log($jobId, 'info', sprintf('[vps] Screenshot saved (%dx%d, %s KB)', $size[0], $size[1], number_format(strlen($bin) / 1024, 0)), [], (int)$device['id']);
            return ['screenshot_id' => $uuid];
        });
    }

    public static function complete(array $device, int $jobId, array $in): array
    {
        self::requireVps($device);
        return DB::transaction(function () use ($device, $jobId, $in) {
            $j = self::ownJob($device, $jobId);
            if ($j['status'] !== 'running') {
                if (in_array($j['status'], ['cancelled', 'completed', 'failed'], true)) {
                    return ['job_status' => $j['status']];
                }
                throw new HttpException(409, 'invalid_state', 'Job is ' . $j['status'] . '; resume it before completing.');
            }
            $r = is_array($in['result'] ?? null) ? $in['result'] : [];
            $final = isset($r['final_url']) && is_string($r['final_url']) ? mb_substr($r['final_url'], 0, 1000) : '';
            if ($final === '' || !self::urlAllowed($final)) {
                self::finishFailed($jobId, 'Completion rejected: final URL missing or outside the allowed domains', (int)$device['id']);
                return ['job_status' => 'failed'];
            }
            $status = isset($r['http_status']) && is_numeric($r['http_status']) ? (int)$r['http_status'] : null;
            $result = [
                'final_url' => $final, 'http_status' => $status, 'title' => isset($r['title']) && is_string($r['title']) ? mb_substr($r['title'], 0, 300) : null,
                'load_ms' => isset($r['load_ms']) && is_numeric($r['load_ms']) ? (int)$r['load_ms'] : null,
                'duration_ms' => isset($in['duration_ms']) && is_numeric($in['duration_ms']) ? (int)$in['duration_ms'] : null,
                // recomputed server-side from the URL — never trusted from the client
                'search_context' => self::searchContext($final, (string)$j['command']),
                'screenshots' => (int)DB::scalar('SELECT COUNT(*) FROM browser_screenshots WHERE job_id = ?', [$jobId]),
                'attempt' => (int)$j['attempts'],
            ];
            $now = date('Y-m-d H:i:s');
            DB::update('extraction_jobs', ['status' => 'completed', 'processed_records' => (int)$j['total_records'], 'completed_at' => $now, 'last_activity_at' => $now, 'updated_at' => $now], 'id = :id', ['id' => $jobId]);
            DB::update('browser_jobs', ['result' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'current_step' => 'finish', 'current_url' => $final, 'http_status' => $status, 'finished_at' => $now], 'job_id = :id', ['id' => $jobId]);
            JobService::log($jobId, 'info', sprintf('Browser job completed: HTTP %s, "%s" in %s ms', $status ?? '?', $result['title'] ?? '', $result['load_ms'] ?? '?'), [], (int)$device['id']);
            Notifier::jobFinished($jobId);
            return ['job_status' => 'completed'];
        });
    }

    public static function fail(array $device, int $jobId, array $in): array
    {
        self::requireVps($device);
        return DB::transaction(function () use ($device, $jobId, $in) {
            $j = self::ownJob($device, $jobId);
            if (in_array($j['status'], ['cancelled', 'completed', 'failed'], true)) {
                return ['job_status' => $j['status'], 'retry' => false];
            }
            $err = mb_substr(trim((string)($in['error'] ?? 'unknown error')), 0, 800) ?: 'unknown error';
            if (!empty($in['retryable']) && (int)$j['attempts'] < (int)$j['max_attempts']) {
                self::requeue($jobId, 'Attempt ' . $j['attempts'] . ' failed: ' . $err . ' — retrying', (int)$device['id']);
                return ['job_status' => 'queued', 'retry' => true];
            }
            self::finishFailed($jobId, 'VPS reported: ' . $err, (int)$device['id']);
            return ['job_status' => 'failed', 'retry' => false];
        });
    }

    private static function requeue(int $jobId, string $msg, ?int $deviceId): void
    {
        DB::query('UPDATE extraction_jobs SET status = IF(status = "paused", "paused", "queued"), claimed_by_device_id = NULL, claimed_at = NULL, processed_records = 0, updated_at = NOW() WHERE id = ?', [$jobId]);
        JobService::log($jobId, 'warning', $msg, [], $deviceId);
    }

    /** Terminal failure. Never marks anything completed. */
    public static function finishFailed(int $jobId, string $error, ?int $deviceId = null): void
    {
        $now = date('Y-m-d H:i:s');
        DB::update('extraction_jobs', ['status' => 'failed', 'error_message' => mb_substr($error, 0, 1000), 'completed_at' => $now, 'updated_at' => $now], 'id = :id', ['id' => $jobId]);
        DB::update('browser_jobs', ['finished_at' => $now], 'job_id = :id', ['id' => $jobId]);
        JobService::log($jobId, 'error', 'Job failed: ' . $error, [], $deviceId);
        Notifier::jobFinished($jobId);
    }

    // ---------------------------------------------------------------- maintenance

    /** Running jobs whose VPS is online but silent past the browser timeout are retried (or failed). */
    public static function sweepTimeouts(): int
    {
        $rows = DB::all('SELECT j.id, j.attempts, j.max_attempts, j.claimed_by_device_id FROM extraction_jobs j JOIN browser_jobs b ON b.job_id = j.id
            WHERE j.source_type = "VPS_BROWSER" AND j.status = "running" AND j.claimed_by_device_id IS NOT NULL
              AND j.last_activity_at < NOW() - INTERVAL (b.timeout_seconds + 120) SECOND');
        foreach ($rows as $r) {
            DB::transaction(function () use ($r) {
                if ((int)$r['attempts'] < (int)$r['max_attempts']) {
                    self::requeue((int)$r['id'], 'No progress from the VPS within the browser timeout; job returned to the queue', null);
                } else {
                    self::finishFailed((int)$r['id'], 'Timed out: no progress from the VPS within the browser timeout');
                }
            });
        }
        return count($rows);
    }

    /** Jobs of a revoked VPS can never run: fail them (never complete). */
    public static function onRevoke(int $deviceId): void
    {
        foreach (DB::column('SELECT j.id FROM extraction_jobs j JOIN browser_jobs b ON b.job_id = j.id WHERE b.device_id = ? AND j.status IN ("queued","running","paused")', [$deviceId]) as $id) {
            self::finishFailed((int)$id, 'VPS access was revoked');
        }
    }

    public static function pruneScreenshots(): int
    {
        $days = max(1, (int)Settings::get('vps.screenshot_retention_days', 30));
        $rows = DB::all('SELECT id, path FROM browser_screenshots WHERE created_at < NOW() - INTERVAL ? DAY LIMIT 500', [$days]);
        foreach ($rows as $r) {
            $f = self::storageDir() . '/' . $r['path'];
            if (UpdateService::safeRelPath((string)$r['path']) && is_file($f)) {
                @unlink($f);
                @rmdir(dirname($f));
            }
            DB::query('DELETE FROM browser_screenshots WHERE id = ?', [$r['id']]);
        }
        return count($rows);
    }

    public static function screenshotFile(array $s): ?string
    {
        if (!UpdateService::safeRelPath((string)$s['path'])) {
            Logger::warning('Rejected unsafe screenshot path', ['id' => $s['id'] ?? null], 'vps');
            return null;
        }
        $f = self::storageDir() . '/' . $s['path'];
        return is_file($f) ? $f : null;
    }
}
