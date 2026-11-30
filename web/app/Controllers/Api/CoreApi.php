<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\DevProgress;
use App\Services\DeviceService;
use App\Services\JobService;
use App\Services\Notifier;
use App\Services\RecordQuery;
use App\Services\StatsService;
use App\Services\UpdateService;

final class CoreApi
{
    private function jobId(string $id): int
    {
        $row = DB::one('SELECT id FROM extraction_jobs WHERE (uuid = ? OR id = ?) AND tenant_id = ? AND deleted_at IS NULL', [$id, ctype_digit($id) ? (int)$id : 0, Auth::tenantId()]);
        if (!$row) {
            throw new HttpException(404, 'not_found', 'Job not found');
        }
        return (int)$row['id'];
    }

    public function jobs(Request $req): Response
    {
        $per = max(1, min(100, $req->int('per_page', 20)));
        $page = max(1, $req->int('page', 1));
        $w = ['j.tenant_id = ?', 'j.deleted_at IS NULL'];
        $a = [Auth::tenantId()];
        if (($st = $req->str('status')) !== '' && in_array($st, ['queued', 'running', 'paused', 'completed', 'failed', 'cancelled'], true)) {
            $w[] = 'j.status = ?';
            $a[] = $st;
        }
        if (($ids = $req->str('ids', '', 2000)) !== '') {
            $list = array_slice(array_filter(explode(',', $ids), fn($x) => preg_match('/^[0-9a-f-]{36}$/', $x)), 0, 50) ?: ['none'];
            $w[] = 'j.uuid IN (' . implode(',', array_fill(0, count($list), '?')) . ')';
            array_push($a, ...$list);
        }
        $where = implode(' AND ', $w);
        $total = (int)DB::scalar("SELECT COUNT(*) FROM extraction_jobs j WHERE $where", $a);
        $rows = DB::all("SELECT j.*, c.name category_name, d.name device_name FROM extraction_jobs j LEFT JOIN categories c ON c.id = j.category_id LEFT JOIN desktop_devices d ON d.id = j.claimed_by_device_id WHERE $where ORDER BY j.id DESC LIMIT ? OFFSET ?", array_merge($a, [$per, ($page - 1) * $per]));
        return Response::ok(['items' => array_map([JobService::class, 'present'], $rows), 'total' => $total, 'page' => $page, 'per_page' => $per]);
    }

    public function createJob(Request $req): Response
    {
        return Response::ok(JobService::create($req->all(), Auth::id(), Auth::tenantId()), 201);
    }

    public function job(Request $req, string $id): Response
    {
        return Response::ok(JobService::find($this->jobId($id)));
    }

    public function jobLogs(Request $req, string $id): Response
    {
        $after = $req->int('after', 0);
        return Response::ok(DB::all('SELECT id, level, message, created_at FROM extraction_job_logs WHERE job_id = ? AND id > ? ORDER BY id DESC LIMIT 100', [$this->jobId($id), $after]));
    }

    public function jobResults(Request $req, string $id): Response
    {
        $jid = $this->jobId($id);
        $uuid = (string)DB::scalar('SELECT uuid FROM extraction_jobs WHERE id = ?', [$jid]);
        $per = max(1, min(500, $req->int('per_page', 50)));
        $page = max(1, $req->int('page', 1));
        $type = (string)DB::scalar('SELECT IF(provider = "mock", "DEMO", "LIVE") FROM extraction_jobs WHERE id = ?', [$jid]);
        $f = ['job' => $uuid, 'data_type' => $type];
        $rows = RecordQuery::page($f, Auth::tenantId(), $page, $per);
        $clean = array_map(fn($r) => array_diff_key($r, array_flip(['id', 'tenant_id', 'job_id', 'dedupe_hash', 'deleted_at', 'processed_by_device_id'])), $rows);
        return Response::ok(['items' => $clean, 'total' => RecordQuery::count($f, Auth::tenantId()), 'page' => $page, 'per_page' => $per]);
    }

    public function pause(Request $req, string $id): Response { return Response::ok(JobService::pause($this->jobId($id))); }
    public function resume(Request $req, string $id): Response { return Response::ok(JobService::resume($this->jobId($id))); }
    public function cancel(Request $req, string $id): Response { return Response::ok(JobService::cancel($this->jobId($id))); }
    public function retry(Request $req, string $id): Response { return Response::ok(JobService::retry($this->jobId($id))); }

    public function categories(Request $req): Response
    {
        $cats = DB::all('SELECT id, uuid, name, slug, icon, is_default FROM categories WHERE tenant_id = ? AND deleted_at IS NULL AND is_active = 1 ORDER BY sort_order, name', [Auth::tenantId()]);
        $subs = DB::all('SELECT s.uuid, s.name, s.category_id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.tenant_id = ? AND s.deleted_at IS NULL', [Auth::tenantId()]);
        foreach ($cats as &$c) {
            $c['subcategories'] = array_values(array_map(fn($s) => ['uuid' => $s['uuid'], 'name' => $s['name']], array_filter($subs, fn($s) => (int)$s['category_id'] === (int)$c['id'])));
        }
        return Response::ok($cats);
    }

    public function locations(Request $req): Response
    {
        return Response::ok(DB::all('SELECT uuid, country, state, district, city, postal_code, latitude, longitude FROM locations WHERE tenant_id = ? AND deleted_at IS NULL AND is_active = 1 ORDER BY state, city', [Auth::tenantId()]));
    }

    public function stats(Request $req): Response
    {
        $t = Auth::tenantId();
        return Response::ok([
            'cards' => StatsService::cards($t), 'daily_jobs' => StatsService::dailyJobs($t), 'categories' => StatsService::categoryDistribution($t),
            'cities' => StatsService::cityDistribution($t), 'success' => StatsService::successRate($t), 'devices' => StatsService::deviceActivity($t),
            'performance' => StatsService::performance($t), 'generated_at' => date('c'),
        ]);
    }

    public function devices(Request $req): Response
    {
        $rows = DB::all('SELECT d.*, j.name current_job_name FROM desktop_devices d LEFT JOIN extraction_jobs j ON j.id = d.current_job_id WHERE d.tenant_id = ? AND d.deleted_at IS NULL ORDER BY d.status = "online" DESC, d.name', [Auth::tenantId()]);
        return Response::ok(array_map([DeviceService::class, 'present'], $rows));
    }

    public function revokeDevice(Request $req): Response
    {
        $id = DB::scalar('SELECT id FROM desktop_devices WHERE uuid = ? AND tenant_id = ? AND deleted_at IS NULL', [$req->str('device_id'), Auth::tenantId()]);
        if (!$id) {
            throw new HttpException(404, 'not_found', 'Device not found');
        }
        DeviceService::revoke((int)$id);
        return Response::ok(['revoked' => true]);
    }

    public function pairingCode(Request $req): Response
    {
        return Response::ok(DeviceService::createPairingCode(Auth::id(), Auth::tenantId()), 201);
    }

    public function notifications(Request $req): Response
    {
        return Response::ok(['unread' => Notifier::unreadCount((int)Auth::id()), 'items' => Notifier::forUser((int)Auth::id(), 10)]);
    }

    public function updateCheck(Request $req): Response
    {
        return Response::ok((new UpdateService())->check());
    }

    public function updateApply(Request $req): Response
    {
        @set_time_limit(900);
        ignore_user_abort(true);
        return Response::ok((new UpdateService())->apply(Auth::id()));
    }

    public function progress(Request $req): Response
    {
        return Response::ok((new DevProgress())->summary());
    }

    /** Server-Sent Events stream of job progress (short-lived; EventSource reconnects). */
    public function stream(Request $req): Response
    {
        $ids = array_slice(array_filter(explode(',', $req->str('ids', '', 2000)), fn($x) => preg_match('/^[0-9a-f-]{36}$/', $x)), 0, 50);
        $tenant = Auth::tenantId();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close(); // don't block other requests from this user
        }
        @set_time_limit(40);
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
        $deadline = time() + 25;
        $last = '';
        echo "retry: 3000\n\n";
        while (time() < $deadline && !connection_aborted()) {
            $sql = 'SELECT uuid, status, total_records, processed_records, failed_records, duplicate_records, started_at, completed_at, claimed_by_device_id FROM extraction_jobs WHERE tenant_id = ? AND deleted_at IS NULL';
            $args = [$tenant];
            if ($ids) {
                $sql .= ' AND uuid IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                array_push($args, ...$ids);
            } else {
                $sql .= ' AND (status IN ("queued","running","paused") OR updated_at > NOW() - INTERVAL 1 MINUTE)';
            }
            $rows = DB::all($sql . ' ORDER BY id DESC LIMIT 50', $args);
            foreach ($rows as &$r) {
                $r['progress'] = (int)$r['total_records'] > 0 ? round($r['processed_records'] / $r['total_records'] * 100, 1) : ($r['status'] === 'completed' ? 100 : 0);
            }
            $payload = json_encode($rows);
            if ($payload !== $last) {
                echo "event: jobs\ndata: $payload\n\n";
                $last = $payload;
            } else {
                echo ": keepalive\n\n";
            }
            @flush();
            sleep(2);
        }
        return new Response('', 200, ['Content-Type' => 'text/event-stream']);
    }
}
