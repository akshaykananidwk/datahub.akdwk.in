<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/** Dashboard & analytics — every number is computed from live database rows. */
final class StatsService
{
    public static function cards(int $tenantId): array
    {
        $jobs = DB::one('SELECT COUNT(*) total, SUM(status="completed") completed, SUM(status="running") running, SUM(status="failed") failed, SUM(status="queued") queued, SUM(status="paused") paused FROM extraction_jobs WHERE tenant_id = ? AND deleted_at IS NULL', [$tenantId]);
        $rec = DB::one('SELECT SUM(data_type="DEMO") demo, SUM(data_type="LIVE") live, SUM(is_duplicate=1) dups FROM business_records WHERE tenant_id = ? AND deleted_at IS NULL', [$tenantId]);
        $dev = DB::one('SELECT SUM(status="online") online, SUM(status="offline") offline, SUM(status="revoked") revoked FROM desktop_devices WHERE tenant_id = ? AND deleted_at IS NULL', [$tenantId]);
        return [
            'total_jobs' => (int)$jobs['total'], 'completed_jobs' => (int)$jobs['completed'], 'running_jobs' => (int)$jobs['running'],
            'failed_jobs' => (int)$jobs['failed'], 'queued_jobs' => (int)$jobs['queued'], 'paused_jobs' => (int)$jobs['paused'],
            'demo_records' => (int)$rec['demo'], 'live_records' => (int)$rec['live'], 'duplicate_records' => (int)$rec['dups'],
            'connected_devices' => (int)$dev['online'], 'disconnected_devices' => (int)$dev['offline'], 'revoked_devices' => (int)$dev['revoked'],
            'total_categories' => (int)DB::scalar('SELECT COUNT(*) FROM categories WHERE tenant_id = ? AND deleted_at IS NULL', [$tenantId]),
            'exported_files' => (int)DB::scalar('SELECT COUNT(*) FROM exported_files f JOIN export_jobs e ON e.id = f.export_job_id WHERE e.tenant_id = ?', [$tenantId]),
            'mock_source_records' => (int)DB::scalar('SELECT COUNT(*) FROM mock_businesses'),
        ];
    }

    public static function dailyJobs(int $tenantId, int $days = 14): array
    {
        $rows = DB::all('SELECT DATE(created_at) d, COUNT(*) total, SUM(status="completed") completed, SUM(status="failed") failed FROM extraction_jobs WHERE tenant_id = ? AND deleted_at IS NULL AND created_at >= CURDATE() - INTERVAL ? DAY GROUP BY DATE(created_at)', [$tenantId, $days - 1]);
        $map = [];
        foreach ($rows as $r) {
            $map[$r['d']] = $r;
        }
        $out = ['labels' => [], 'total' => [], 'completed' => [], 'failed' => []];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i day"));
            $out['labels'][] = date('d M', strtotime($d));
            $out['total'][] = (int)($map[$d]['total'] ?? 0);
            $out['completed'][] = (int)($map[$d]['completed'] ?? 0);
            $out['failed'][] = (int)($map[$d]['failed'] ?? 0);
        }
        return $out;
    }

    public static function categoryDistribution(int $tenantId, string $type = 'DEMO', int $limit = 10): array
    {
        $rows = DB::all('SELECT COALESCE(category_name, "Uncategorised") label, COUNT(*) c FROM business_records WHERE tenant_id = ? AND data_type = ? AND deleted_at IS NULL GROUP BY category_name ORDER BY c DESC LIMIT ?', [$tenantId, $type, $limit]);
        return ['labels' => array_column($rows, 'label'), 'values' => array_map('intval', array_column($rows, 'c'))];
    }

    public static function cityDistribution(int $tenantId, string $type = 'DEMO', int $limit = 10): array
    {
        $rows = DB::all('SELECT COALESCE(city, "Unknown") label, COUNT(*) c FROM business_records WHERE tenant_id = ? AND data_type = ? AND deleted_at IS NULL GROUP BY city ORDER BY c DESC LIMIT ?', [$tenantId, $type, $limit]);
        return ['labels' => array_column($rows, 'label'), 'values' => array_map('intval', array_column($rows, 'c'))];
    }

    public static function successRate(int $tenantId): array
    {
        $r = DB::one('SELECT SUM(status="completed") completed, SUM(status="failed") failed, SUM(status="cancelled") cancelled FROM extraction_jobs WHERE tenant_id = ? AND deleted_at IS NULL', [$tenantId]);
        $c = (int)$r['completed'];
        $f = (int)$r['failed'];
        $x = (int)$r['cancelled'];
        $finished = $c + $f + $x;
        $items = DB::one('SELECT SUM(i.status="done") done, SUM(i.status="failed") failed FROM extraction_job_items i JOIN extraction_jobs j ON j.id = i.job_id WHERE j.tenant_id = ?', [$tenantId]);
        $recTotal = (int)$items['done'] + (int)$items['failed'];
        return [
            'labels' => ['Completed', 'Failed', 'Cancelled'], 'values' => [$c, $f, $x],
            'job_rate' => $finished ? round($c / $finished * 100, 1) : null,
            'record_rate' => $recTotal ? round((int)$items['done'] / $recTotal * 100, 1) : null,
        ];
    }

    public static function deviceActivity(int $tenantId, int $hours = 24): array
    {
        $rows = DB::all('SELECT DATE_FORMAT(h.created_at, "%Y-%m-%d %H:00") hr, COUNT(DISTINCT h.device_id) devices, COUNT(*) beats, ROUND(AVG(h.cpu_percent),1) cpu FROM device_heartbeats h JOIN desktop_devices d ON d.id = h.device_id WHERE d.tenant_id = ? AND h.created_at >= NOW() - INTERVAL ? HOUR GROUP BY hr ORDER BY hr', [$tenantId, $hours]);
        $map = [];
        foreach ($rows as $r) {
            $map[$r['hr']] = $r;
        }
        $out = ['labels' => [], 'devices' => [], 'cpu' => []];
        for ($i = $hours - 1; $i >= 0; $i--) {
            $k = date('Y-m-d H:00', strtotime("-$i hour"));
            $out['labels'][] = date('H:00', strtotime($k));
            $out['devices'][] = (int)($map[$k]['devices'] ?? 0);
            $out['cpu'][] = isset($map[$k]) ? (float)$map[$k]['cpu'] : null;
        }
        return $out;
    }

    /** Records/minute per completed job (processing performance). */
    public static function performance(int $tenantId, int $limit = 15): array
    {
        $rows = DB::all('SELECT name, processed_records, TIMESTAMPDIFF(SECOND, started_at, completed_at) secs, execution_target FROM extraction_jobs WHERE tenant_id = ? AND status = "completed" AND started_at IS NOT NULL AND completed_at IS NOT NULL AND processed_records > 0 AND deleted_at IS NULL ORDER BY completed_at DESC LIMIT ?', [$tenantId, $limit]);
        $rows = array_reverse($rows);
        return [
            'labels' => array_map(fn($r) => mb_strimwidth((string)$r['name'], 0, 24, '…'), $rows),
            'values' => array_map(fn($r) => round((int)$r['processed_records'] / max(1, (int)$r['secs']) * 60, 1), $rows),
            'targets' => array_column($rows, 'execution_target'),
        ];
    }

    public static function recentActivity(int $tenantId, int $limit = 12): array
    {
        return DB::all('SELECT a.action, a.entity_type, a.entity_id, a.created_at, u.name user_name, d.name device_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id LEFT JOIN desktop_devices d ON d.id = a.device_id WHERE a.tenant_id = ? AND a.action NOT LIKE "auth.forbidden" ORDER BY a.id DESC LIMIT ?', [$tenantId, $limit]);
    }
}
