<?php
declare(strict_types=1);

use App\Core\DB;
use App\Core\Settings;
use App\Core\Uuid;
use App\Services\ExtensionService;
use App\Services\WorkerRunner;

$B = $GLOBALS['BASE'];
$A = $GLOBALS['ADMIN'];

/** Minimal client for the extension API (mirrors what the Chrome extension sends). */
final class ExtClient
{
    public ?string $access = null;
    public ?string $refresh = null;
    public string $installation;

    public function __construct(public string $base, public string $version = '1.0.0')
    {
        $this->installation = Uuid::v4();
    }

    public function req(string $method, string $path, ?array $body = null, bool $auth = true, ?string $token = null): array
    {
        $h = ['Content-Type: application/json', 'X-Extension-Version: ' . $this->version];
        if ($auth && ($token ?? $this->access)) {
            $h[] = 'Authorization: Bearer ' . ($token ?? $this->access);
        }
        $ch = curl_init($this->base . '/api/v1' . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = (string)curl_exec($ch);
        $st = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $st, 'json' => json_decode($raw, true), 'body' => $raw];
    }

    public function login(string $email, string $pw): array
    {
        $r = $this->req('POST', '/extension/auth/login', ['email' => $email, 'password' => $pw, 'device' => ['installation_id' => $this->installation, 'name' => 'Chrome on Test-PC', 'browser' => 'Chrome', 'browser_version' => '131.0.0.0', 'os' => 'Windows 11', 'extension_version' => $this->version]], false);
        if (($r['json']['success'] ?? false) === true) {
            $this->access = $r['json']['data']['access_token'];
            $this->refresh = $r['json']['data']['refresh_token'];
        }
        return $r;
    }
}

T::suite('Chrome extension API: authentication & devices');
$ext = new ExtClient($B);
$GLOBALS['EXT'] = $ext;
T::test('login registers an installation and returns rotating tokens + version info', function () use ($ext, $A) {
    $r = $ext->login($A['email'], $A['password']);
    eq(200, $r['status'], $r['body']);
    $d = $r['json']['data'];
    ok(str_starts_with($d['access_token'], 'akdx_') && str_starts_with($d['refresh_token'], 'akdy_'));
    eq('1.0.0', $d['version']['latest']);
    eq(false, $d['version']['update_available']);
    ok(in_array('extraction.create', $d['user']['permissions'], true));
    $dev = DB::one('SELECT * FROM chrome_extension_devices WHERE installation_id = ?', [$ext->installation]);
    eq('active', $dev['status']);
    eq('1.0.0', $dev['extension_version']);
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM chrome_extension_sessions WHERE access_token_hash = ? OR refresh_token_hash = ?', [$ext->access, $ext->refresh]), 'tokens stored hashed only');
});
T::test('wrong password → 401 invalid_credentials; no device created', function () use ($B, $A) {
    $c = new ExtClient($B);
    $r = $c->login($A['email'], 'wrong-password');
    eq(401, $r['status']);
    eq('invalid_credentials', $r['json']['error']['code']);
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM chrome_extension_devices WHERE installation_id = ?', [$c->installation]));
});
T::test('status endpoint: user, device, categories, testing mode, heartbeat recorded', function () use ($ext) {
    DB::query('UPDATE chrome_extension_devices SET last_seen_at = NOW() - INTERVAL 1 HOUR WHERE installation_id = ?', [$ext->installation]);
    $r = $ext->req('GET', '/extension/status');
    eq(200, $r['status'], $r['body']);
    eq('testing', $r['json']['data']['mode']);
    eq(false, $r['json']['data']['live_available']);
    ok(count($r['json']['data']['categories']) >= 20);
    ok(strtotime((string)DB::scalar('SELECT last_seen_at FROM chrome_extension_devices WHERE installation_id = ?', [$ext->installation])) > time() - 60, 'heartbeat updated');
});
T::test('token refresh rotates; reusing the old refresh token revokes all sessions', function () use ($B, $A) {
    $c = new ExtClient($B);
    $c->login($A['email'], $A['password']);
    DB::query('UPDATE chrome_extension_sessions s JOIN chrome_extension_devices d ON d.id = s.device_id SET s.access_expires_at = NOW() - INTERVAL 1 MINUTE WHERE d.installation_id = ?', [$c->installation]);
    eq('token_expired', $c->req('GET', '/extension/status')['json']['error']['code']);
    $old = $c->refresh;
    $r = $c->req('POST', '/extension/auth/refresh', ['refresh_token' => $old], false);
    eq(200, $r['status'], $r['body']);
    $c->access = $r['json']['data']['access_token'];
    $c->refresh = $r['json']['data']['refresh_token'];
    eq(200, $c->req('GET', '/extension/status')['status']);
    eq('invalid_token', $c->req('POST', '/extension/auth/refresh', ['refresh_token' => $old], false)['json']['error']['code'], 'reuse');
    eq('invalid_token', $c->req('GET', '/extension/status')['json']['error']['code'], 'all sessions revoked after reuse');
    eq(401, $c->req('POST', '/extension/auth/refresh', ['refresh_token' => $c->refresh], false)['status']);
});
T::test('logout ends the session server-side', function () use ($B, $A) {
    $c = new ExtClient($B);
    $c->login($A['email'], $A['password']);
    eq(200, $c->req('POST', '/extension/auth/logout', [])['status']);
    eq('invalid_token', $c->req('GET', '/extension/status')['json']['error']['code']);
    eq(401, $c->req('POST', '/extension/auth/refresh', ['refresh_token' => $c->refresh], false)['status']);
});
T::test('re-login from the same installation reuses the device and revokes older sessions', function () use ($B, $A) {
    $c = new ExtClient($B);
    $c->login($A['email'], $A['password']);
    $first = $c->access;
    $c->login($A['email'], $A['password']);
    eq(1, (int)DB::scalar('SELECT COUNT(*) FROM chrome_extension_devices WHERE installation_id = ?', [$c->installation]));
    eq('invalid_token', $c->req('GET', '/extension/status', null, true, $first)['json']['error']['code']);
    eq(200, $c->req('GET', '/extension/status')['status']);
});
T::test('admin revocation: 403 extension_revoked, re-login refused, restore allows login', function () use ($B, $A) {
    $c = new ExtClient($B);
    $c->login($A['email'], $A['password']);
    $id = (int)DB::scalar('SELECT id FROM chrome_extension_devices WHERE installation_id = ?', [$c->installation]);
    ExtensionService::revoke($id, $GLOBALS['ADMIN_ID']);
    eq(403, $c->req('GET', '/extension/status')['status']);
    eq('extension_revoked', $c->req('GET', '/extension/status')['json']['error']['code']);
    eq('extension_revoked', $c->req('POST', '/extension/auth/refresh', ['refresh_token' => $c->refresh], false)['json']['error']['code']);
    eq('extension_revoked', $c->login($A['email'], $A['password'])['json']['error']['code']);
    ExtensionService::restore($id, $GLOBALS['ADMIN_ID']);
    eq(200, $c->login($A['email'], $A['password'])['status']);
});
T::test('minimum supported version → 426 upgrade_required; update_available reported', function () use ($B, $A) {
    DB::query('INSERT INTO chrome_extension_versions (version, release_notes, download_url, is_active, released_at) VALUES ("1.2.0", "Test notes", "/extension", 1, NOW())');
    Settings::set('extension.min_version', '1.1.0');
    $old = new ExtClient($B, '1.0.0');
    $r = $old->login($A['email'], $A['password']);
    eq(426, $r['status']);
    eq('1.1.0', $r['json']['error']['min_version']);
    eq('1.2.0', $r['json']['error']['latest_version']);
    $mid = new ExtClient($B, '1.1.0');
    $r = $mid->login($A['email'], $A['password']);
    eq(200, $r['status'], $r['body']);
    eq(true, $r['json']['data']['version']['update_available']);
    eq('Test notes', $r['json']['data']['version']['release_notes']);
    $mid->version = '1.0.0';
    eq(426, $mid->req('GET', '/extension/status')['status'], 'bearer requests also gated');
    eq(true, (new ExtClient($B))->req('GET', '/extension/version', null, false)['json']['success']);
    Settings::set('extension.min_version', '1.0.0');
    DB::query('DELETE FROM chrome_extension_versions WHERE version = "1.2.0"');
});
T::test('unauthenticated and forged tokens are rejected; desktop/user tokens are not accepted', function () use ($ext) {
    eq(401, $ext->req('GET', '/extension/status', null, false)['status']);
    eq('invalid_token', $ext->req('GET', '/extension/status', null, true, 'akdx_forged')['json']['error']['code']);
    eq(401, $ext->req('GET', '/extension/status', null, true, 'akdu_userapitoken')['status']);
    eq(401, $ext->req('GET', '/extension/status', null, true, 'akda_devicetoken')['status']);
});

T::suite('Chrome extension API: jobs through the central engine');
T::test('create DEMO job from Google Maps context → source CHROME_EXTENSION, processed centrally', function () use ($ext) {
    $cat = (int)DB::scalar('SELECT id FROM categories WHERE name = "Hotels"');
    $r = $ext->req('POST', '/extension/jobs', ['mode' => 'demo', 'category_id' => $cat, 'keyword' => 'hotels', 'location' => 'Gujarat', 'limit' => 40,
        'context' => ['url' => 'https://www.google.com/maps/search/hotels+in+gujarat/@22.3,70.8,9z?entry=ttu', 'query' => 'hotels in gujarat', 'latitude' => 22.3, 'longitude' => 70.8, 'zoom' => 9]]);
    eq(201, $r['status'], $r['body']);
    $j = $r['json']['data'];
    eq('CHROME_EXTENSION', $j['source_type']);
    eq('DEMO', $j['data_type']);
    ok($j['total'] > 0, 'staged records');
    $x = DB::one('SELECT * FROM chrome_extension_jobs WHERE job_id = ?', [$j['id']]);
    eq('www.google.com', $x['context_host']);
    eq('hotels in gujarat', $x['search_query']);
    (new WorkerRunner())->run(60, true);
    $s = $ext->req('GET', '/extension/jobs/' . $j['uuid'])['json']['data'];
    eq('completed', $s['status']);
    eq(100.0, (float)$s['progress']);
    eq($s['total'] - $s['failed'], (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE job_id = ? AND source_type = "CHROME_EXTENSION" AND data_type = "DEMO"', [$j['id']]));
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE job_id = ? AND data_type = "LIVE"', [$j['id']]), 'simulated data never LIVE');
    $GLOBALS['EXT_JOB'] = $j;
    ok(count($ext->req('GET', '/extension/jobs')['json']['data']['items']) >= 1);
});
T::test('non-Google context URL is rejected; live mode refused without API key', function () use ($ext) {
    $r = $ext->req('POST', '/extension/jobs', ['keyword' => 'x', 'context' => ['url' => 'https://www.google.com.evil.example/maps/search/x']]);
    eq(422, $r['status']);
    eq(422, $ext->req('POST', '/extension/jobs', ['keyword' => 'x', 'context' => ['url' => 'http://www.google.com/maps/search/x']])['status'], 'https only');
    eq(422, $ext->req('POST', '/extension/jobs', ['keyword' => 'x', 'context' => ['url' => 'https://www.google.com/search?q=x']])['status'], 'non-maps google page');
    eq('provider_not_configured', $ext->req('POST', '/extension/jobs', ['mode' => 'live', 'keyword' => 'hotel'])['json']['error']['code']);
});
T::test('duplicate active job prevented across sources (central de-duplication)', function () use ($ext) {
    $r = $ext->req('POST', '/extension/jobs', ['keyword' => 'bank', 'location' => 'Surat', 'limit' => 10, 'execution_target' => 'server']);
    eq(201, $r['status']);
    $r2 = $ext->req('POST', '/extension/jobs', ['keyword' => 'bank', 'location' => 'Surat', 'limit' => 10, 'execution_target' => 'server']);
    eq(409, $r2['status']);
    eq('duplicate_job', $r2['json']['error']['code']);
    $GLOBALS['EXT_JOB2'] = $r['json']['data'];
});
T::test('pause / resume / stop from the extension', function () use ($ext) {
    $u = $GLOBALS['EXT_JOB2']['uuid'];
    eq('paused', $ext->req('POST', "/extension/jobs/$u/pause", [])['json']['data']['status']);
    eq('queued', $ext->req('POST', "/extension/jobs/$u/resume", [])['json']['data']['status']);
    eq('cancelled', $ext->req('POST', "/extension/jobs/$u/cancel", [])['json']['data']['status']);
    eq(409, $ext->req('POST', "/extension/jobs/$u/pause", [])['status']);
});
T::test('an installation cannot see or control jobs of other installations or website jobs', function () use ($B, $A, $ext) {
    $other = new ExtClient($B);
    $other->login($A['email'], $A['password']);
    eq(404, $other->req('GET', '/extension/jobs/' . $GLOBALS['EXT_JOB']['uuid'])['status']);
    eq(404, $other->req('POST', '/extension/jobs/' . $GLOBALS['EXT_JOB']['uuid'] . '/cancel', [])['status']);
    $webJob = DB::scalar('SELECT uuid FROM extraction_jobs WHERE source_type = "WEB" LIMIT 1');
    eq(404, $ext->req('GET', '/extension/jobs/' . $webJob)['status']);
});
T::test('viewer can sign in but cannot create jobs (RBAC shared with website)', function () use ($B) {
    $v = new ExtClient($B);
    eq(200, $v->login('viewer@test.local', 'Viewer12345pass')['status']);
    eq(403, $v->req('POST', '/extension/jobs', ['keyword' => 'hotel'])['status']);
});
T::test('extension cannot spoof job source through the website API', function () {
    $h = $GLOBALS['ADMIN_HTTP'];
    $tok = $h->csrf();
    $r = $h->req('POST', '/api/v1/jobs', ['keyword' => 'mall', 'limit' => 3, 'source_type' => 'CHROME_EXTENSION', '_source_type' => 'CHROME_EXTENSION'], ['X-CSRF-Token' => $tok], true);
    eq(201, $r['status'], $r['body']);
    eq('WEB', DB::scalar('SELECT source_type FROM extraction_jobs WHERE uuid = ?', [$r['json']['data']['uuid']]));
});
T::test('client logs stored; oversize batches rejected', function () use ($ext) {
    eq(200, $ext->req('POST', '/extension/logs', ['entries' => [['level' => 'info', 'event' => 'popup_opened', 'message' => 'ok'], ['level' => 'bogus', 'event' => 'x y!', 'message' => str_repeat('a', 900)]]])['status']);
    ok((int)DB::scalar('SELECT COUNT(*) FROM chrome_extension_logs WHERE event = "popup_opened"') >= 1);
    eq(500, mb_strlen((string)DB::scalar('SELECT message FROM chrome_extension_logs WHERE event = "x_y_" ORDER BY id DESC LIMIT 1')));
    eq(422, $ext->req('POST', '/extension/logs', ['entries' => array_fill(0, 51, ['event' => 'x'])])['status']);
});

T::suite('Chrome extension: website integration');
T::test('Data Management source filter separates Website / Desktop / Chrome Extension', function () {
    $h = $GLOBALS['ADMIN_HTTP'];
    $ext = (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE source_type = "CHROME_EXTENSION" AND data_type = "DEMO" AND deleted_at IS NULL');
    ok($ext > 0);
    eq($ext, App\Services\RecordQuery::count(['data_type' => 'DEMO', 'source' => 'CHROME_EXTENSION'], 1));
    ok(App\Services\RecordQuery::count(['data_type' => 'DEMO', 'source' => 'DESKTOP'], 1) > 0, 'desktop-processed records tagged DESKTOP');
    ok(App\Services\RecordQuery::count(['data_type' => 'DEMO', 'source' => 'WEB'], 1) > 0);
    $page = $h->get('/data?source=CHROME_EXTENSION&per=10');
    eq(200, $page['status']);
    ok(str_contains($page['body'], 'Chrome Extension'));
    eq(200, $h->get('/jobs?source=CHROME_EXTENSION')['status']);
    ok(str_contains($h->get('/jobs/' . $GLOBALS['EXT_JOB']['uuid'])['body'], 'Chrome on Test-PC'));
});
T::test('admin management page, download page and RBAC', function () use ($B) {
    $h = $GLOBALS['ADMIN_HTTP'];
    $p = $h->get('/extensions');
    eq(200, $p['status']);
    ok(str_contains($p['body'], 'Chrome on Test-PC') && str_contains($p['body'], 'Minimum supported version'));
    eq(200, $h->get('/extension')['status']);
    $viewer = new Http($B);
    $viewer->login('viewer@test.local', 'Viewer12345pass');
    eq(403, $viewer->get('/extensions')['status'], 'viewer cannot manage extensions');
    eq(200, $viewer->get('/extension')['status'], 'viewer can see the install guide');
});
T::test('admin revoke via website form signs the extension out immediately', function () use ($B, $A) {
    $c = new ExtClient($B);
    $c->login($A['email'], $A['password']);
    $uuid = DB::scalar('SELECT uuid FROM chrome_extension_devices WHERE installation_id = ?', [$c->installation]);
    $h = $GLOBALS['ADMIN_HTTP'];
    $tok = $h->csrf('/extensions');
    $h->post("/extensions/$uuid/revoke", ['_csrf' => $tok]);
    eq('extension_revoked', $c->req('GET', '/extension/status')['json']['error']['code']);
});
T::test('Google Place ID de-duplication for live provider records', function () {
    $job = JobService_createFakeLiveJob();
    $mk = fn($ref, $name) => ['source_ref' => $ref, 'name' => $name, 'city' => 'Rajkot', 'phone' => null];
    DB::query('INSERT INTO extraction_job_items (job_id, seq, source_ref, payload, status, batch_id) VALUES (?, 1, "gp:PLACE123", "{}", "leased", "b1"), (?, 2, "gp:PLACE123b", "{}", "leased", "b1"), (?, 3, "gp:PLACE123", "{}", "leased", "b2")', [$job, $job, $job]);
    DB::query('UPDATE extraction_job_items SET source_ref = "gp:PLACE123" WHERE job_id = ? AND seq = 3', [$job]);
    App\Services\JobService::submitResults($job, null, 'b1', [$mk('gp:PLACE123', 'Alpha Hotel'), $mk('gp:PLACE123b', 'Alpha Hotel')], []);
    App\Services\JobService::submitResults($job, null, 'b2', [$mk('gp:PLACE123', 'Alpha Hotel Renamed')], []);
    eq(2, (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE provider_place_id = "PLACE123"'));
    eq(1, (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE provider_place_id = "PLACE123" AND is_duplicate = 1'), 'same Place ID flagged duplicate even with a different name');
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE provider_place_id = "PLACE123b" AND is_duplicate = 1'), 'different Place ID is not a duplicate despite identical name/city');
    DB::query('DELETE FROM business_records WHERE job_id = ?', [$job]);
    DB::query('DELETE FROM extraction_jobs WHERE id = ?', [$job]);
});

/** A LIVE-provider job row for de-dup testing without calling Google (no API key used). */
function JobService_createFakeLiveJob(): int
{
    return DB::insert('extraction_jobs', ['uuid' => Uuid::v4(), 'tenant_id' => 1, 'name' => 'dedupe test', 'mode' => 'live', 'source_type' => 'WEB', 'provider' => 'google_places', 'params' => '{}', 'status' => 'running', 'execution_target' => 'server', 'created_at' => now()]);
}
