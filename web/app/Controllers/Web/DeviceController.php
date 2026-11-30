<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\DeviceService;

final class DeviceController extends Controller
{
    private function device(string $uuid): array
    {
        $d = DB::one('SELECT * FROM desktop_devices WHERE uuid = ? AND tenant_id = ? AND deleted_at IS NULL', [$uuid, Auth::tenantId()]);
        if (!$d) {
            throw new HttpException(404, 'not_found', 'Device not found');
        }
        return $d;
    }

    public function index(Request $req): Response
    {
        $t = Auth::tenantId();
        $newCode = $_SESSION['_pair_code'] ?? null;
        unset($_SESSION['_pair_code']); // plain code is shown exactly once
        $devices = DB::all('SELECT d.*, j.name current_job_name, j.uuid current_job_uuid, (SELECT COUNT(*) FROM extraction_jobs x WHERE x.claimed_by_device_id = d.id OR x.assigned_device_id = d.id) job_count FROM desktop_devices d LEFT JOIN extraction_jobs j ON j.id = d.current_job_id WHERE d.tenant_id = ? AND d.device_type = "desktop" AND d.deleted_at IS NULL ORDER BY FIELD(d.status, "online", "offline", "revoked"), d.name', [$t]);
        return $this->render('pages/devices', [
            'devices' => array_map([DeviceService::class, 'present'], $devices),
            'codes' => DB::all('SELECT code_hint, expires_at, used_at, created_at FROM device_pairing_codes WHERE tenant_id = ? ORDER BY id DESC LIMIT 5', [$t]),
            'releases' => DB::all('SELECT * FROM agent_releases ORDER BY id DESC LIMIT 5'),
            'newCode' => $newCode,
        ], 'Desktop Agents');
    }

    public function show(Request $req, string $uuid): Response
    {
        $d = $this->device($uuid);
        if (($d['device_type'] ?? 'desktop') === 'vps') {
            return Response::redirect('/vps/' . $uuid);
        }
        return $this->render('pages/device_show', [
            'd' => DeviceService::present($d),
            'jobs' => DB::all('SELECT uuid, name, status, processed_records, total_records, created_at FROM extraction_jobs WHERE (claimed_by_device_id = ? OR assigned_device_id = ?) AND deleted_at IS NULL ORDER BY id DESC LIMIT 20', [$d['id'], $d['id']]),
            'beats' => DB::all('SELECT * FROM device_heartbeats WHERE device_id = ? ORDER BY id DESC LIMIT 60', [$d['id']]),
            'commands' => DB::all('SELECT c.*, u.name user_name FROM device_commands c LEFT JOIN users u ON u.id = c.created_by WHERE c.device_id = ? ORDER BY c.id DESC LIMIT 20', [$d['id']]),
            'processed' => (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE processed_by_device_id = ?', [$d['id']]),
        ], 'Device: ' . $d['name']);
    }

    public function pairingCode(Request $req): Response
    {
        $code = DeviceService::createPairingCode(Auth::id(), Auth::tenantId());
        if ($req->wantsJson()) {
            return Response::ok($code, 201);
        }
        $_SESSION['_pair_code'] = $code;
        return Response::redirect('/devices');
    }

    public function action(Request $req, string $uuid, string $action): Response
    {
        return $this->form($req, function () use ($req, $uuid, $action) {
            $d = $this->device($uuid);
            switch ($action) {
                case 'rename':
                    DeviceService::rename((int)$d['id'], $req->str('name', '', 120));
                    flash('success', 'Device renamed.');
                    break;
                case 'revoke':
                    DeviceService::revoke((int)$d['id']);
                    flash('success', 'Device access revoked. Its tokens are invalid and it must be paired again.');
                    break;
                case 'remove':
                    DeviceService::remove((int)$d['id']);
                    flash('success', 'Device registration removed.');
                    return Response::redirect('/devices');
                case 'restart_worker':
                case 'pause_worker':
                case 'resume_worker':
                case 'disconnect':
                case 'check_update':
                    DeviceService::queueCommand((int)$d['id'], $action, [], Auth::id());
                    flash('success', 'Command "' . str_replace('_', ' ', $action) . '" queued; the agent receives it on its next heartbeat.');
                    break;
                default:
                    throw new HttpException(404, 'not_found', 'Unknown action');
            }
            return Response::redirect('/devices/' . $uuid);
        }, '/devices/' . $uuid);
    }

    public function saveRelease(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $d = Validator::validate($req->post, ['version' => 'required|regex:/^\d+\.\d+\.\d+$/', 'download_url' => 'required|url|max:500', 'sha256' => 'required|regex:/^[0-9a-f]{64}$/', 'signature' => 'required|max:200', 'notes' => 'max:2000']);
            if (!str_starts_with($d['download_url'], 'https://')) {
                throw HttpException::validation(['download_url' => 'Must be an https:// URL']);
            }
            $sig = base64_decode($d['signature'], true);
            if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
                throw HttpException::validation(['signature' => 'Must be a base64 Ed25519 signature (64 bytes).']);
            }
            DB::query('INSERT INTO agent_releases (version, download_url, sha256, signature, notes, is_active, created_by, created_at) VALUES (?,?,?,?,?,1,?,NOW()) ON DUPLICATE KEY UPDATE download_url = VALUES(download_url), sha256 = VALUES(sha256), signature = VALUES(signature), notes = VALUES(notes), is_active = 1', [$d['version'], $d['download_url'], $d['sha256'], $d['signature'], $d['notes'], Auth::id()]);
            Audit::log('agent_release.published', 'agent_release', $d['version']);
            flash('success', 'Desktop agent release ' . $d['version'] . ' published. Agents will verify its signature before installing.');
            return Response::redirect('/devices');
        }, '/devices');
    }
}
