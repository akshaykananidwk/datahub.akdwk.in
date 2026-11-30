<?php
declare(strict_types=1);

/**
 * CI helper that drives an installed AK DataHub instance from the command line
 * (used by the Windows end-to-end and update verification workflows).
 *   php ci/akdh-cli.php <command> [args...]     → prints JSON
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require (getenv('AKDH_APP_ROOT') ?: dirname(__DIR__) . '/web') . '/app/bootstrap.php';

use App\Core\DB;
use App\Services\DeviceService;
use App\Services\JobService;

$cmd = $argv[1] ?? '';
$a = array_slice($argv, 2);
$admin = (int)DB::scalar('SELECT id FROM users ORDER BY id LIMIT 1');
$dev = fn(string $name) => DB::one('SELECT id, uuid, name, status, worker_status, agent_version, last_heartbeat_at, hostname, os FROM desktop_devices WHERE name = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1', [$name]);

$out = match ($cmd) {
    'pair-code' => DeviceService::createPairingCode($admin),
    'device' => $dev($a[0]) ?? ['missing' => true],
    'create-job' => (function () use ($a, $dev, $admin) {
        $d = $dev($a[0]);
        $j = JobService::create(['keyword' => $a[2] ?? '', 'state' => $a[3] ?? '', 'limit' => (int)($a[1] ?? 100), 'device_id' => $d['uuid'] ?? null, 'allow_duplicate' => true, 'name' => 'CI job ' . date('His')], $admin);
        return ['id' => (int)$j['id'], 'total' => (int)$j['total_records']];
    })(),
    'job' => JobService::find((int)$a[0]),
    'records-by-device' => ['count' => (int)DB::scalar('SELECT COUNT(*) FROM business_records r JOIN desktop_devices d ON d.id = r.processed_by_device_id WHERE d.name = ?', [$a[0]])],
    'command' => ['id' => DeviceService::queueCommand((int)$dev($a[0])['id'], $a[1], [], $admin)],
    'command-status' => DB::one('SELECT id, type, status, message, acked_at FROM device_commands WHERE id = ?', [(int)$a[0]]),
    'publish-agent-release' => (function () use ($a, $admin) {
        DB::query('INSERT INTO agent_releases (version, download_url, sha256, signature, notes, is_active, created_by, created_at) VALUES (?,?,?,?,?,1,?,NOW()) ON DUPLICATE KEY UPDATE download_url = VALUES(download_url), sha256 = VALUES(sha256), signature = VALUES(signature), is_active = 1', [$a[0], $a[1], $a[2], $a[3], 'CI verification release', $admin]);
        return ['published' => $a[0]];
    })(),
    'heartbeats' => DB::all('SELECT h.created_at, h.worker_status, h.agent_version, h.cpu_percent, h.ram_percent FROM device_heartbeats h JOIN desktop_devices d ON d.id = h.device_id WHERE d.name = ? ORDER BY h.id DESC LIMIT 20', [$a[0]]),
    'job-logs' => DB::all('SELECT created_at, level, message FROM extraction_job_logs WHERE job_id = ? ORDER BY id', [(int)$a[0]]),
    'set-public-key' => (function () use ($a) {
        DB::query('UPDATE update_configurations SET public_key = ?, repo_owner = ?, repo_name = ?, token_enc = ?', [$a[0], $a[1] ?? null, $a[2] ?? null, isset($a[3]) && $a[3] !== '' ? App\Core\Crypto::encrypt($a[3]) : null]);
        return ['ok' => true];
    })(),
    'check-update' => (new App\Services\UpdateService())->check(),
    'apply-update' => (function () use ($admin) {
        $h = (new App\Services\UpdateService())->apply($admin);
        foreach (['steps', 'health_check', 'migrations_applied', 'rollback_details'] as $k) {
            $h[$k] = $h[$k] ? json_decode((string)$h[$k], true) : null;
        }
        return $h;
    })(),
    'table-exists' => ['exists' => (bool)DB::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$a[0]])],
    'backups' => DB::all('SELECT uuid, type, reason, status, encrypted, size_bytes, files_path, db_path, created_at FROM backups ORDER BY id'),
    'extension-job' => (function () use ($a) {
        $j = DB::one('SELECT j.id, j.uuid, j.status, j.source_type, j.provider, j.total_records, j.processed_records, j.failed_records, x.search_query, x.context_host, d.name device_name, d.extension_version FROM extraction_jobs j JOIN chrome_extension_jobs x ON x.job_id = j.id JOIN chrome_extension_devices d ON d.id = x.device_id WHERE j.uuid = ?', [$a[0] ?? '']);
        if (!$j) { return ['missing' => true]; }
        $j['data_type'] = $j['provider'] === 'mock' ? 'DEMO' : 'LIVE';
        $j['records'] = (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE job_id = ?', [$j['id']]);
        $j['records_by_source'] = DB::all('SELECT source_type, data_type, COUNT(*) c FROM business_records WHERE job_id = ? GROUP BY source_type, data_type', [$j['id']]);
        return $j;
    })(),
    // ---- VPS Remote Browser ----
    'vps-pair-code' => DeviceService::createPairingCode($admin, 1, 'vps'),
    'vps-settings' => (function () use ($a) {
        foreach ($a as $kv) { [$k, $v] = explode('=', $kv, 2); App\Core\Settings::set('vps.' . $k, str_replace('\\n', "\n", $v)); }
        return App\Services\VpsService::config();
    })(),
    'vps-device' => (function () use ($a) {
        $d = DB::one('SELECT id, uuid, name, device_type, status, worker_status, agent_version, last_heartbeat_at, hostname, os, cpu_percent, ram_percent, disk_percent, uptime_seconds, last_error, meta FROM desktop_devices WHERE device_type = "vps" AND deleted_at IS NULL' . (isset($a[0]) ? ' AND name = ?' : '') . ' ORDER BY id DESC LIMIT 1', isset($a[0]) ? [$a[0]] : []);
        if (!$d) { return ['missing' => true]; }
        $d['meta'] = json_decode((string)$d['meta'], true);
        $d['heartbeat_age'] = $d['last_heartbeat_at'] ? time() - strtotime($d['last_heartbeat_at']) : null;
        return $d;
    })(),
    'vps-job' => (function () use ($a, $admin) {
        $d = DB::one('SELECT uuid FROM desktop_devices WHERE device_type = "vps" AND deleted_at IS NULL AND status <> "revoked" ORDER BY id DESC LIMIT 1');
        $j = App\Services\VpsService::createJob(['device_id' => $d['uuid'] ?? '', 'workflow' => $a[0] ?? 'open_url', 'command' => $a[1] ?? '', 'allow_duplicate' => true], $admin);
        return ['id' => (int)$j['id'], 'uuid' => $j['uuid'], 'url' => $j['browser']['start_url']];
    })(),
    'vps-job-status' => (function () use ($a) {
        $j = App\Services\VpsService::find((int)($a[0] ?? 0));
        if (!$j) { return ['missing' => true]; }
        return ['id' => (int)$j['id'], 'uuid' => $j['uuid'], 'status' => $j['status'], 'source_type' => $j['source_type'], 'progress' => $j['progress'], 'attempts' => (int)$j['attempts'],
            'error' => $j['error_message'], 'current_step' => $j['browser']['current_step'] ?? null, 'browser_session_id' => $j['browser']['browser_session_id'] ?? null, 'result' => $j['browser']['result'] ?? null,
            'screenshots' => DB::all('SELECT uuid, step, mime, size_bytes, width, height, path, sha256 FROM browser_screenshots WHERE job_id = ? ORDER BY id', [$j['id']]),
            'logs' => DB::column('SELECT CONCAT(created_at, " [", level, "] ", message) FROM extraction_job_logs WHERE job_id = ? ORDER BY id', [$j['id']])];
    })(),
    'vps-command' => (function () use ($a, $admin) {
        $d = DB::one('SELECT id FROM desktop_devices WHERE device_type = "vps" AND deleted_at IS NULL ORDER BY id DESC LIMIT 1');
        return ['id' => DeviceService::queueCommand((int)$d['id'], $a[0] ?? '', [], $admin)];
    })(),
    'vps-publish-release' => (function () use ($a) {
        try {
            return App\Services\VpsService::publishWorkerRelease(['version' => $a[0] ?? '', 'download_url' => $a[1] ?? '', 'sha256' => $a[2] ?? '', 'signature' => $a[3] ?? '']);
        } catch (App\Core\HttpException $e) {
            return ['error' => $e->errorCode, 'message' => $e->getMessage()];
        }
    })(),
    'pause-job' => JobService::pause((int)($a[0] ?? 0))['status'],
    'resume-job' => JobService::resume((int)($a[0] ?? 0))['status'],
    'integrity' => (function () {
        $out = ['tables' => [], 'orphans' => [], 'ok' => true];
        foreach (DB::column('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"') as $t) {
            DB::assertIdentifier($t);
            $r = DB::all("CHECK TABLE `$t`");
            $status = strtolower((string)end($r)['Msg_text']);
            $out['tables'][$t] = $status;
            if ($status !== 'ok') { $out['ok'] = false; }
        }
        $fks = DB::all('SELECT TABLE_NAME t, COLUMN_NAME c, REFERENCED_TABLE_NAME rt, REFERENCED_COLUMN_NAME rc FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL');
        foreach ($fks as $fk) {
            foreach (['t', 'c', 'rt', 'rc'] as $k) { DB::assertIdentifier($fk[$k]); }
            $n = (int)DB::scalar("SELECT COUNT(*) FROM `{$fk['t']}` x LEFT JOIN `{$fk['rt']}` y ON x.`{$fk['c']}` = y.`{$fk['rc']}` WHERE x.`{$fk['c']}` IS NOT NULL AND y.`{$fk['rc']}` IS NULL");
            if ($n) { $out['orphans']["{$fk['t']}.{$fk['c']}"] = $n; $out['ok'] = false; }
        }
        $out['foreign_keys_checked'] = count($fks);
        $m = new App\Services\Migrator(AKDH_ROOT . '/database/migrations');
        $files = array_keys($m->available());
        $applied = $m->applied();
        $out['migrations'] = ['applied' => $applied, 'pending' => array_column($m->pending(), 'version'), 'applied_without_file' => array_values(array_diff($applied, $files))];
        if ($out['migrations']['pending'] || $out['migrations']['applied_without_file']) { $out['ok'] = false; }
        $out['counts'] = ['users' => (int)DB::scalar('SELECT COUNT(*) FROM users'), 'roles' => (int)DB::scalar('SELECT COUNT(*) FROM roles'), 'categories' => (int)DB::scalar('SELECT COUNT(*) FROM categories'), 'mock_businesses' => (int)DB::scalar('SELECT COUNT(*) FROM mock_businesses'), 'business_records' => (int)DB::scalar('SELECT COUNT(*) FROM business_records'), 'backups_completed' => (int)DB::scalar('SELECT COUNT(*) FROM backups WHERE status = "completed"'), 'backups_incomplete' => (int)DB::scalar('SELECT COUNT(*) FROM backups WHERE status <> "completed"')];
        if ($out['counts']['users'] < 1 || $out['counts']['categories'] < 20 || $out['counts']['mock_businesses'] < 500 || $out['counts']['backups_incomplete'] > 0) { $out['ok'] = false; }
        return $out;
    })(),
    default => (function () use ($cmd) {
        fwrite(STDERR, "Unknown command: $cmd\n");
        exit(2);
    })(),
};
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
