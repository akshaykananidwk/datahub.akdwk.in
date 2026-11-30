<?php
declare(strict_types=1);

use App\Core\DB;
use App\Core\Settings;
use App\Core\Uuid;
use App\Services\DeviceService;
use App\Services\JobService;
use App\Services\VpsService;
use App\Services\WorkerRunner;

/**
 * VPS Remote Browser (docs/VPS_PROTOCOL.md): pairing as type vps, telemetry, allowlisted commands,
 * browser-job lifecycle, locking, retry, timeout, offline handling, screenshots and web pages.
 * Runs without any external API. The real Chrome worker is exercised separately by vps/tests and
 * ci/vps-e2e.sh against this same backend.
 */
$B = $GLOBALS['BASE'];
$adminId = (int)DB::scalar('SELECT id FROM users WHERE email = ?', [$GLOBALS['ADMIN']['email']]);
$vadmin = new Http($B);
$vadmin->login($GLOBALS['ADMIN']['email'], $GLOBALS['ADMIN']['password']);
// test site itself is an allowed domain so workflows can target it
Settings::set('vps.allowed_domains', "google.com\nexample.com\n127.0.0.1");
Settings::set('vps.retry_count', '2');
Settings::flush();
const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

$vpsHeartbeat = static fn(FakeAgent $a, array $extra = []) => $a->call('POST', '/devices/heartbeat', array_merge([
    'agent_version' => '1.0.0', 'worker_status' => 'idle', 'cpu_percent' => 7.5, 'ram_percent' => 33, 'ram_used_mb' => 1300, 'disk_percent' => 41.2, 'uptime_seconds' => 120,
    'vps' => ['hostname' => 'vps-test', 'os' => 'Ubuntu 24.04.5 LTS', 'public_ip' => '203.0.113.10', 'internet_ok' => true, 'chrome_version' => '131.0.6778.85',
        'python_version' => '3.12.3', 'playwright_version' => '1.49.1', 'browser_status' => 'idle', 'headless' => true, 'evil_key' => 'dropped', 'cpu_count' => 4],
], $extra));

T::suite('VPS browser: pairing, telemetry & commands');
T::test('pairing code bound to type vps creates a vps device; desktop codes still create desktops', function () use ($B, $adminId, $vpsHeartbeat) {
    $code = DeviceService::createPairingCode($adminId, 1, 'vps');
    eq('vps', $code['device_type']);
    $v = new FakeAgent($B);
    $r = $v->pair($code['code'], 'VPS-1');
    eq(201, $r['status']);
    eq('vps', $r['json']['data']['device_type']);
    eq('vps', DB::scalar('SELECT device_type FROM desktop_devices WHERE uuid = ?', [$v->deviceId]));
    $GLOBALS['VPS1'] = $v;
    $d = new FakeAgent($B);
    $d->pair(DeviceService::createPairingCode($adminId)['code'], 'Desk-for-vps-test');
    eq('desktop', DB::scalar('SELECT device_type FROM desktop_devices WHERE uuid = ?', [$d->deviceId]));
    $GLOBALS['DESK_V'] = $d;
    $v2 = new FakeAgent($B);
    $v2->pair(DeviceService::createPairingCode($adminId, 1, 'vps')['code'], 'VPS-2');
    $GLOBALS['VPS2'] = $v2;
    $vpsHeartbeat($v2);
});
T::test('vps heartbeat stores sanitised telemetry and returns browser config', function () use ($vpsHeartbeat) {
    $v = $GLOBALS['VPS1'];
    $r = $vpsHeartbeat($v);
    eq(200, $r['status']);
    $cfg = $r['json']['data']['config'];
    eq(true, $cfg['headless']);
    eq(60, $cfg['browser_timeout_seconds']);
    ok(in_array('google.com', $cfg['allowed_domains'], true));
    $row = DB::one('SELECT * FROM desktop_devices WHERE uuid = ?', [$v->deviceId]);
    eq('41.2', (string)$row['disk_percent']);
    eq('vps-test', $row['hostname']);
    $m = json_decode($row['meta'], true);
    eq('131.0.6778.85', $m['chrome_version']);
    eq('203.0.113.10', $m['public_ip']);
    ok(!isset($m['evil_key']), 'unknown keys dropped');
    // desktop heartbeat is unchanged (no config key)
    $dr = $GLOBALS['DESK_V']->call('POST', '/devices/heartbeat', ['worker_status' => 'idle']);
    ok(!isset($dr['json']['data']['config']));
});
T::test('command allowlist is per device type; arbitrary commands are refused', function () use ($adminId) {
    $vid = (int)DB::scalar('SELECT id FROM desktop_devices WHERE uuid = ?', [$GLOBALS['VPS1']->deviceId]);
    $did = (int)DB::scalar('SELECT id FROM desktop_devices WHERE uuid = ?', [$GLOBALS['DESK_V']->deviceId]);
    foreach (VpsService::COMMANDS as $c) {
        ok(DeviceService::queueCommand($vid, $c, [], $adminId) > 0, $c);
    }
    throws(fn() => DeviceService::queueCommand($vid, 'rm -rf /', [], $adminId), 'invalid_command');
    throws(fn() => DeviceService::queueCommand($vid, 'shell', ['cmd' => 'id'], $adminId), 'invalid_command');
    throws(fn() => DeviceService::queueCommand($did, 'restart_browser', [], $adminId), 'invalid_command');
    $r = $GLOBALS['VPS1']->call('POST', '/devices/heartbeat', ['worker_status' => 'idle']);
    eq(VpsService::COMMANDS, array_column($r['json']['data']['commands'], 'type'));
    foreach ($r['json']['data']['commands'] as $c) {
        eq(200, $GLOBALS['VPS1']->call('POST', "/devices/commands/{$c['id']}/ack", ['status' => 'done', 'message' => $c['type'] === 'health_check' ? '{"chrome":"ok"}' : 'ok'])['status']);
    }
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM device_commands WHERE device_id = ? AND status <> "done"', [$vid]));
});
T::test('device types cannot use each other\'s job endpoints', function () {
    eq('wrong_device_type', $GLOBALS['DESK_V']->call('POST', '/vps/jobs/next')['json']['error']['code']);
    eq(403, $GLOBALS['DESK_V']->call('POST', '/vps/jobs/1/progress', ['step' => 'x'])['status']);
    eq('wrong_device_type', $GLOBALS['VPS1']->call('POST', '/agent/jobs/next')['json']['error']['code']);
});
T::test('unsigned / replayed requests to /vps/* are rejected', function () {
    $v = $GLOBALS['VPS1'];
    eq(401, $v->raw('POST', '/vps/jobs/next', [], false)['status']);
    $n = bin2hex(random_bytes(16));
    $v->call('POST', '/vps/jobs/next', [], ['nonce' => $n]);
    eq('replay_detected', $v->call('POST', '/vps/jobs/next', [], ['nonce' => $n])['json']['error']['code']);
});

T::suite('VPS browser: URL policy');
T::test('only http(s) URLs on allowed domains; Google Maps search URL built server-side', function () {
    eq('https://www.google.com/maps/search/hotels%20in%20dwarka', VpsService::resolveUrl('google_maps_search', '  hotels   in dwarka '));
    eq('https://www.google.com/maps/search/restaurants', VpsService::resolveUrl('google_maps_search', 'https://www.google.com/maps/search/restaurants'));
    eq('https://example.com/x', VpsService::resolveUrl('open_url', 'https://example.com/x'));
    eq('https://sub.example.com/', VpsService::resolveUrl('page_check', 'https://sub.example.com/'));
    foreach (['javascript:alert(1)', 'file:///etc/passwd', 'https://evil.com/', 'https://example.com.evil.com/', 'https://evilexample.com/', 'https://user:pw@example.com/', 'http://10.0.0.1/', 'http://169.254.169.254/latest/meta-data', 'ftp://example.com/'] as $u) {
        throws(fn() => VpsService::resolveUrl('open_url', $u), 'invalid_url', $u);
    }
    throws(fn() => VpsService::resolveUrl('google_maps_search', 'https://example.com/'), 'invalid_url');
    throws(fn() => VpsService::resolveUrl('google_maps_search', 'x'), 'Validation');
    throws(fn() => VpsService::workflowSteps('run_shell'), 'Validation');
});
T::test('search context is parsed from the URL only', function () {
    $c = VpsService::searchContext('https://www.google.com/maps/search/hotels+in+dwarka/@22.2394,68.9678,14z');
    eq('hotels in dwarka', $c['query']);
    eq('hotels', $c['keyword']);
    eq('dwarka', $c['location']);
    eq(22.2394, $c['latitude']);
    eq(68.9678, $c['longitude']);
    eq('cafe', VpsService::searchContext('https://www.google.com/maps?q=cafe')['query']);
    eq(null, VpsService::searchContext('https://example.com/')['query']);
});

T::suite('VPS browser: job lifecycle');
T::test('browser job is created as VPS_BROWSER, assigned to one VPS, deduplicated', function () use ($adminId) {
    $j = VpsService::createJob(['device_id' => $GLOBALS['VPS1']->deviceId, 'workflow' => 'google_maps_search', 'command' => 'hotels in dwarka'], $adminId);
    eq('VPS_BROWSER', $j['source_type']);
    eq('queued', $j['status']);
    eq(6, (int)$j['total_records']);
    eq(0.0, (float)$j['progress']);
    eq('https://www.google.com/maps/search/hotels%20in%20dwarka', $j['browser']['start_url']);
    $GLOBALS['VJOB'] = $j;
    throws(fn() => VpsService::createJob(['device_id' => $GLOBALS['VPS1']->deviceId, 'workflow' => 'google_maps_search', 'command' => 'hotels in dwarka'], $adminId), 'duplicate_job');
    throws(fn() => VpsService::createJob(['device_id' => $GLOBALS['DESK_V']->deviceId, 'workflow' => 'open_url', 'command' => 'https://example.com/'], $adminId), 'Validation');
    JobService::create(['mode' => 'demo', 'keyword' => 'vps-source-test', 'limit' => 1, 'execution_target' => 'server'], $adminId, 1, 'VPS_BROWSER');
    eq('WEB', DB::scalar('SELECT source_type FROM extraction_jobs ORDER BY id DESC LIMIT 1'), 'JobService never creates VPS_BROWSER jobs');
});
T::test('desktop agents and the server worker never claim browser jobs; other VPS cannot either', function () {
    $jid = (int)$GLOBALS['VJOB']['id'];
    for ($i = 0; $i < 3; $i++) {
        $n = $GLOBALS['DESK_V']->call('POST', '/agent/jobs/next');
        $job = $n['json']['data']['job'] ?? null;
        ok(!$job || (int)$job['id'] !== $jid, 'desktop claimed a browser job');
        if ($job) {
            JobService::cancel((int)$job['id']);
        }
    }
    $s = JobService::claimNext(null);
    ok(!$s || $s['source_type'] !== 'VPS_BROWSER');
    eq(null, $GLOBALS['VPS2']->call('POST', '/vps/jobs/next')['json']['data']['job']);
    eq(null, DB::scalar('SELECT claimed_by_device_id FROM extraction_jobs WHERE id = ?', [$jid]));
});
T::test('VPS claims the job: running, attempt 1, browser session id, real step progress', function () {
    $v = $GLOBALS['VPS1'];
    $job = $v->call('POST', '/vps/jobs/next', ['active_job_ids' => []])['json']['data']['job'];
    eq((int)$GLOBALS['VJOB']['id'], $job['id']);
    eq(['launch', 'navigate', 'wait_load', 'screenshot', 'context', 'finish'], $job['steps']);
    eq(1, $job['attempt']);
    eq(1, preg_match('/^[0-9a-f-]{36}$/', (string)$job['browser_session_id']));
    eq('running', DB::scalar('SELECT status FROM extraction_jobs WHERE id = ?', [$job['id']]));
    // while held and reported as active, next returns nothing new (max_concurrent = 1)
    eq(null, $v->call('POST', '/vps/jobs/next', ['active_job_ids' => [$job['id']]])['json']['data']['job']);
    // another VPS cannot report on it
    eq('not_claimed', $GLOBALS['VPS2']->call('POST', "/vps/jobs/{$job['id']}/progress", ['step' => 'navigate'])['json']['error']['code']);
    $r = $v->call('POST', "/vps/jobs/{$job['id']}/progress", ['step' => 'launch', 'message' => 'Chrome started', 'log' => [['level' => 'info', 'message' => 'Chrome 131 headless']]]);
    eq(['job_status' => 'running', 'continue' => true], $r['json']['data']);
    $v->call('POST', "/vps/jobs/{$job['id']}/progress", ['step' => 'navigate', 'current_url' => 'https://www.google.com/maps/search/hotels+in+dwarka', 'http_status' => 200]);
    $j = JobService::find($job['id']);
    eq(2, (int)$j['processed_records']);
    eq(33.3, (float)$j['progress']);
    eq('navigate', DB::scalar('SELECT current_step FROM browser_jobs WHERE job_id = ?', [$job['id']]));
    ok((int)DB::scalar('SELECT COUNT(*) FROM extraction_job_logs WHERE job_id = ? AND message LIKE "[vps]%"', [$job['id']]) >= 2);
    $GLOBALS['VJOB_P'] = $job;
});
T::test('pause / resume / cancel are delivered through the progress response', function () use ($adminId) {
    $v = $GLOBALS['VPS1'];
    $id = $GLOBALS['VJOB_P']['id'];
    JobService::pause($id);
    eq(['job_status' => 'paused', 'continue' => false], $v->call('POST', "/vps/jobs/$id/progress", ['step' => 'wait_load'])['json']['data']);
    eq(2, (int)DB::scalar('SELECT processed_records FROM extraction_jobs WHERE id = ?', [$id]), 'no progress while paused');
    eq(409, $v->call('POST', "/vps/jobs/$id/complete", ['result' => ['final_url' => 'https://www.google.com/maps']])['status'], 'cannot complete while paused');
    JobService::resume($id);
    eq(true, $v->call('POST', "/vps/jobs/$id/progress", ['step' => 'waiting'])['json']['data']['continue']);
    // separate job for cancel
    $c = VpsService::createJob(['device_id' => $GLOBALS['VPS2']->deviceId, 'workflow' => 'open_url', 'command' => 'https://example.com/'], $adminId);
    $cj = $GLOBALS['VPS2']->call('POST', '/vps/jobs/next')['json']['data']['job'];
    eq((int)$c['id'], $cj['id']);
    JobService::cancel((int)$c['id']);
    eq(['job_status' => 'cancelled', 'continue' => false], $GLOBALS['VPS2']->call('POST', "/vps/jobs/{$cj['id']}/progress", ['step' => 'navigate'])['json']['data']);
    eq(['job_status' => 'cancelled'], $GLOBALS['VPS2']->call('POST', "/vps/jobs/{$cj['id']}/complete", ['result' => ['final_url' => 'https://example.com/']])['json']['data'], 'cancelled stays cancelled');
});
T::test('screenshots: PNG/JPEG only, size-limited, stored outside the web root', function () {
    $v = $GLOBALS['VPS1'];
    $id = $GLOBALS['VJOB_P']['id'];
    eq(422, $v->call('POST', "/vps/jobs/$id/screenshot", ['step' => 'screenshot', 'image_base64' => base64_encode('<?php echo 1; ?>')])['status']);
    eq(422, $v->call('POST', "/vps/jobs/$id/screenshot", ['step' => 'screenshot', 'image_base64' => 'not base64!!'])['status']);
    eq(422, $v->call('POST', "/vps/jobs/$id/screenshot", ['image_base64' => base64_encode("\x89PNG\r\n\x1a\n" . 'garbage')])['status']);
    $img = imagecreatetruecolor(320, 200);
    imagefill($img, 0, 0, imagecolorallocate($img, 30, 120, 200));
    ob_start();
    imagejpeg($img, null, 80);
    $jpg = (string)ob_get_clean();
    $r = $v->call('POST', "/vps/jobs/$id/screenshot", ['step' => 'screenshot', 'image_base64' => base64_encode($jpg), 'mime' => 'image/jpeg', 'width' => 320, 'height' => 200, 'url' => 'https://www.google.com/maps/search/hotels']);
    eq(201, $r['status']);
    $sid = $r['json']['data']['screenshot_id'];
    $s = DB::one('SELECT * FROM browser_screenshots WHERE uuid = ?', [$sid]);
    eq('image/jpeg', $s['mime']);
    eq(320, (int)$s['width']);
    eq(hash('sha256', $jpg), $s['sha256']);
    ok(is_file(AKDH_ROOT . '/storage/screenshots/' . $s['path']));
    ok(!str_starts_with(realpath(AKDH_ROOT . '/storage/screenshots/' . $s['path']), realpath(AKDH_ROOT . '/public')));
    $v->call('POST', "/vps/jobs/$id/screenshot", ['step' => 'screenshot', 'image_base64' => PNG_1PX]);
    $GLOBALS['VSHOT'] = $sid;
});
T::test('progress outside the allowed domains fails the job (never completes it)', function () use ($adminId) {
    $j = VpsService::createJob(['device_id' => $GLOBALS['VPS2']->deviceId, 'workflow' => 'open_url', 'command' => 'https://example.com/redirect'], $adminId);
    $job = $GLOBALS['VPS2']->call('POST', '/vps/jobs/next')['json']['data']['job'];
    eq((int)$j['id'], $job['id']);
    eq(['job_status' => 'failed', 'continue' => false], $GLOBALS['VPS2']->call('POST', "/vps/jobs/{$job['id']}/progress", ['step' => 'navigate', 'current_url' => 'https://evil.example.net/'])['json']['data']);
    eq('failed', DB::scalar('SELECT status FROM extraction_jobs WHERE id = ?', [$job['id']]));
    $k = VpsService::createJob(['device_id' => $GLOBALS['VPS2']->deviceId, 'workflow' => 'page_check', 'command' => 'https://example.com/final'], $adminId);
    $kj = $GLOBALS['VPS2']->call('POST', '/vps/jobs/next')['json']['data']['job'];
    eq('failed', $GLOBALS['VPS2']->call('POST', "/vps/jobs/{$kj['id']}/complete", ['result' => ['final_url' => 'https://other.org/']])['json']['data']['job_status']);
    eq(null, DB::scalar('SELECT result FROM browser_jobs WHERE job_id = ?', [$kj['id']]));
});
T::test('complete: result stored, search context recomputed server-side, 100% progress, no business records', function () {
    $v = $GLOBALS['VPS1'];
    $id = $GLOBALS['VJOB_P']['id'];
    $records = (int)DB::scalar('SELECT COUNT(*) FROM business_records');
    foreach (['wait_load', 'screenshot', 'context'] as $s) {
        $v->call('POST', "/vps/jobs/$id/progress", ['step' => $s]);
    }
    eq(5, (int)DB::scalar('SELECT processed_records FROM extraction_jobs WHERE id = ?', [$id]), 'never reaches 100% before complete');
    $r = $v->call('POST', "/vps/jobs/$id/complete", ['result' => ['final_url' => 'https://www.google.com/maps/search/hotels+in+dwarka/@22.24,68.96,14z', 'http_status' => 200, 'title' => 'hotels in dwarka - Google Maps', 'load_ms' => 1834,
        'search_context' => ['query' => 'FORGED'], 'listings' => [['name' => 'should be ignored']]], 'duration_ms' => 5234]);
    eq(['job_status' => 'completed'], $r['json']['data']);
    $j = VpsService::find($id);
    eq('completed', $j['status']);
    eq(100.0, (float)$j['progress']);
    eq('hotels in dwarka', $j['browser']['result']['search_context']['query']);
    eq(22.24, $j['browser']['result']['search_context']['latitude']);
    eq(2, $j['browser']['result']['screenshots']);
    ok(!isset($j['browser']['result']['listings']));
    eq($records, (int)DB::scalar('SELECT COUNT(*) FROM business_records'));
    eq(['job_status' => 'completed'], $v->call('POST', "/vps/jobs/$id/complete", ['result' => ['final_url' => 'https://www.google.com/']])['json']['data'], 'idempotent');
    eq(409, $v->call('POST', "/vps/jobs/$id/screenshot", ['image_base64' => PNG_1PX])['status']);
});
T::test('retryable failures are retried up to retry_count, then the job fails', function () use ($adminId) {
    $v = $GLOBALS['VPS1'];
    $j = VpsService::createJob(['device_id' => $v->deviceId, 'workflow' => 'page_check', 'command' => 'https://example.com/flaky'], $adminId);
    eq(3, (int)DB::scalar('SELECT max_attempts FROM extraction_jobs WHERE id = ?', [$j['id']]));
    $sessions = [];
    for ($a = 1; $a <= 3; $a++) {
        $job = $v->call('POST', '/vps/jobs/next')['json']['data']['job'];
        eq((int)$j['id'], $job['id']);
        eq($a, $job['attempt']);
        $sessions[] = $job['browser_session_id'];
        $f = $v->call('POST', "/vps/jobs/{$job['id']}/fail", ['error' => 'net::ERR_TIMED_OUT', 'retryable' => true])['json']['data'];
        eq($a < 3 ? ['job_status' => 'queued', 'retry' => true] : ['job_status' => 'failed', 'retry' => false], $f, "attempt $a");
    }
    eq(3, count(array_unique($sessions)), 'fresh browser session per attempt');
    eq('failed', DB::scalar('SELECT status FROM extraction_jobs WHERE id = ?', [$j['id']]));
    // web retry restarts with a fresh budget
    VpsService::retry((int)$j['id']);
    eq(['queued', 0], array_map(fn($v) => is_numeric($v) ? (int)$v : $v, array_values(DB::one('SELECT status, attempts FROM extraction_jobs WHERE id = ?', [$j['id']]))));
    $job = $v->call('POST', '/vps/jobs/next')['json']['data']['job'];
    eq(['job_status' => 'failed', 'retry' => false], $v->call('POST', "/vps/jobs/{$job['id']}/fail", ['error' => 'Chrome binary missing', 'retryable' => false])['json']['data']);
    ok(str_contains((string)DB::scalar('SELECT error_message FROM extraction_jobs WHERE id = ?', [$j['id']]), 'Chrome binary missing'));
    // JobService::retry delegates for browser jobs (counters stay step-based)
    JobService::retry((int)$j['id']);
    eq(['queued', 4], array_map(fn($v) => is_numeric($v) ? (int)$v : $v, array_values(DB::one('SELECT status, total_records FROM extraction_jobs WHERE id = ?', [$j['id']]))));
    JobService::cancel((int)$j['id']);
});

T::suite('VPS browser: offline, reconnection, timeout, revocation');
T::test('VPS restart: unfinished job is re-claimed first (not duplicated)', function () use ($adminId) {
    $v = $GLOBALS['VPS1'];
    $j = VpsService::createJob(['device_id' => $v->deviceId, 'workflow' => 'open_url', 'command' => 'https://example.com/restart'], $adminId);
    $job = $v->call('POST', '/vps/jobs/next', ['active_job_ids' => []])['json']['data']['job'];
    $v->call('POST', "/vps/jobs/{$job['id']}/progress", ['step' => 'navigate']);
    // worker process restarted: it no longer runs the job → gets it back, same attempt
    $again = $v->call('POST', '/vps/jobs/next', ['active_job_ids' => []])['json']['data']['job'];
    eq($job['id'], $again['id']);
    eq(1, $again['attempt']);
    $GLOBALS['VJOB_R'] = $job;
});
T::test('offline VPS: job released back to the queue, never completed; reconnect resumes it', function () {
    $v = $GLOBALS['VPS1'];
    $id = $GLOBALS['VJOB_R']['id'];
    DB::query('UPDATE desktop_devices SET last_heartbeat_at = NOW() - INTERVAL 10 MINUTE WHERE uuid = ?', [$v->deviceId]);
    DB::query('UPDATE extraction_jobs SET last_activity_at = NOW() - INTERVAL 10 MINUTE WHERE id = ?', [$id]);
    ok(DeviceService::sweep() >= 1);
    ok(WorkerRunner::runTask('release_stale_jobs') >= 1);
    $row = DB::one('SELECT status, claimed_by_device_id, processed_records, completed_at FROM extraction_jobs WHERE id = ?', [$id]);
    eq('running', $row['status']);
    eq(null, $row['claimed_by_device_id']);
    eq(0, (int)$row['processed_records']);
    eq(null, $row['completed_at']);
    ok((int)DB::scalar('SELECT COUNT(*) FROM extraction_job_logs WHERE job_id = ? AND message LIKE "Released from unresponsive%"', [$id]) === 1);
    // reconnect
    eq(200, $v->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'])['status']);
    eq('online', DB::scalar('SELECT status FROM desktop_devices WHERE uuid = ?', [$v->deviceId]));
    $job = $v->call('POST', '/vps/jobs/next')['json']['data']['job'];
    eq($id, $job['id']);
    eq(2, $job['attempt'], 'counted as a new attempt');
    eq('completed', $v->call('POST', "/vps/jobs/$id/complete", ['result' => ['final_url' => 'https://example.com/restart', 'http_status' => 200]])['json']['data']['job_status']);
});
T::test('online but silent past the browser timeout → retried, then failed', function () use ($adminId) {
    $v = $GLOBALS['VPS1'];
    $j = VpsService::createJob(['device_id' => $v->deviceId, 'workflow' => 'open_url', 'command' => 'https://example.com/hang'], $adminId);
    DB::query('UPDATE extraction_jobs SET max_attempts = 1 WHERE id = ?', [$j['id']]);
    $v->call('POST', '/vps/jobs/next');
    $v->call('POST', '/devices/heartbeat', ['worker_status' => 'busy']);
    DB::query('UPDATE extraction_jobs SET last_activity_at = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$j['id']]);
    ok(VpsService::sweepTimeouts() >= 1);
    eq('failed', DB::scalar('SELECT status FROM extraction_jobs WHERE id = ?', [$j['id']]));
    ok(str_contains((string)DB::scalar('SELECT error_message FROM extraction_jobs WHERE id = ?', [$j['id']]), 'Timed out'));
});
T::test('concurrent claims: one job is never given to two workers', function () use ($B, $adminId) {
    $v = $GLOBALS['VPS2'];
    $j = VpsService::createJob(['device_id' => $v->deviceId, 'workflow' => 'page_check', 'command' => 'https://example.com/race'], $adminId);
    $mh = curl_multi_init();
    $hs = [];
    for ($i = 0; $i < 6; $i++) {
        $payload = '{"active_job_ids":[' . $j['id'] . ']}';
        $ts = (string)time();
        $n = bin2hex(random_bytes(16));
        $sig = hash_hmac('sha256', "POST\n/vps/jobs/next\n$ts\n$n\n" . hash('sha256', $payload), base64_decode($v->secret));
        $ch = curl_init($B . '/api/v1/vps/jobs/next');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-Device-Id: {$v->deviceId}", "X-Timestamp: $ts", "X-Nonce: $n", "X-Signature: $sig", "Authorization: Bearer {$v->access}"]]);
        curl_multi_add_handle($mh, $ch);
        $hs[] = $ch;
    }
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh);
    } while ($running);
    $got = 0;
    foreach ($hs as $ch) {
        $got += (int)((json_decode((string)curl_multi_getcontent($ch), true)['data']['job']['id'] ?? 0) === (int)$j['id']);
    }
    eq(1, $got, 'exactly one claim');
    eq(1, (int)DB::scalar('SELECT attempts FROM extraction_jobs WHERE id = ?', [$j['id']]));
    $GLOBALS['VJOB_RACE'] = (int)$j['id'];
});
T::test('revoking a VPS fails its queued/running browser jobs and blocks its tokens', function () use ($adminId) {
    $v = $GLOBALS['VPS2'];
    $q = VpsService::createJob(['device_id' => $v->deviceId, 'workflow' => 'open_url', 'command' => 'https://example.com/queued'], $adminId);
    $vid = (int)DB::scalar('SELECT id FROM desktop_devices WHERE uuid = ?', [$v->deviceId]);
    DeviceService::revoke($vid);
    eq('failed', DB::scalar('SELECT status FROM extraction_jobs WHERE id = ?', [$q['id']]));
    eq('failed', DB::scalar('SELECT status FROM extraction_jobs WHERE id = ?', [$GLOBALS['VJOB_RACE']]));
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM extraction_jobs j JOIN browser_jobs b ON b.job_id = j.id WHERE b.device_id = ? AND j.status IN ("queued","running","paused")', [$vid]));
    eq('device_revoked', $v->call('POST', '/vps/jobs/next')['json']['error']['code']);
    throws(fn() => VpsService::createJob(['device_id' => $v->deviceId, 'workflow' => 'open_url', 'command' => 'https://example.com/'], $adminId), 'Validation');
});

T::suite('VPS browser: admin pages & screenshot protection');
T::test('VPS Browser Manager, VPS detail, Remote Browser pages render', function () use ($vadmin) {
    $r = $vadmin->get('/vps');
    eq(200, $r['status']);
    ok(str_contains($r['body'], 'VPS-1') && str_contains($r['body'], '131.0.6778.85'));
    $tok = $vadmin->csrf('/vps');
    $p = $vadmin->post('/vps/pairing-code', ['_csrf' => $tok]);
    eq(302, $p['status']);
    $page = $vadmin->get('/vps')['body'];
    ok(str_contains($page, 'install-vps.sh --server') && preg_match('/--code [A-Z0-9]{4}-[A-Z0-9]{4}/', $page) === 1, 'install command with one-time code');
    ok(!str_contains($vadmin->get('/vps')['body'], 'install-vps.sh --server'), 'code shown once');
    $d = $vadmin->get('/vps/' . $GLOBALS['VPS1']->deviceId);
    eq(200, $d['status']);
    ok(str_contains($d['body'], 'Restart browser') && str_contains($d['body'], 'Worker logs') && str_contains($d['body'], 'Ubuntu 24.04.5'));
    eq(302, $vadmin->get('/devices/' . $GLOBALS['VPS1']->deviceId)['status'], 'desktop page redirects');
    ok(!str_contains($vadmin->get('/devices')['body'], 'VPS-1'), 'VPS not listed as desktop agent');
    eq(200, $vadmin->get('/remote-browser')['status']);
    $jp = $vadmin->get('/remote-browser/jobs/' . $GLOBALS['VJOB']['uuid']);
    eq(200, $jp['status']);
    ok(str_contains($jp['body'], 'hotels in dwarka - Google Maps') && str_contains($jp['body'], '/remote-browser/screenshots/'));
    eq(302, $vadmin->get('/jobs/' . $GLOBALS['VJOB']['uuid'])['status'], 'history link redirects to browser job');
    $st = $vadmin->req('GET', '/remote-browser/jobs/' . $GLOBALS['VJOB']['uuid'] . '/status', null, ['Accept' => 'application/json']);
    eq('completed', $st['json']['data']['status']);
});
T::test('control buttons queue allowlisted commands; settings validated and applied', function () use ($vadmin) {
    $u = $GLOBALS['VPS1']->deviceId;
    $tok = $vadmin->csrf('/vps/' . $u);
    eq(302, $vadmin->post("/vps/$u/restart_browser", ['_csrf' => $tok])['status']);
    eq('restart_browser', DB::scalar('SELECT c.type FROM device_commands c JOIN desktop_devices d ON d.id = c.device_id WHERE d.uuid = ? ORDER BY c.id DESC LIMIT 1', [$u]));
    $before = (int)DB::scalar('SELECT COUNT(*) FROM device_commands');
    $vadmin->post("/vps/$u/reboot", ['_csrf' => $tok]);
    eq($before, (int)DB::scalar('SELECT COUNT(*) FROM device_commands'), 'unknown action queues nothing');
    $base = ['_csrf' => $tok, 'browser_timeout' => '45', 'max_concurrent_jobs' => '2', 'heartbeat_interval' => '20', 'retry_count' => '1', 'screenshot_quality' => '70', 'screenshot_retention_days' => '14', 'headless' => '1', 'auto_restart' => '1'];
    $vadmin->post('/vps/settings', $base + ['allowed_domains' => "com\nexample.com"]);
    Settings::flush();
    ok(Settings::get('vps.browser_timeout') !== '45', 'too-broad domain rejected whole form');
    $vadmin->post('/vps/settings', $base + ['allowed_domains' => "google.com\nexample.com\n127.0.0.1"]);
    Settings::flush();
    eq('45', Settings::get('vps.browser_timeout'));
    eq('0', Settings::get('vps.session_cleanup'));
    $cfg = $GLOBALS['VPS1']->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'])['json']['data']['config'];
    eq(45, $cfg['browser_timeout_seconds']);
    eq(2, $cfg['max_concurrent_jobs']);
    eq(20, $cfg['heartbeat_interval']);
    eq(false, $cfg['session_cleanup']);
    Settings::set('vps.max_concurrent_jobs', '1');
    Settings::set('devices.heartbeat_interval', '30');
    Settings::set('vps.retry_count', '2');
});
T::test('Remote Browser form creates a job; viewer can view but not run or control', function () use ($vadmin, $B) {
    $tok = $vadmin->csrf('/remote-browser');
    $r = $vadmin->post('/remote-browser', ['_csrf' => $tok, 'device_id' => $GLOBALS['VPS1']->deviceId, 'workflow' => 'google_maps_search', 'command' => 'restaurants in ahmedabad']);
    eq(302, $r['status']);
    ok(str_contains($r['headers']['location'] ?? '', '/remote-browser/jobs/'));
    $bad = $vadmin->post('/remote-browser', ['_csrf' => $tok, 'device_id' => $GLOBALS['VPS1']->deviceId, 'workflow' => 'open_url', 'command' => 'https://evil.com/']);
    eq(302, $bad['status']);
    eq(1, (int)DB::scalar('SELECT COUNT(*) FROM extraction_jobs WHERE source_type = "VPS_BROWSER" AND name LIKE "%restaurants in ahmedabad%"'));
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM browser_jobs WHERE start_url LIKE "%evil.com%"'));
    $pw = 'VpsViewer123!';
    if (!DB::scalar('SELECT id FROM users WHERE email = "vpsviewer@test.local"')) {
        DB::insert('users', ['uuid' => Uuid::v4(), 'tenant_id' => 1, 'name' => 'VPS Viewer', 'email' => 'vpsviewer@test.local', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => date('Y-m-d H:i:s')]);
        DB::query('INSERT INTO user_roles (user_id, role_id) SELECT u.id, r.id FROM users u, roles r WHERE u.email = "vpsviewer@test.local" AND r.slug = "viewer"');
    }
    $viewer = new Http($B);
    $viewer->login('vpsviewer@test.local', $pw);
    eq(200, $viewer->get('/vps')['status']);
    eq(200, $viewer->get('/remote-browser/jobs/' . $GLOBALS['VJOB']['uuid'])['status']);
    eq(200, $viewer->get('/remote-browser/screenshots/' . $GLOBALS['VSHOT'])['status']);
    $vt = $viewer->csrf('/vps');
    eq(403, $viewer->post('/remote-browser', ['_csrf' => $vt, 'device_id' => $GLOBALS['VPS1']->deviceId, 'workflow' => 'open_url', 'command' => 'https://example.com/'])['status']);
    eq(403, $viewer->post('/vps/pairing-code', ['_csrf' => $vt])['status']);
    eq(403, $viewer->post('/vps/' . $GLOBALS['VPS1']->deviceId . '/restart_worker', ['_csrf' => $vt])['status']);
    eq(403, $viewer->post('/vps/settings', ['_csrf' => $vt])['status']);
    eq(403, $viewer->post('/remote-browser/jobs/' . $GLOBALS['VJOB']['uuid'] . '/retry', ['_csrf' => $vt])['status']);
});
T::test('screenshots require login; never reachable from a public path', function () use ($vadmin, $B) {
    $r = $vadmin->get('/remote-browser/screenshots/' . $GLOBALS['VSHOT']);
    eq(200, $r['status']);
    eq('image/jpeg', $r['headers']['content-type']);
    ok(str_starts_with($r['headers']['content-disposition'], 'inline'));
    ok(str_contains($r['headers']['cache-control'], 'no-store'));
    $anon = new Http($B);
    $a = $anon->get('/remote-browser/screenshots/' . $GLOBALS['VSHOT']);
    ok(in_array($a['status'], [302, 401], true), 'anonymous blocked');
    ok(!str_contains($a['body'], "\xFF\xD8\xFF"));
    $path = (string)DB::scalar('SELECT path FROM browser_screenshots WHERE uuid = ?', [$GLOBALS['VSHOT']]);
    foreach (['/storage/screenshots/' . $path, '/../storage/screenshots/' . $path, '/screenshots/' . $path] as $p) {
        ok(!str_contains($anon->get($p)['body'], "\xFF\xD8\xFF"), $p);
    }
    eq(404, $vadmin->get('/remote-browser/screenshots/' . Uuid::v4())['status']);
});
T::test('screenshot retention prunes old files and rows', function () {
    $s = DB::one('SELECT * FROM browser_screenshots ORDER BY id LIMIT 1');
    DB::query('UPDATE browser_screenshots SET created_at = NOW() - INTERVAL 400 DAY WHERE id = ?', [$s['id']]);
    eq(1, VpsService::pruneScreenshots());
    ok(!is_file(AKDH_ROOT . '/storage/screenshots/' . $s['path']));
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM browser_screenshots WHERE id = ?', [$s['id']]));
});

T::suite('VPS browser: signed worker releases');
T::test('website verifies the Ed25519 signature before advertising a worker release', function () {
    $kp = sodium_crypto_sign_keypair();
    $pkBefore = DB::scalar('SELECT public_key FROM update_configurations ORDER BY id LIMIT 1');
    DB::query('UPDATE update_configurations SET public_key = NULL');
    $sha = hash('sha256', 'zip-bytes');
    $sig = base64_encode(sodium_crypto_sign_detached(VpsService::releaseMessage('1.0.1', $sha), sodium_crypto_sign_secretkey($kp)));
    $in = ['version' => '1.0.1', 'download_url' => 'https://github.com/x/akdh-vps-worker-1.0.1.zip', 'sha256' => $sha, 'signature' => $sig];
    throws(fn() => VpsService::publishWorkerRelease($in), 'no_public_key');
    DB::query('UPDATE update_configurations SET public_key = ?', [base64_encode(sodium_crypto_sign_publickey($kp))]);
    $forged = base64_encode(sodium_crypto_sign_detached(VpsService::releaseMessage('1.0.1', $sha), sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
    throws(fn() => VpsService::publishWorkerRelease(['signature' => $forged] + $in), 'bad_signature');
    throws(fn() => VpsService::publishWorkerRelease(['sha256' => hash('sha256', 'other')] + $in), 'bad_signature', 'signature binds the sha256');
    throws(fn() => VpsService::publishWorkerRelease(['version' => '1.0.2'] + $in), 'bad_signature', 'signature binds the version');
    throws(fn() => VpsService::publishWorkerRelease(['download_url' => 'http://evil.com/x.zip'] + $in), 'Validation');
    eq(null, VpsService::workerRelease());
    $r = VpsService::publishWorkerRelease($in);
    eq('1.0.1', $r['version']);
    $cfg = $GLOBALS['VPS1']->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'])['json']['data']['config'];
    eq(['version' => '1.0.1', 'download_url' => $in['download_url'], 'sha256' => $sha, 'signature' => $sig], array_diff_key($cfg['worker_release'], ['published_at' => 1]));
    eq(true, $cfg['auto_update_worker']);
    ok(in_array('update_worker', VpsService::COMMANDS, true));
    Settings::set('vps.worker_release', '');
    DB::query('UPDATE update_configurations SET public_key = ?', [$pkBefore]);
});
