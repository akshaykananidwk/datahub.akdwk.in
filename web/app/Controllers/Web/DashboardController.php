<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Services\DevProgress;
use App\Services\StatsService;

final class DashboardController extends Controller
{
    public function index(Request $req): Response
    {
        $t = Auth::tenantId();
        return $this->render('pages/dashboard', [
            'cards' => StatsService::cards($t),
            'activity' => StatsService::recentActivity($t),
            'recentJobs' => DB::all('SELECT j.uuid, j.name, j.status, j.total_records, j.processed_records, j.created_at, d.name device_name, j.execution_target FROM extraction_jobs j LEFT JOIN desktop_devices d ON d.id = j.claimed_by_device_id WHERE j.tenant_id = ? AND j.deleted_at IS NULL ORDER BY j.id DESC LIMIT 6', [$t]),
            'devices' => DB::all('SELECT uuid, name, status, worker_status, last_heartbeat_at, cpu_percent, ram_percent FROM desktop_devices WHERE tenant_id = ? AND deleted_at IS NULL AND status <> "revoked" ORDER BY status = "online" DESC, last_heartbeat_at DESC LIMIT 6', [$t]),
        ], 'Dashboard');
    }

    public function analytics(Request $req): Response
    {
        return $this->render('pages/analytics', ['cards' => StatsService::cards(Auth::tenantId())], 'Analytics');
    }

    public function progress(Request $req): Response
    {
        return $this->render('pages/progress', ['summary' => (new DevProgress())->summary()], 'Development Progress');
    }

    public function progressUpdate(Request $req, string $id): Response
    {
        return $this->form($req, function () use ($req, $id) {
            (new DevProgress())->setStatus((int)$id, $req->str('status'), $req->str('evidence', '', 500) ?: null);
            flash('success', 'Task updated.');
        }, '/progress');
    }
}
