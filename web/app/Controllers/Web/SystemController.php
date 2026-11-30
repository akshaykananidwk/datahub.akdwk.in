<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Services\BackupService;
use App\Services\LocalReleaseSource;
use App\Services\Queue;
use App\Services\UpdateService;
use App\Services\WorkerRunner;

final class SystemController extends Controller
{
    // ---------------- API settings ----------------
    public function apiSettings(Request $req): Response
    {
        $cfgs = DB::all('SELECT * FROM api_configurations ORDER BY id');
        foreach ($cfgs as &$c) {
            $c['key_masked'] = $c['api_key_enc'] ? Crypto::mask((string)Crypto::decrypt($c['api_key_enc'])) : '';
            unset($c['api_key_enc']);
        }
        $usage = DB::all('SELECT provider, DATE(created_at) d, COUNT(*) calls, SUM(cost_units) units FROM api_usage_logs WHERE created_at > NOW() - INTERVAL 30 DAY GROUP BY provider, DATE(created_at) ORDER BY d DESC LIMIT 60');
        return $this->render('pages/api_settings', ['cfgs' => $cfgs, 'usage' => $usage, 'mode' => Settings::get('app.mode', 'testing')], 'API Settings');
    }

    public function saveApiSettings(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $provider = $req->str('provider');
            $cfg = DB::one('SELECT * FROM api_configurations WHERE provider = ?', [$provider]);
            if (!$cfg) {
                throw new HttpException(404, 'not_found', 'Unknown provider');
            }
            $data = ['updated_by' => Auth::id(), 'updated_at' => now()];
            if ($provider !== 'mock') {
                $key = trim((string)($req->post['api_key'] ?? ''));
                if ($key !== '') {
                    if (!preg_match('/^[A-Za-z0-9_\-]{20,100}$/', $key)) {
                        throw HttpException::validation(['api_key' => 'API key format looks invalid.']);
                    }
                    $data['api_key_enc'] = Crypto::encrypt($key);
                }
                if (!empty($req->post['clear_key'])) {
                    $data['api_key_enc'] = null;
                }
                $data['is_enabled'] = isset($req->post['is_enabled']) ? 1 : 0;
                $data['daily_quota'] = $req->int('daily_quota') ?: null;
                if ($data['is_enabled'] && empty($data['api_key_enc']) && empty($cfg['api_key_enc'])) {
                    throw HttpException::validation(['api_key' => 'An API key is required to enable this provider.']);
                }
            }
            DB::update('api_configurations', $data, 'id = :id', ['id' => $cfg['id']]);
            if (in_array($m = $req->str('app_mode'), ['testing', 'live'], true)) {
                Settings::set('app.mode', $m);
            }
            Audit::log('api.settings_saved', 'api_configuration', $provider, ['key_changed' => isset($data['api_key_enc'])]);
            flash('success', 'API settings saved. Keys are stored encrypted and never displayed.');
        }, '/api-settings');
    }

    // ---------------- updates ----------------
    public function updates(Request $req): Response
    {
        $cfg = UpdateService::config();
        $cfg['token_set'] = !empty($cfg['token_enc']);
        unset($cfg['token_enc']);
        return $this->render('pages/updates', [
            'cfg' => $cfg,
            'info' => $cfg['latest_info'] ? json_decode((string)$cfg['latest_info'], true) : null,
            'history' => DB::all('SELECT h.*, u.name user_name, b.uuid backup_uuid FROM update_history h LEFT JOIN users u ON u.id = h.started_by LEFT JOIN backups b ON b.id = h.backup_id ORDER BY h.id DESC LIMIT 20'),
            'installed' => app_version(),
            'migration' => (new \App\Services\Migrator())->currentVersion(),
            'pendingMigrations' => (new \App\Services\Migrator())->pending(),
        ], 'Update Manager');
    }

    public function saveUpdateConfig(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            UpdateService::saveConfig($req->post, Auth::id());
            flash('success', 'Update settings saved. The GitHub token is encrypted at rest and never shown again.');
        }, '/updates');
    }

    public function checkUpdate(Request $req): Response
    {
        return $this->form($req, function () {
            try {
                $info = (new UpdateService())->check();
            } catch (\RuntimeException $e) {
                throw new HttpException(502, 'github_error', 'Update check failed: ' . $e->getMessage());
            }
            flash($info['update_available'] ? 'success' : 'info', $info['update_available'] ? 'Update ' . $info['version'] . ' is available.' : 'No newer signed release available (latest: ' . ($info['version'] ?? 'none') . ').');
        }, '/updates');
    }

    public function applyUpdate(Request $req): Response
    {
        return $this->form($req, function () {
            @set_time_limit(900);
            ignore_user_abort(true);
            $h = (new UpdateService())->apply(Auth::id());
            flash($h['status'] === 'success' ? 'success' : 'danger', $h['status'] === 'success' ? 'Updated to ' . $h['to_version'] . '.' : 'Update ' . str_replace('_', ' ', $h['status']) . ': ' . $h['error_log']);
        }, '/updates');
    }

    /** Manual offline package: zip + SHA256SUMS + SHA256SUMS.sig (still signature-verified). */
    public function uploadUpdate(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $dir = storage_path('updates/upload-' . bin2hex(random_bytes(4)));
            mkdir($dir, 0770, true);
            foreach (['package' => null, 'sums' => 'SHA256SUMS', 'sig' => 'SHA256SUMS.sig'] as $field => $name) {
                $f = $req->files[$field] ?? null;
                if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || $f['size'] > 100 * 1024 * 1024) {
                    throw new HttpException(422, 'upload_failed', 'Upload the release zip, SHA256SUMS and SHA256SUMS.sig files.');
                }
                $target = $name ?? basename((string)$f['name']);
                if ($name === null && !preg_match('/^akdatahub-web-\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?\.zip$/', $target)) {
                    throw new HttpException(422, 'invalid_name', 'Package must be named akdatahub-web-<version>.zip');
                }
                move_uploaded_file($f['tmp_name'], $dir . '/' . $target);
            }
            @set_time_limit(900);
            $h = (new UpdateService(AKDH_ROOT, new LocalReleaseSource($dir)))->apply(Auth::id());
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
            flash($h['status'] === 'success' ? 'success' : 'danger', $h['status'] === 'success' ? 'Updated to ' . $h['to_version'] . '.' : 'Update ' . str_replace('_', ' ', $h['status']) . ': ' . $h['error_log']);
        }, '/updates');
    }

    /** Apply pending migrations after a manual file upload (no SSH needed). Takes a DB backup first. */
    public function runMigrations(Request $req): Response
    {
        return $this->form($req, function () {
            $m = new \App\Services\Migrator();
            if (!$m->pending()) {
                flash('info', 'The database is already up to date.');
                return null;
            }
            @set_time_limit(600);
            $backup = (new BackupService())->create('database', 'pre_update', Auth::id());
            try {
                $done = $m->migrate();
                (new \App\Services\Seeder())->run();
            } catch (\Throwable $e) {
                $restored = (new BackupService())->restore($backup, false, true);
                Audit::log('updates.migrate_failed', 'migration', null, ['error' => $e->getMessage()]);
                throw new HttpException(500, 'migration_failed', 'Migration failed and the database was restored from the backup taken just before: ' . $e->getMessage());
            }
            Audit::log('updates.migrated', 'migration', null, ['applied' => $done, 'backup' => $backup['uuid']]);
            flash('success', 'Database updated (' . implode(', ', $done) . '). A database backup was taken first.');
            return null;
        }, '/updates');
    }

    /** Process waiting work from the browser (works before cron is configured). */
    public function runWorkerNow(Request $req): Response
    {
        return $this->form($req, function () {
            ignore_user_abort(true);
            @set_time_limit(90);
            $before = WorkerRunner::backlog();
            $w = new WorkerRunner(null, 'web:');
            $w->run(25, true);
            $after = WorkerRunner::backlog();
            Audit::log('worker.run_from_browser', 'worker', null, ['before' => $before, 'after' => $after]);
            flash('success', sprintf('Worker ran for up to 25 s: %d batch(es)/task(s) processed. Waiting server jobs: %d → %d, queued tasks: %d → %d.%s',
                $w->processed(), $before['server_jobs'], $after['server_jobs'], $before['queue'], $after['queue'],
                ($after['server_jobs'] || $after['queue']) ? ' Click again to continue, or set up the cron job so this happens automatically.' : ''));
            return null;
        }, '/logs?tab=workers');
    }

    // ---------------- backups ----------------
    public function backups(Request $req): Response
    {
        return $this->render('pages/backups', [
            'rows' => DB::all('SELECT b.*, u.name user_name FROM backups b LEFT JOIN users u ON u.id = b.created_by WHERE b.deleted_at IS NULL ORDER BY b.id DESC LIMIT 50'),
            'settings' => ['retention' => Settings::get('backup.retention', 10), 'encrypt' => Settings::bool('backup.encrypt', true), 'scheduled' => (bool)DB::scalar('SELECT is_enabled FROM scheduled_jobs WHERE name = "scheduled_backup"')],
        ], 'Backup Manager');
    }

    public function createBackup(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $type = $req->str('type', 'full');
            if ($req->str('background') === '1') {
                Queue::push('backup', ['type' => $type, 'reason' => 'manual', 'user_id' => Auth::id()], 'maintenance');
                flash('info', 'Backup queued; the background worker will create it.');
                return null;
            }
            @set_time_limit(600);
            $b = (new BackupService())->create($type, 'manual', Auth::id());
            flash('success', 'Backup created (' . human_bytes((int)$b['size_bytes']) . ', ' . ($b['encrypted'] ? 'encrypted' : 'not encrypted') . ').');
        }, '/backups');
    }

    private function backup(string $uuid): array
    {
        $b = DB::one('SELECT * FROM backups WHERE uuid = ? AND deleted_at IS NULL AND status = "completed"', [$uuid]);
        if (!$b) {
            throw new HttpException(404, 'not_found', 'Backup not found');
        }
        return $b;
    }

    /** Downloads the encrypted artifact as stored (restore requires this installation's key). */
    public function downloadBackup(Request $req, string $uuid, string $part): Response
    {
        $b = $this->backup($uuid);
        $rel = $part === 'database' ? $b['db_path'] : ($part === 'files' ? $b['files_path'] : null);
        if (!$rel || !is_file(AKDH_ROOT . '/' . $rel)) {
            throw new HttpException(404, 'not_found', 'Backup part not available');
        }
        Audit::log('backup.downloaded', 'backup', $uuid, ['part' => $part]);
        return Response::download(AKDH_ROOT . '/' . $rel, 'akdatahub-' . $part . '-' . date('Ymd', strtotime((string)$b['created_at'])) . '-' . substr($uuid, 0, 8) . '.' . basename($rel), 'application/octet-stream');
    }

    public function restoreBackup(Request $req, string $uuid): Response
    {
        return $this->form($req, function () use ($req, $uuid) {
            if ($req->str('confirm') !== 'RESTORE') {
                throw new HttpException(422, 'confirm', 'Type RESTORE to confirm.');
            }
            $b = $this->backup($uuid);
            @set_time_limit(900);
            $svc = new BackupService();
            $svc->create('full', 'pre_restore', Auth::id()); // safety net
            $files = $req->str('files') === '1';
            $db = $req->str('database') === '1';
            if (!$files && !$db) {
                throw new HttpException(422, 'nothing', 'Choose files and/or database to restore.');
            }
            $r = $svc->restore($b, $files, $db, $files ? UpdateService::ALLOWLIST : null);
            flash('success', 'Restore completed: ' . json_encode($r) . '. A pre-restore backup was created first.');
        }, '/backups');
    }

    public function deleteBackup(Request $req, string $uuid): Response
    {
        return $this->form($req, function () use ($uuid) {
            (new BackupService())->delete($this->backup($uuid));
            flash('success', 'Backup deleted.');
        }, '/backups');
    }

    // ---------------- logs ----------------
    public function logs(Request $req): Response
    {
        $tab = in_array($req->str('tab'), ['system', 'audit', 'queue', 'workers'], true) ? $req->str('tab') : 'system';
        $per = 50;
        $page = max(1, $req->int('page', 1));
        $data = ['tab' => $tab, 'level' => $req->str('level'), 'q' => $req->str('q', '', 100)];
        if ($tab === 'system') {
            $w = '1=1';
            $a = [];
            if (in_array($data['level'], ['info', 'warning', 'error', 'critical'], true)) {
                $w .= ' AND level = ?';
                $a[] = $data['level'];
            }
            if ($data['q'] !== '') {
                $w .= ' AND message LIKE ?';
                $a[] = DB::like($data['q']);
            }
            $data['pg'] = $this->paginate((int)DB::scalar("SELECT COUNT(*) FROM system_logs WHERE $w", $a), $page, $per);
            $data['rows'] = DB::all("SELECT * FROM system_logs WHERE $w ORDER BY id DESC LIMIT $per OFFSET " . (($data['pg']['page'] - 1) * $per), $a);
        } elseif ($tab === 'audit') {
            $w = '1=1';
            $a = [];
            if ($data['q'] !== '') {
                $w .= ' AND (a.action LIKE ? OR a.entity_id LIKE ?)';
                array_push($a, DB::like($data['q']), DB::like($data['q']));
            }
            $data['pg'] = $this->paginate((int)DB::scalar("SELECT COUNT(*) FROM audit_logs a WHERE $w", $a), $page, $per);
            $data['rows'] = DB::all("SELECT a.*, u.name user_name, d.name device_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id LEFT JOIN desktop_devices d ON d.id = a.device_id WHERE $w ORDER BY a.id DESC LIMIT $per OFFSET " . (($data['pg']['page'] - 1) * $per), $a);
        } elseif ($tab === 'queue') {
            $data['rows'] = DB::all('SELECT id, queue, handler, status, attempts, max_attempts, error, created_at, finished_at FROM queue_jobs ORDER BY id DESC LIMIT 100');
            $data['stats'] = Queue::stats();
            $data['scheduled'] = DB::all('SELECT * FROM scheduled_jobs ORDER BY name');
        } else {
            $data['rows'] = WorkerRunner::status();
            $data['scheduled'] = DB::all('SELECT * FROM scheduled_jobs ORDER BY name');
        }
        return $this->render('pages/logs', $data, 'System Logs');
    }

    // ---------------- settings ----------------
    public const EDITABLE = [
        'app.name' => 'text', 'app.tagline' => 'text', 'jobs.batch_size' => 'int:1:200', 'jobs.max_limit' => 'int:1:20000',
        'jobs.stale_after' => 'int:60:3600', 'devices.heartbeat_interval' => 'int:10:300', 'devices.offline_after' => 'int:30:3600',
        'export.expiry_hours' => 'int:1:720', 'export.sync_threshold' => 'int:0:20000', 'backup.retention' => 'int:2:100',
        'backup.encrypt' => 'bool', 'maintenance_mode' => 'bool',
    ];

    public function settings(Request $req): Response
    {
        return $this->render('pages/settings', ['s' => Settings::all(), 'fields' => self::EDITABLE, 'scheduled' => DB::all('SELECT * FROM scheduled_jobs ORDER BY name'), 'php' => PHP_VERSION, 'db' => (string)DB::scalar('SELECT VERSION()')], 'System Settings');
    }

    public function saveSettings(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            foreach (self::EDITABLE as $k => $type) {
                $field = str_replace('.', '_', $k);
                if (str_starts_with($type, 'bool')) {
                    Settings::set($k, isset($req->post[$field]) ? '1' : '0');
                    continue;
                }
                if (!array_key_exists($field, $req->post)) {
                    continue;
                }
                $v = trim((string)$req->post[$field]);
                if (str_starts_with($type, 'int')) {
                    [, $min, $max] = explode(':', $type);
                    if (!ctype_digit($v) || (int)$v < (int)$min || (int)$v > (int)$max) {
                        throw HttpException::validation([$k => "Must be between $min and $max"]);
                    }
                } else {
                    $v = mb_substr($v, 0, 150);
                }
                Settings::set($k, $v);
            }
            $mf = AKDH_ROOT . '/storage/maintenance.flag';
            Settings::bool('maintenance_mode') ? @file_put_contents($mf, (string)time()) : @unlink($mf);
            foreach ((array)($req->post['scheduled'] ?? []) as $id => $on) {
                DB::query('UPDATE scheduled_jobs SET is_enabled = ? WHERE id = ?', [$on === '1' ? 1 : 0, (int)$id]);
            }
            Audit::log('settings.saved', 'system_settings');
            flash('success', 'Settings saved.');
        }, '/settings');
    }
}
