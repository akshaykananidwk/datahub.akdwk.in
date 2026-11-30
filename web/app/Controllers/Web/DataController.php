<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\ExportService;
use App\Services\RecordQuery;

final class DataController extends Controller
{
    private function filters(Request $req): array
    {
        $f = [];
        foreach (['data_type', 'source', 'q', 'category_id', 'city', 'state', 'job', 'min_rating', 'duplicates', 'sort', 'dir', 'has_phone', 'has_website'] as $k) {
            $v = $req->str($k, '', 200);
            if ($v !== '') {
                $f[$k] = $v;
            }
        }
        $f['data_type'] = in_array($f['data_type'] ?? '', ['DEMO', 'LIVE'], true) ? $f['data_type'] : 'DEMO';
        return $f;
    }

    public function index(Request $req): Response
    {
        $t = Auth::tenantId();
        $f = $this->filters($req);
        $per = in_array($req->int('per', 25), [10, 25, 50, 100], true) ? $req->int('per', 25) : 25;
        $page = max(1, $req->int('page', 1));
        $total = RecordQuery::count($f, $t);
        $pg = $this->paginate($total, $page, $per);
        return $this->render('pages/data', [
            'rows' => RecordQuery::page($f, $t, $pg['page'], $per),
            'pg' => $pg, 'f' => $f,
            'categories' => DB::all('SELECT id, name FROM categories WHERE tenant_id = ? AND deleted_at IS NULL ORDER BY sort_order, name', [$t]),
            'cities' => DB::column('SELECT DISTINCT city FROM business_records WHERE tenant_id = ? AND data_type = ? AND deleted_at IS NULL AND city IS NOT NULL ORDER BY city', [$t, $f['data_type']]),
            'counts' => DB::one('SELECT SUM(data_type="DEMO") demo, SUM(data_type="LIVE") live FROM business_records WHERE tenant_id = ? AND deleted_at IS NULL', [$t]),
            'job' => !empty($f['job']) ? DB::one('SELECT uuid, name FROM extraction_jobs WHERE uuid = ?', [$f['job']]) : null,
        ], 'Data Management');
    }

    public function show(Request $req, string $uuid): Response
    {
        $r = DB::one('SELECT r.*, j.uuid job_uuid, j.name job_name, d.name device_name FROM business_records r LEFT JOIN extraction_jobs j ON j.id = r.job_id LEFT JOIN desktop_devices d ON d.id = r.processed_by_device_id WHERE r.uuid = ? AND r.tenant_id = ? AND r.deleted_at IS NULL', [$uuid, Auth::tenantId()]);
        if (!$r) {
            throw new HttpException(404, 'not_found', 'Record not found');
        }
        $dups = DB::all('SELECT uuid, name, city, phone, extracted_at, is_duplicate FROM business_records WHERE tenant_id = ? AND dedupe_hash = ? AND data_type = ? AND id <> ? AND deleted_at IS NULL ORDER BY id LIMIT 20', [Auth::tenantId(), $r['dedupe_hash'], $r['data_type'], $r['id']]);
        return $this->render('pages/record', ['r' => $r, 'dups' => $dups], $r['name']);
    }

    public function delete(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $ids = array_values(array_filter((array)($req->post['ids'] ?? []), fn($x) => is_string($x) && preg_match('/^[0-9a-f-]{36}$/', $x)));
            if (!$ids) {
                throw new HttpException(422, 'nothing_selected', 'Select at least one record.');
            }
            $ids = array_slice($ids, 0, 1000);
            $n = DB::query('UPDATE business_records SET deleted_at = NOW() WHERE tenant_id = ? AND deleted_at IS NULL AND uuid IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', array_merge([Auth::tenantId()], $ids))->rowCount();
            Audit::log('records.deleted', 'business_record', null, ['count' => $n]);
            flash('success', "$n record(s) deleted.");
        }, '/data');
    }

    public function export(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $filters = $req->post;
            $filters['ids'] = (array)($req->post['ids'] ?? []);
            $res = ExportService::request((int)Auth::id(), Auth::tenantId(), $req->str('format'), $req->str('scope'), $filters);
            if ($res['download']) {
                flash('success', sprintf('Export ready (%d records). <a class="alert-link" href="%s">Download now</a> — link expires automatically.', $res['download']['rows'], e(url($res['download']['url']))), true);
            } else {
                flash('info', sprintf('%d records queued for background export. You will be notified when the file is ready.', $res['total']));
            }
            return Response::redirect('/exports');
        }, '/data');
    }

    public function exports(Request $req): Response
    {
        $isAdmin = Auth::can('settings.manage');
        $rows = DB::all(
            'SELECT e.*, f.uuid file_uuid, f.filename, f.size_bytes, f.expires_at, f.download_count, f.deleted_at file_deleted, u.name user_name
             FROM export_jobs e LEFT JOIN exported_files f ON f.export_job_id = e.id LEFT JOIN users u ON u.id = e.user_id
             WHERE e.tenant_id = ? ' . ($isAdmin ? '' : 'AND e.user_id = ' . (int)Auth::id()) . ' ORDER BY e.id DESC LIMIT 100',
            [Auth::tenantId()]
        );
        $t = Auth::tenantId();
        return $this->render('pages/exports', [
            'rows' => $rows,
            'categories' => DB::all('SELECT id, name FROM categories WHERE tenant_id = ? AND deleted_at IS NULL ORDER BY sort_order, name', [$t]),
            'jobs' => DB::all('SELECT uuid, name FROM extraction_jobs WHERE tenant_id = ? AND deleted_at IS NULL AND processed_records > 0 ORDER BY id DESC LIMIT 50', [$t]),
        ], 'Export Center');
    }

    public function download(Request $req, string $uuid): Response
    {
        [$path, $name, $mime] = ExportService::resolveDownload($uuid, $req->str('token', '', 100), (int)Auth::id(), Auth::can('settings.manage'));
        return Response::download($path, $name, $mime);
    }

    public function newLink(Request $req, string $uuid): Response
    {
        return $this->form($req, function () use ($uuid) {
            return Response::redirect(ExportService::newLink($uuid, (int)Auth::id(), Auth::can('settings.manage')));
        }, '/exports');
    }
}
