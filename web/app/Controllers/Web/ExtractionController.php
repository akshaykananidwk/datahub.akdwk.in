<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\JobService;
use App\Services\MockDataEngine;
use App\Services\Providers\ProviderRegistry;

final class ExtractionController extends Controller
{
    public function center(Request $req): Response
    {
        $t = Auth::tenantId();
        return $this->render('pages/extraction', [
            'categories' => DB::all('SELECT id, name FROM categories WHERE tenant_id = ? AND deleted_at IS NULL AND is_active = 1 ORDER BY sort_order, name', [$t]),
            'subcategories' => DB::all('SELECT s.name, s.category_id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.tenant_id = ? AND s.deleted_at IS NULL ORDER BY s.name', [$t]),
            'locations' => DB::all('SELECT city, district, state, country, postal_code, latitude, longitude FROM locations WHERE tenant_id = ? AND deleted_at IS NULL AND is_active = 1 ORDER BY state, city', [$t]),
            'devices' => DB::all('SELECT uuid, name, status, worker_status FROM desktop_devices WHERE tenant_id = ? AND deleted_at IS NULL AND status <> "revoked" ORDER BY status = "online" DESC, name', [$t]),
            'liveAvailable' => ProviderRegistry::get('google_places')->isConfigured(),
            'mockCount' => (int)DB::scalar('SELECT COUNT(*) FROM mock_businesses'),
            'activeJobs' => DB::all('SELECT j.*, d.name device_name, c.name category_name FROM extraction_jobs j LEFT JOIN desktop_devices d ON d.id = j.claimed_by_device_id LEFT JOIN categories c ON c.id = j.category_id WHERE j.tenant_id = ? AND j.deleted_at IS NULL AND (j.status IN ("queued","running","paused") OR j.updated_at > NOW() - INTERVAL 30 MINUTE) ORDER BY j.id DESC LIMIT 15', [$t]),
        ], 'Extraction Center');
    }

    public function create(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $job = JobService::create($req->post, Auth::id(), Auth::tenantId());
            flash('success', sprintf('Job "%s" created with %d source records.', $job['name'], $job['total_records']));
            return Response::redirect('/jobs/' . $job['uuid']);
        }, '/extraction');
    }

    public function history(Request $req): Response
    {
        $t = Auth::tenantId();
        $per = 20;
        $page = max(1, $req->int('page', 1));
        $w = ['j.tenant_id = ?', 'j.deleted_at IS NULL'];
        $a = [$t];
        $status = $req->str('status');
        if (in_array($status, ['queued', 'running', 'paused', 'completed', 'failed', 'cancelled'], true)) {
            $w[] = 'j.status = ?';
            $a[] = $status;
        }
        if (($q = $req->str('q', '', 100)) !== '') {
            $w[] = '(j.name LIKE ? OR j.keyword LIKE ? OR j.location_text LIKE ?)';
            $like = DB::like($q);
            array_push($a, $like, $like, $like);
        }
        if (in_array($src = $req->str('source'), \App\Services\JobService::SOURCES, true)) {
            $w[] = 'j.source_type = ?';
            $a[] = $src;
        }
        if (in_array($m = $req->str('mode'), ['demo', 'live'], true)) {
            $w[] = 'j.mode = ?';
            $a[] = $m;
        }
        $where = implode(' AND ', $w);
        $total = (int)DB::scalar("SELECT COUNT(*) FROM extraction_jobs j WHERE $where", $a);
        $jobs = DB::all("SELECT j.*, c.name category_name, d.name device_name FROM extraction_jobs j LEFT JOIN categories c ON c.id = j.category_id LEFT JOIN desktop_devices d ON d.id = j.claimed_by_device_id WHERE $where ORDER BY j.id DESC LIMIT ? OFFSET ?", array_merge($a, [$per, ($page - 1) * $per]));
        return $this->render('pages/jobs', ['jobs' => $jobs, 'pg' => $this->paginate($total, $page, $per), 'filters' => ['status' => $status, 'q' => $q, 'mode' => $m, 'source' => $src]], 'Extraction History');
    }

    public function show(Request $req, string $uuid): Response
    {
        $job = JobService::findByUuid($uuid);
        if (!$job || (int)$job['tenant_id'] !== Auth::tenantId()) {
            throw new HttpException(404, 'not_found', 'Job not found');
        }
        if ($job['source_type'] === 'VPS_BROWSER') {
            return Response::redirect('/remote-browser/jobs/' . $uuid);
        }
        $logs = DB::all('SELECT l.*, d.name device_name FROM extraction_job_logs l LEFT JOIN desktop_devices d ON d.id = l.device_id WHERE l.job_id = ? ORDER BY l.id DESC LIMIT 100', [$job['id']]);
        $failedItems = DB::all('SELECT source_ref, error FROM extraction_job_items WHERE job_id = ? AND status = "failed" ORDER BY seq LIMIT 50', [$job['id']]);
        $ext = DB::one('SELECT x.*, d.name device_name, d.uuid device_uuid, d.browser, d.extension_version ext_version FROM chrome_extension_jobs x JOIN chrome_extension_devices d ON d.id = x.device_id WHERE x.job_id = ?', [$job['id']]);
        $preview = DB::all('SELECT uuid, name, city, phone, rating, is_duplicate, data_type FROM business_records WHERE job_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 10', [$job['id']]);
        return $this->render('pages/job_show', ['job' => $job, 'logs' => $logs, 'failedItems' => $failedItems, 'preview' => $preview, 'ext' => $ext], 'Job: ' . $job['name']);
    }

    public function action(Request $req, string $uuid, string $action): Response
    {
        return $this->form($req, function () use ($uuid, $action) {
            $job = JobService::findByUuid($uuid);
            if (!$job || (int)$job['tenant_id'] !== Auth::tenantId()) {
                throw new HttpException(404, 'not_found', 'Job not found');
            }
            match ($action) {
                'pause' => JobService::pause((int)$job['id']),
                'resume' => JobService::resume((int)$job['id']),
                'cancel' => JobService::cancel((int)$job['id']),
                'retry' => JobService::retry((int)$job['id']),
                'delete' => JobService::delete((int)$job['id']),
                default => throw new HttpException(404, 'not_found', 'Unknown action'),
            };
            flash('success', 'Job ' . ($action === 'delete' ? 'deleted' : $action . ($action === 'retry' ? ' queued' : 'd')) . '.');
            return Response::redirect($action === 'delete' ? '/jobs' : '/jobs/' . $uuid);
        }, '/jobs/' . $uuid);
    }

    public function mock(Request $req): Response
    {
        return $this->render('pages/mock', [
            'stats' => (new MockDataEngine())->stats(),
            'byCategory' => DB::all('SELECT category_name, COUNT(*) c FROM mock_businesses GROUP BY category_name ORDER BY c DESC'),
            'byCity' => DB::all('SELECT city, COUNT(*) c FROM mock_businesses GROUP BY city ORDER BY c DESC LIMIT 30'),
            'sample' => DB::all('SELECT * FROM mock_businesses ORDER BY id DESC LIMIT 8'),
            'categories' => DB::all('SELECT id, name FROM categories WHERE deleted_at IS NULL AND is_active = 1 ORDER BY sort_order'),
        ], 'Mock Data Engine');
    }

    public function mockGenerate(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $count = max(1, min(20000, $req->int('count', 600)));
            $cats = array_filter(array_map('intval', (array)($req->post['category_ids'] ?? [])));
            $n = (new MockDataEngine())->generate($count, $req->str('seed') !== '' ? $req->int('seed') : null, $cats ?: null);
            Audit::log('mock.generated', 'mock_businesses', null, ['count' => $n]);
            flash('success', "Generated $n simulated (DEMO) business records.");
        }, '/mock-data');
    }

    public function mockImport(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $f = $req->files['dataset'] ?? null;
            if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                throw new HttpException(422, 'upload_failed', 'Please choose a CSV or JSON file to upload.');
            }
            if ($f['size'] > 20 * 1024 * 1024) {
                throw new HttpException(422, 'too_large', 'File exceeds the 20 MB limit.');
            }
            $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            $engine = new MockDataEngine();
            if ($ext === 'csv' && in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'], true)) {
                [$ins, $skip, $errs] = $engine->importCsv($f['tmp_name']);
            } elseif ($ext === 'json' && in_array($mime, ['application/json', 'text/plain'], true)) {
                [$ins, $skip, $errs] = $engine->importJson($f['tmp_name']);
            } else {
                throw new HttpException(422, 'invalid_type', 'Only .csv and .json files are accepted.');
            }
            Audit::log('mock.imported', 'mock_businesses', null, ['inserted' => $ins, 'skipped' => $skip, 'type' => $ext]);
            flash($ins ? 'success' : 'warning', "Imported $ins records as DEMO source data; skipped $skip." . ($errs ? ' ' . implode('; ', array_slice($errs, 0, 5)) : ''));
        }, '/mock-data');
    }

    public function mockPurge(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            if ($req->str('confirm') !== 'PURGE') {
                throw new HttpException(422, 'confirm', 'Type PURGE to confirm.');
            }
            $n = (new MockDataEngine())->purge();
            Audit::log('mock.purged', 'mock_businesses', null, ['deleted' => $n]);
            flash('success', "Removed $n simulated source records. Extracted DEMO records were not touched.");
        }, '/mock-data');
    }
}
