<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Auth;
use App\Core\Config;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Services\ExtensionService as X;
use App\Services\JobService;
use App\Services\Providers\ProviderRegistry;

/** Chrome extension endpoints — docs/EXTENSION_API.md */
final class ExtensionApi
{
    public function login(Request $req): Response
    {
        return Response::ok(X::login($req->json(), $req));
    }

    public function refresh(Request $req): Response
    {
        $rt = (string)($req->json()['refresh_token'] ?? '');
        if (!str_starts_with($rt, 'akdy_')) {
            throw new HttpException(401, 'invalid_token', 'Invalid refresh token');
        }
        return Response::ok(X::refresh($rt, $req));
    }

    public function logout(Request $req): Response
    {
        X::logout();
        return Response::ok(['logged_out' => true]);
    }

    public function version(Request $req): Response
    {
        $v = X::versionInfo($req->header('X-Extension-Version'));
        return Response::ok(['latest' => $v['latest'], 'min_supported' => $v['min_supported'], 'release_notes' => $v['release_notes'], 'download_url' => $v['download_url'], 'released_at' => $v['released_at']] + ($v['installed'] ? ['installed' => $v['installed'], 'update_available' => $v['update_available'], 'supported' => $v['supported']] : []));
    }

    public function status(Request $req): Response
    {
        $cur = X::$current;
        $u = $cur['user'];
        return Response::ok([
            'user' => ['uuid' => $u['uuid'], 'name' => $u['name'], 'email' => $u['email'], 'permissions' => array_keys(Auth::permissions())],
            'device' => ['device_id' => $cur['device']['uuid'], 'name' => $cur['device']['name'], 'status' => $cur['device']['status']],
            'version' => X::versionInfo($cur['device']['extension_version']),
            'mode' => Settings::get('app.mode', 'testing'),
            'live_available' => ProviderRegistry::get('google_places')->isConfigured(),
            'categories' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name']], DB::all('SELECT id, name FROM categories WHERE tenant_id = ? AND deleted_at IS NULL AND is_active = 1 ORDER BY sort_order, name', [(int)$u['tenant_id']])),
            'server_time' => time(),
            'dashboard_url' => rtrim((string)Config::get('app.url', ''), '/') . '/dashboard',
        ]);
    }

    public function createJob(Request $req): Response
    {
        if (!Auth::can('extraction.create')) {
            throw new HttpException(403, 'forbidden', 'You do not have permission to create extraction jobs.');
        }
        return Response::ok(X::createJob($req->json()), 201);
    }

    public function jobs(Request $req): Response
    {
        $rows = DB::all('SELECT j.id FROM extraction_jobs j JOIN chrome_extension_jobs x ON x.job_id = j.id WHERE x.device_id = ? AND j.deleted_at IS NULL ORDER BY j.id DESC LIMIT 20', [X::$current['device']['id']]);
        return Response::ok(['items' => array_map(fn($r) => X::presentJob(JobService::find((int)$r['id'])), $rows)]);
    }

    public function job(Request $req, string $uuid): Response
    {
        return Response::ok(X::presentJob(X::ownJob($uuid)));
    }

    public function action(Request $req, string $uuid, string $action): Response
    {
        if (!Auth::can('extraction.manage')) {
            throw new HttpException(403, 'forbidden', 'You do not have permission to manage jobs.');
        }
        $job = X::ownJob($uuid);
        match ($action) {
            'pause' => JobService::pause((int)$job['id']),
            'resume' => JobService::resume((int)$job['id']),
            'cancel' => JobService::cancel((int)$job['id']),
            default => throw new HttpException(404, 'not_found', 'Unknown action'),
        };
        X::log((int)X::$current['device']['id'], (int)X::$current['user']['id'], 'info', 'job_' . $action, 'Job ' . $uuid, null);
        return Response::ok(X::presentJob(JobService::find((int)$job['id'])));
    }

    public function logs(Request $req): Response
    {
        $entries = $req->json()['entries'] ?? [];
        if (!is_array($entries) || count($entries) > 50) {
            throw HttpException::validation(['entries' => 'Up to 50 log entries per request']);
        }
        $cur = X::$current;
        foreach ($entries as $e) {
            if (is_array($e)) {
                X::log((int)$cur['device']['id'], (int)$cur['user']['id'], (string)($e['level'] ?? 'info'), (string)($e['event'] ?? 'event'), isset($e['message']) ? (string)$e['message'] : null, $cur['device']['extension_version']);
            }
        }
        return Response::ok(['logged' => count($entries)]);
    }
}
