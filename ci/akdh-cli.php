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
    default => (function () use ($cmd) {
        fwrite(STDERR, "Unknown command: $cmd\n");
        exit(2);
    })(),
};
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
