<?php
declare(strict_types=1);

use App\Core\DB;
use App\Services\DeviceService;
use App\Services\JobService;

$B = $GLOBALS['BASE'];

T::suite('Desktop agent: pairing & request security');
T::test('pair with one-time code; code cannot be reused; expired code refused', function () use ($B) {
    $code = DeviceService::createPairingCode($GLOBALS['ADMIN_ID'])['code'];
    $a = new FakeAgent($B);
    $r = $a->pair($code, 'Agent-A');
    eq(201, $r['status']);
    ok(strlen(base64_decode($a->secret)) === 32);
    $GLOBALS['AGENT_A'] = $a;
    $b = new FakeAgent($B);
    eq(401, $b->pair($code, 'Agent-B')['status'], 'reuse');
    eq('invalid_code', $b->pair($code, 'Agent-B')['json']['error']['code']);
    $c2 = DeviceService::createPairingCode($GLOBALS['ADMIN_ID'])['code'];
    DB::query('UPDATE device_pairing_codes SET expires_at = NOW() - INTERVAL 1 MINUTE ORDER BY id DESC LIMIT 1');
    eq('code_expired', $b->pair($c2, 'Agent-B')['json']['error']['code']);
    eq(1, (int)DB::scalar('SELECT COUNT(*) FROM desktop_devices WHERE name = "Agent-A"'));
});
T::test('secrets are stored hashed/encrypted, never in plain text', function () {
    $a = $GLOBALS['AGENT_A'];
    $d = DB::one('SELECT * FROM desktop_devices WHERE uuid = ?', [$a->deviceId]);
    ok(!str_contains($d['signing_secret_enc'], $a->secret));
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM device_tokens WHERE token_hash = ?', [$a->access]));
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM device_pairing_codes WHERE code_hash LIKE "%-%"'));
});
T::test('signed heartbeat accepted; device online with telemetry', function () {
    $a = $GLOBALS['AGENT_A'];
    $r = $a->call('POST', '/devices/heartbeat', ['agent_version' => '1.0.0', 'worker_status' => 'idle', 'cpu_percent' => 12.5, 'ram_percent' => 40, 'ram_used_mb' => 4000, 'uptime_seconds' => 60]);
    eq(200, $r['status']);
    eq([], $r['json']['data']['commands']);
    eq('online', DB::scalar('SELECT status FROM desktop_devices WHERE uuid = ?', [$a->deviceId]));
    eq('12.5', (string)DB::scalar('SELECT cpu_percent FROM desktop_devices WHERE uuid = ?', [$a->deviceId]));
});
T::test('replayed nonce, bad signature, clock skew, missing/forged token are rejected', function () {
    $a = $GLOBALS['AGENT_A'];
    $nonce = bin2hex(random_bytes(16));
    eq(200, $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'], ['nonce' => $nonce])['status']);
    eq('replay_detected', $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'], ['nonce' => $nonce])['json']['error']['code']);
    eq('invalid_signature', $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'], ['sig' => str_repeat('a', 64)])['json']['error']['code']);
    eq('clock_skew', $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'], ['ts' => time() - 900])['json']['error']['code']);
    eq('invalid_token', $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'], ['token' => 'akda_forged'])['json']['error']['code']);
    eq('invalid_token', $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'], ['no_bearer' => true])['json']['error']['code']);
    // body tampering after signing → signature mismatch
    $ts = (string)time();
    $n2 = bin2hex(random_bytes(16));
    $sig = hash_hmac('sha256', "POST\n/devices/heartbeat\n$ts\n$n2\n" . hash('sha256', '{"worker_status":"idle"}'), base64_decode($a->secret));
    $ch = curl_init($a->base . '/api/v1/devices/heartbeat');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{"worker_status":"busy"}', CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-Device-Id: {$a->deviceId}", "X-Timestamp: $ts", "X-Nonce: $n2", "X-Signature: $sig", "Authorization: Bearer {$a->access}"]]);
    $resp = json_decode((string)curl_exec($ch), true);
    eq('invalid_signature', $resp['error']['code']);
});
T::test('token rotation: expired access → refresh; old refresh reuse revokes everything', function () use ($B) {
    $code = DeviceService::createPairingCode($GLOBALS['ADMIN_ID'])['code'];
    $a = new FakeAgent($B);
    $a->pair($code, 'Rotator');
    DB::query('UPDATE device_tokens t JOIN desktop_devices d ON d.id = t.device_id SET t.expires_at = NOW() - INTERVAL 1 MINUTE WHERE d.uuid = ? AND t.type = "access"', [$a->deviceId]);
    eq('token_expired', $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'])['json']['error']['code']);
    $old = $a->refresh;
    $r = $a->call('POST', '/devices/refresh', ['refresh_token' => $old], ['no_bearer' => true]);
    eq(200, $r['status']);
    $a->access = $r['json']['data']['access_token'];
    $a->refresh = $r['json']['data']['refresh_token'];
    eq(200, $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'])['status']);
    eq(401, $a->call('POST', '/devices/refresh', ['refresh_token' => $old], ['no_bearer' => true])['status'], 'reuse of rotated refresh');
    eq('invalid_token', $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'])['json']['error']['code'], 'all tokens revoked');
});
T::test('commands are delivered on heartbeat and acknowledged', function () {
    $a = $GLOBALS['AGENT_A'];
    $dev = (int)DB::scalar('SELECT id FROM desktop_devices WHERE uuid = ?', [$a->deviceId]);
    $cid = DeviceService::queueCommand($dev, 'restart_worker', [], $GLOBALS['ADMIN_ID']);
    $r = $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle']);
    eq('restart_worker', $r['json']['data']['commands'][0]['type']);
    eq(200, $a->call('POST', "/devices/commands/$cid/ack", ['status' => 'done'])['status']);
    eq('done', DB::scalar('SELECT status FROM device_commands WHERE id = ?', [$cid]));
    eq([], $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle'])['json']['data']['commands'], 'not re-delivered');
});

T::suite('Desktop agent: job processing');
T::test('agent claims an assigned job, processes all batches, completes; results visible on website', function () {
    $a = $GLOBALS['AGENT_A'];
    $dev = (int)DB::scalar('SELECT id FROM desktop_devices WHERE uuid = ?', [$a->deviceId]);
    DB::query('UPDATE extraction_jobs SET status = "cancelled" WHERE status IN ("queued","running","paused")');
    $j = JobService::create(['keyword' => 'restaurant', 'limit' => 60, 'device_id' => $a->deviceId], $GLOBALS['ADMIN_ID']);
    $res = $a->work();
    ok($res !== null, 'no job claimed; /agent/jobs/next → HTTP ' . ($a->lastNext['status'] ?? '?') . ' ' . substr((string)($a->lastNext['body'] ?? ''), 0, 400) . ' | job=' . json_encode(DB::one('SELECT id,status,total_records,assigned_device_id,claimed_by_device_id FROM extraction_jobs WHERE id = ?', [$j['id']])) . ' | device=' . json_encode(DB::one('SELECT id,status FROM desktop_devices WHERE uuid = ?', [$a->deviceId])));
    eq((int)$j['id'], (int)$res['job']['id']);
    eq('completed', $res['complete']['json']['data']['job_status']);
    $f = JobService::find((int)$j['id']);
    eq((int)$f['total_records'], (int)$f['processed_records']);
    eq($dev, (int)DB::scalar('SELECT processed_by_device_id FROM business_records WHERE job_id = ? LIMIT 1', [$j['id']]));
    $page = $GLOBALS['ADMIN_HTTP']->get('/data?job=' . $j['uuid'])['body'];
    ok(str_contains($page, 'badge-demo'));
    $api = $GLOBALS['ADMIN_HTTP']->get('/api/v1/jobs/' . $j['uuid'] . '/results?per_page=500')['json']['data'];
    eq((int)$f['total_records'] - (int)$f['failed_records'], (int)$api['total']);
    ok(!isset($api['items'][0]['dedupe_hash']), 'internal fields not exposed');
});
T::test('agent cannot upgrade DEMO to LIVE, inject foreign items, or touch another device\'s job', function () use ($B) {
    $a = $GLOBALS['AGENT_A'];
    $j = JobService::create(['keyword' => 'hospital', 'limit' => 10, 'device_id' => $a->deviceId], $GLOBALS['ADMIN_ID']);
    $job = $a->call('POST', '/agent/jobs/next')['json']['data']['job'];
    $b = $a->call('POST', "/agent/jobs/{$job['id']}/batch")['json']['data'];
    $items = array_map(fn($i) => array_merge($i, ['data_type' => 'LIVE', 'name' => $i['name'] ?: 'x']), $b['items']);
    $items[] = ['source_ref' => 'mock:9999999', 'name' => 'Injected Fake', 'data_type' => 'LIVE'];
    $r = $a->call('POST', "/agent/jobs/{$job['id']}/results", ['batch_id' => $b['batch_id'], 'results' => $items, 'failed' => []]);
    eq(200, $r['status']);
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE data_type = "LIVE"'));
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE name = "Injected Fake"'));
    $code = DeviceService::createPairingCode($GLOBALS['ADMIN_ID'])['code'];
    $other = new FakeAgent($B);
    $other->pair($code, 'Intruder');
    eq(409, $other->call('POST', "/agent/jobs/{$job['id']}/batch")['status']);
    eq(409, $other->call('POST', "/agent/jobs/{$job['id']}/results", ['batch_id' => $b['batch_id'], 'results' => [], 'failed' => []])['status']);
    $a->work();
});
T::test('pause and cancel are honoured by the batch endpoint', function () {
    $a = $GLOBALS['AGENT_A'];
    $j = JobService::create(['keyword' => 'shop', 'limit' => 80, 'device_id' => $a->deviceId], $GLOBALS['ADMIN_ID']);
    $job = $a->call('POST', '/agent/jobs/next')['json']['data']['job'];
    JobService::pause((int)$j['id']);
    eq('paused', $a->call('POST', "/agent/jobs/{$job['id']}/batch")['json']['data']['status']);
    JobService::resume((int)$j['id']);
    eq('running', $a->call('POST', "/agent/jobs/{$job['id']}/batch")['json']['data']['status']);
    JobService::cancel((int)$j['id']);
    eq('cancelled', $a->call('POST', "/agent/jobs/{$job['id']}/batch")['json']['data']['status']);
    eq(null, $a->call('POST', '/agent/jobs/next')['json']['data']['job']);
});
T::test('agent-reported failure marks the job failed and retry re-queues it', function () {
    $a = $GLOBALS['AGENT_A'];
    $j = JobService::create(['keyword' => 'dental', 'limit' => 10, 'device_id' => $a->deviceId], $GLOBALS['ADMIN_ID']);
    $job = $a->call('POST', '/agent/jobs/next')['json']['data']['job'];
    $a->call('POST', "/agent/jobs/{$job['id']}/fail", ['error' => 'simulated disk error']);
    $f = JobService::find((int)$j['id']);
    eq('failed', $f['status']);
    ok(str_contains((string)$f['error_message'], 'simulated disk error'));
    JobService::retry((int)$j['id']);
    $res = $a->work();
    eq('completed', JobService::find((int)$j['id'])['status']);
});
T::test('revoked device gets 403 device_revoked and its job is released', function () use ($B) {
    $code = DeviceService::createPairingCode($GLOBALS['ADMIN_ID'])['code'];
    $a = new FakeAgent($B);
    $a->pair($code, 'To-Revoke');
    $j = JobService::create(['keyword' => 'travel', 'limit' => 10, 'device_id' => $a->deviceId], $GLOBALS['ADMIN_ID']);
    $a->call('POST', '/agent/jobs/next');
    DeviceService::revoke((int)DB::scalar('SELECT id FROM desktop_devices WHERE uuid = ?', [$a->deviceId]));
    $r = $a->call('POST', '/devices/heartbeat', ['worker_status' => 'idle']);
    eq(403, $r['status']);
    eq('device_revoked', $r['json']['error']['code']);
    eq(null, DB::scalar('SELECT claimed_by_device_id FROM extraction_jobs WHERE id = ?', [$j['id']]));
    JobService::cancel((int)$j['id']);
});
T::test('device listing API never leaks signing secrets or fingerprints', function () {
    $body = $GLOBALS['ADMIN_HTTP']->get('/api/v1/devices')['body'];
    ok(!str_contains($body, 'signing_secret') && !str_contains($body, 'machine_fingerprint') && !str_contains($body, 'v1:'));
    ok(!str_contains($GLOBALS['ADMIN_HTTP']->get('/devices')['body'], $GLOBALS['AGENT_A']->secret));
});
T::test('agent update channel returns signed release metadata', function () {
    $a = $GLOBALS['AGENT_A'];
    eq(false, $a->call('GET', '/agent/updates/latest?current=1.0.0', null)['json']['data']['available']);
    DB::query('INSERT INTO agent_releases (version, download_url, sha256, signature, is_active, created_at) VALUES ("1.2.0", "https://github.com/x/y/releases/download/agent-v1.2.0/setup.exe", ?, ?, 1, NOW())', [str_repeat('a', 64), base64_encode(random_bytes(64))]);
    $d = $a->call('GET', '/agent/updates/latest?current=1.0.0', null)['json']['data'];
    eq(true, $d['available']);
    eq('1.2.0', $d['version']);
});
