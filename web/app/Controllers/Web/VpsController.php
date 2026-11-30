<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Config;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Services\DeviceService;
use App\Services\JobService;
use App\Services\VpsService;

/** VPS Browser Manager + Remote Browser Extraction. */
final class VpsController extends Controller
{
    private function vps(string $uuid): array
    {
        $d = DB::one('SELECT * FROM desktop_devices WHERE uuid = ? AND tenant_id = ? AND device_type = "vps" AND deleted_at IS NULL', [$uuid, Auth::tenantId()]);
        if (!$d) {
            throw new HttpException(404, 'not_found', 'VPS not found');
        }
        return self::decorate($d);
    }

    public static function decorate(array $d): array
    {
        $d = DeviceService::present($d);
        $d['meta'] = is_string($d['meta'] ?? null) ? (json_decode($d['meta'], true) ?: []) : ($d['meta'] ?? []);
        return $d;
    }

    private function findJob(string $uuid): array
    {
        $id = DB::scalar('SELECT id FROM extraction_jobs WHERE uuid = ? AND tenant_id = ? AND source_type = "VPS_BROWSER" AND deleted_at IS NULL', [$uuid, Auth::tenantId()]);
        $j = $id ? VpsService::find((int)$id) : null;
        if (!$j) {
            throw new HttpException(404, 'not_found', 'Browser job not found');
        }
        return $j;
    }

    private function vpsList(): array
    {
        return array_map([self::class, 'decorate'], DB::all('SELECT d.*, j.name current_job_name, j.uuid current_job_uuid FROM desktop_devices d LEFT JOIN extraction_jobs j ON j.id = d.current_job_id
            WHERE d.tenant_id = ? AND d.device_type = "vps" AND d.deleted_at IS NULL ORDER BY FIELD(d.status, "online", "offline", "revoked"), d.name', [Auth::tenantId()]));
    }

    private function recentJobs(?int $deviceId = null, int $limit = 25): array
    {
        return DB::all('SELECT j.uuid, j.name, j.status, j.processed_records, j.total_records, j.attempts, j.error_message, j.created_at, j.completed_at, b.workflow, b.current_step, b.http_status, d.name vps_name
            FROM extraction_jobs j JOIN browser_jobs b ON b.job_id = j.id JOIN desktop_devices d ON d.id = b.device_id
            WHERE j.tenant_id = ? AND j.source_type = "VPS_BROWSER" AND j.deleted_at IS NULL' . ($deviceId ? ' AND b.device_id = ' . (int)$deviceId : '') . ' ORDER BY j.id DESC LIMIT ' . $limit, [Auth::tenantId()]);
    }

    public function index(Request $req): Response
    {
        $newCode = $_SESSION['_vps_code'] ?? null;
        unset($_SESSION['_vps_code']); // shown exactly once
        return $this->render('pages/vps', [
            'servers' => $this->vpsList(),
            'jobs' => $this->recentJobs(null, 10),
            'config' => VpsService::config(),
            'release' => VpsService::workerRelease(),
            'retention' => (int)Settings::get('vps.screenshot_retention_days', 30),
            'newCode' => $newCode,
            'siteUrl' => rtrim((string)Config::get('app.url', ''), '/'),
            'codes' => DB::all('SELECT code_hint, expires_at, used_at, created_at FROM device_pairing_codes WHERE tenant_id = ? AND device_type = "vps" ORDER BY id DESC LIMIT 5', [Auth::tenantId()]),
        ], 'VPS Browser Manager');
    }

    public function pairingCode(Request $req): Response
    {
        $_SESSION['_vps_code'] = DeviceService::createPairingCode(Auth::id(), Auth::tenantId(), 'vps');
        return Response::redirect('/vps');
    }

    public function saveSettings(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $int = function (string $k, int $min, int $max) use ($req): string {
                $v = $req->post[$k] ?? '';
                if (!is_numeric($v) || (int)$v < $min || (int)$v > $max) {
                    throw HttpException::validation([$k => "must be between $min and $max"]);
                }
                return (string)(int)$v;
            };
            $domains = [];
            foreach (preg_split('/[\s,]+/', strtolower((string)($req->post['allowed_domains'] ?? ''))) ?: [] as $d) {
                $d = trim($d, ". \t");
                if ($d === '') {
                    continue;
                }
                if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $d) && !filter_var($d, FILTER_VALIDATE_IP)) {
                    throw HttpException::validation(['allowed_domains' => "\"$d\" is not a valid host name"]);
                }
                if (in_array($d, ['com', 'net', 'org', 'in', 'co', 'io'], true)) {
                    throw HttpException::validation(['allowed_domains' => "\"$d\" is too broad"]);
                }
                $domains[] = $d;
            }
            if (!$domains) {
                throw HttpException::validation(['allowed_domains' => 'At least one domain is required']);
            }
            $set = [
                'vps.headless' => !empty($req->post['headless']) ? '1' : '0',
                'vps.browser_timeout' => $int('browser_timeout', 10, 600),
                'vps.max_concurrent_jobs' => $int('max_concurrent_jobs', 1, 5),
                'devices.heartbeat_interval' => $int('heartbeat_interval', 10, 300),
                'vps.retry_count' => $int('retry_count', 0, 5),
                'vps.screenshot_full_page' => !empty($req->post['screenshot_full_page']) ? '1' : '0',
                'vps.screenshot_quality' => $int('screenshot_quality', 30, 100),
                'vps.screenshot_retention_days' => $int('screenshot_retention_days', 1, 365),
                'vps.session_cleanup' => !empty($req->post['session_cleanup']) ? '1' : '0',
                'vps.auto_restart' => !empty($req->post['auto_restart']) ? '1' : '0',
                'vps.auto_update_browser' => !empty($req->post['auto_update_browser']) ? '1' : '0',
                'vps.allowed_domains' => implode("\n", array_values(array_unique($domains))),
            ];
            foreach ($set as $k => $v) {
                Settings::set($k, $v);
            }
            Audit::log('vps.settings_saved', 'settings', 'vps', $set);
            flash('success', 'VPS browser settings saved. Workers apply them on their next heartbeat.');
            return Response::redirect('/vps');
        }, '/vps');
    }

    public function publishRelease(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $r = VpsService::publishWorkerRelease($req->post);
            Settings::set('vps.auto_update_worker', !empty($req->post['auto_update_worker']) ? '1' : '0');
            flash('success', 'VPS worker ' . $r['version'] . ' published. Signature verified; VPS workers verify it again before installing.');
            return Response::redirect('/vps');
        }, '/vps');
    }

    public function show(Request $req, string $uuid): Response
    {
        $d = $this->vps($uuid);
        return $this->render('pages/vps_show', [
            'd' => $d,
            'jobs' => $this->recentJobs((int)$d['id'], 20),
            'beats' => DB::all('SELECT * FROM device_heartbeats WHERE device_id = ? ORDER BY id DESC LIMIT 60', [$d['id']]),
            'commands' => DB::all('SELECT c.*, u.name user_name FROM device_commands c LEFT JOIN users u ON u.id = c.created_by WHERE c.device_id = ? ORDER BY c.id DESC LIMIT 25', [$d['id']]),
            'logs' => DB::all('SELECT l.*, j.uuid job_uuid, j.name job_name FROM extraction_job_logs l JOIN extraction_jobs j ON j.id = l.job_id WHERE l.device_id = ? ORDER BY l.id DESC LIMIT 100', [$d['id']]),
            'audit' => DB::all('SELECT action, created_at, ip FROM audit_logs WHERE device_id = ? ORDER BY id DESC LIMIT 20', [$d['id']]),
        ], 'VPS: ' . $d['name']);
    }

    public function action(Request $req, string $uuid, string $action): Response
    {
        return $this->form($req, function () use ($req, $uuid, $action) {
            $d = $this->vps($uuid);
            if (in_array($action, VpsService::COMMANDS, true)) {
                DeviceService::queueCommand((int)$d['id'], $action, [], Auth::id());
                flash('success', 'Command "' . str_replace('_', ' ', $action) . '" queued; the VPS receives it on its next heartbeat' . ($d['status'] === 'online' ? '.' : ' (it is offline now — the command waits up to 24 h).'));
                return Response::redirect('/vps/' . $uuid);
            }
            switch ($action) {
                case 'rename':
                    DeviceService::rename((int)$d['id'], $req->str('name', '', 120));
                    flash('success', 'VPS renamed.');
                    break;
                case 'revoke':
                    DeviceService::revoke((int)$d['id']);
                    flash('success', 'VPS access revoked. Its tokens are invalid; its queued browser jobs were failed. Pair it again to reconnect.');
                    break;
                case 'remove':
                    DeviceService::remove((int)$d['id']);
                    flash('success', 'VPS registration removed.');
                    return Response::redirect('/vps');
                default:
                    throw new HttpException(404, 'not_found', 'Unknown action');
            }
            return Response::redirect('/vps/' . $uuid);
        }, '/vps/' . $uuid);
    }

    // ---------------------------------------------------------------- Remote Browser Extraction

    public function extraction(Request $req): Response
    {
        return $this->render('pages/remote_browser', [
            'servers' => array_values(array_filter($this->vpsList(), fn($d) => $d['status'] !== 'revoked')),
            'workflows' => VpsService::WORKFLOWS,
            'jobs' => $this->recentJobs(null, 30),
            'domains' => VpsService::allowedDomains(),
        ], 'Remote Browser Extraction');
    }

    public function createJob(Request $req): Response
    {
        if ($req->wantsJson()) {
            return Response::ok(VpsService::createJob($req->json() ?: $req->post, Auth::id(), Auth::tenantId()), 201);
        }
        return $this->form($req, function () use ($req) {
            $j = VpsService::createJob($req->post, Auth::id(), Auth::tenantId());
            flash('success', 'Browser job queued for ' . $j['browser']['vps_name'] . '. Progress below is reported live by the VPS.');
            return Response::redirect('/remote-browser/jobs/' . $j['uuid']);
        }, '/remote-browser');
    }

    public function job(Request $req, string $uuid): Response
    {
        $j = $this->findJob($uuid);
        return $this->render('pages/remote_browser_job', [
            'j' => $j,
            'logs' => DB::all('SELECT * FROM extraction_job_logs WHERE job_id = ? ORDER BY id DESC LIMIT 200', [$j['id']]),
            'shots' => DB::all('SELECT uuid, step, mime, size_bytes, width, height, url, created_at FROM browser_screenshots WHERE job_id = ? ORDER BY id', [$j['id']]),
        ], 'Browser job: ' . $j['name']);
    }

    public function jobStatus(Request $req, string $uuid): Response
    {
        $j = $this->findJob($uuid);
        $b = $j['browser'];
        return Response::ok([
            'uuid' => $j['uuid'], 'status' => $j['status'], 'progress' => $j['progress'], 'processed_records' => (int)$j['processed_records'], 'total_records' => (int)$j['total_records'],
            'failed_records' => 0, 'current_step' => $b['current_step'] ?? null, 'current_url' => $b['current_url'] ?? null, 'http_status' => $b['http_status'] ?? null,
            'attempts' => (int)$j['attempts'], 'error' => $j['error_message'], 'vps_status' => $b['vps_status'] ?? null,
            'screenshots' => (int)DB::scalar('SELECT COUNT(*) FROM browser_screenshots WHERE job_id = ?', [$j['id']]),
        ]);
    }

    public function jobAction(Request $req, string $uuid, string $action): Response
    {
        return $this->form($req, function () use ($uuid, $action) {
            $j = $this->findJob($uuid);
            $id = (int)$j['id'];
            match ($action) {
                'pause' => JobService::pause($id),
                'resume' => JobService::resume($id),
                'cancel' => JobService::cancel($id),
                'retry' => VpsService::retry($id),
                'delete' => JobService::delete($id),
                default => throw new HttpException(404, 'not_found', 'Unknown action'),
            };
            flash('success', 'Browser job ' . ($action === 'retry' ? 're-queued' : $action . 'd') . '.');
            return Response::redirect($action === 'delete' ? '/remote-browser' : '/remote-browser/jobs/' . $uuid);
        }, '/remote-browser/jobs/' . $uuid);
    }

    /** Screenshots are served only to authenticated users with vps.view, never from a public path. */
    public function screenshot(Request $req, string $uuid): Response
    {
        $s = DB::one('SELECT s.* FROM browser_screenshots s JOIN extraction_jobs j ON j.id = s.job_id WHERE s.uuid = ? AND j.tenant_id = ?', [$uuid, Auth::tenantId()]);
        $file = $s ? VpsService::screenshotFile($s) : null;
        if (!$file) {
            throw new HttpException(404, 'not_found', 'Screenshot not found');
        }
        $res = Response::download($file, 'screenshot-' . $s['uuid'] . ($s['mime'] === 'image/png' ? '.png' : '.jpg'), (string)$s['mime']);
        if (!$req->str('download', '', 1)) {
            $res->headers['Content-Disposition'] = 'inline; filename="screenshot-' . $s['uuid'] . '"';
        }
        return $res;
    }
}
