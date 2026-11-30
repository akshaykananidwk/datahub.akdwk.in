<?php
declare(strict_types=1);

use App\Core\DB;
use App\Core\HttpException;
use App\Services\ExportService;
use App\Services\JobService;
use App\Services\MockDataEngine;
use App\Services\Queue;
use App\Services\WorkerRunner;

$adminId = (int)DB::scalar('SELECT id FROM users WHERE email = ?', [$GLOBALS['ADMIN']['email']]);
$GLOBALS['ADMIN_ID'] = $adminId;

T::suite('Mock Data Engine');
T::test('installer generated ≥ 500 DEMO source records covering all 20 categories and 25 cities', function () {
    ok((int)DB::scalar('SELECT COUNT(*) FROM mock_businesses') >= 500);
    eq(20, (int)DB::scalar('SELECT COUNT(DISTINCT category_id) FROM mock_businesses'));
    eq(25, (int)DB::scalar('SELECT COUNT(DISTINCT LOWER(city)) FROM mock_businesses'));
});
T::test('generated data is clearly fictional (555xx phones, example.com websites)', function () {
    eq(0, (int)DB::scalar("SELECT COUNT(*) FROM mock_businesses WHERE origin = 'generated' AND phone IS NOT NULL AND phone NOT LIKE '555%'"));
    eq(0, (int)DB::scalar("SELECT COUNT(*) FROM mock_businesses WHERE origin = 'generated' AND website IS NOT NULL AND website NOT LIKE '%.example.com'"));
});
T::test('CSV and JSON import', function () {
    $csv = tempnam(sys_get_temp_dir(), 'c');
    file_put_contents($csv, "\xEF\xBB\xBFname,category,city,state,phone,rating\nTest Clinic A,Clinics,Rajkot,Gujarat,55500 11111,4.4\n,Clinics,Rajkot,Gujarat,,\n\"Comma, Inc\",Unknown Cat,Surat,Gujarat,,9\n");
    [$ins, $skip] = (new MockDataEngine())->importCsv($csv);
    eq(2, $ins);
    eq(1, $skip);
    eq(5.0, (float)DB::scalar('SELECT rating FROM mock_businesses WHERE name = "Comma, Inc"'), 'rating clamped');
    eq('Other Businesses', DB::scalar('SELECT category_name FROM mock_businesses WHERE name = "Comma, Inc"'));
    $js = tempnam(sys_get_temp_dir(), 'j');
    file_put_contents($js, json_encode(['records' => [['name' => 'Json Hotel', 'category' => 'Hotels', 'city' => 'Dwarka']]]));
    [$ins] = (new MockDataEngine())->importJson($js);
    eq(1, $ins);
});

T::suite('Extraction engine');
T::test('create job stages matching records (Hotels in Dwarka)', function () use ($adminId) {
    $cat = (int)DB::scalar('SELECT id FROM categories WHERE name = "Hotels"');
    $j = JobService::create(['category_id' => $cat, 'city' => 'Dwarka', 'limit' => 100], $adminId);
    $expected = (int)DB::scalar('SELECT COUNT(*) FROM mock_businesses WHERE category_id = ? AND city = "Dwarka"', [$cat]);
    ok($expected >= 1);
    eq($expected, (int)$j['total_records']);
    eq('queued', $j['status']);
    eq('mock', $j['provider']);
    $GLOBALS['J_DWARKA'] = $j;
});
T::test('identical active job is rejected (duplicate prevention)', function () use ($adminId) {
    $cat = (int)DB::scalar('SELECT id FROM categories WHERE name = "Hotels"');
    $e = throws(fn() => JobService::create(['category_id' => $cat, 'city' => 'Dwarka', 'limit' => 100], $adminId));
    eq('duplicate_job', $e->errorCode);
});
T::test('live mode refused without Google Places key', function () use ($adminId) {
    $e = throws(fn() => JobService::create(['mode' => 'live', 'keyword' => 'hotel'], $adminId));
    eq('provider_not_configured', $e->errorCode);
});
T::test('keyword, multiple locations, radius and limit filters', function () use ($adminId) {
    $j = JobService::create(['keyword' => 'hotel', 'locations' => 'Rajkot; Jamnagar', 'limit' => 5], $adminId);
    ok($j['total_records'] <= 5 && $j['total_records'] > 0);
    $p = new App\Services\Providers\MockDataProvider();
    $near = $p->count(['latitude' => 22.3039, 'longitude' => 70.8022, 'radius_km' => 15]);
    $rajkot = (int)DB::scalar('SELECT COUNT(*) FROM mock_businesses WHERE LOWER(city) = "rajkot"');
    ok($near >= $rajkot - 3 && $near < 200, "radius search near Rajkot: $near vs $rajkot");
    JobService::cancel((int)$j['id']);
});
T::test('server worker processes job; progress reflects items; DEMO enforced', function () {
    $j = JobService::create(['keyword' => 'school', 'limit' => 40, 'execution_target' => 'server'], $GLOBALS['ADMIN_ID']);
    (new WorkerRunner())->run(30, true);
    $f = JobService::find((int)$j['id']);
    eq('completed', $f['status']);
    eq((int)$f['total_records'], (int)$f['processed_records']);
    eq(100.0, (float)$f['progress']);
    $stored = (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE job_id = ?', [$j['id']]);
    eq((int)$f['total_records'] - (int)$f['failed_records'], $stored);
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE job_id = ? AND data_type <> "DEMO"', [$j['id']]));
});
T::test('pause → lease returns paused; resume; cancel; retry', function () use ($adminId) {
    $j = JobService::create(['keyword' => 'bank', 'limit' => 30, 'execution_target' => 'server'], $adminId);
    $id = (int)$j['id'];
    JobService::claimNext(null);
    JobService::pause($id);
    eq('paused', JobService::leaseBatch($id, null, 10)['status']);
    JobService::resume($id);
    eq('running', JobService::find($id)['status']);
    $l = JobService::leaseBatch($id, null, 10);
    eq('running', $l['status']);
    eq(10, count($l['items']));
    JobService::cancel($id);
    eq('cancelled', JobService::find($id)['status']);
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM extraction_job_items WHERE job_id = ? AND status = "leased"', [$id]), 'leases released');
    throws(fn() => JobService::pause($id), 'Cannot change');
    JobService::retry($id);
    eq('queued', JobService::find($id)['status']);
    eq(1, (int)JobService::find($id)['attempts']);
});
T::test('stale agent job is released back to the queue', function () use ($adminId) {
    $j = JobService::create(['keyword' => 'mall', 'limit' => 10], $adminId);
    DB::query('INSERT INTO desktop_devices (uuid, name, status, signing_secret_enc, paired_at, created_at, last_heartbeat_at) VALUES (UUID(), "ghost", "offline", ?, NOW(), NOW(), NOW() - INTERVAL 1 HOUR)', [App\Core\Crypto::encrypt(base64_encode(random_bytes(32)))]);
    $dev = (int)DB::pdo()->lastInsertId();
    DB::query('UPDATE extraction_jobs SET claimed_by_device_id = ?, status = "running", last_activity_at = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$dev, $j['id']]);
    ok(JobService::releaseStale() >= 1);
    eq(null, DB::scalar('SELECT claimed_by_device_id FROM extraction_jobs WHERE id = ?', [$j['id']]));
    JobService::cancel((int)$j['id']);
});

T::suite('Queue');
T::test('unique key prevents duplicates; failures retry with backoff then fail', function () {
    $id = Queue::push('unknown_handler', ['x' => 1], 'default', 'uniq-test', 0, 2);
    ok($id > 0);
    eq(null, Queue::push('unknown_handler', ['x' => 1], 'default', 'uniq-test'));
    $w = new WorkerRunner();
    $w->runQueue();
    $r = DB::one('SELECT * FROM queue_jobs WHERE id = ?', [$id]);
    eq('pending', $r['status']);
    ok(strtotime($r['available_at']) > time() + 10, 'backoff applied');
    DB::query('UPDATE queue_jobs SET available_at = NOW() WHERE id = ?', [$id]);
    $w->runQueue();
    eq('failed', DB::scalar('SELECT status FROM queue_jobs WHERE id = ?', [$id]));
});

T::suite('Exports');
T::test('CSV / XLSX / JSON exports contain the right rows', function () use ($adminId) {
    $n = (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE data_type = "DEMO" AND deleted_at IS NULL');
    ok($n > 0);
    foreach (['csv', 'xlsx', 'json'] as $fmt) {
        $r = ExportService::request($adminId, 1, $fmt, 'all', ['data_type' => 'DEMO']);
        eq($n, $r['download']['rows'], $fmt);
        $f = DB::one('SELECT * FROM exported_files WHERE uuid = ?', [$r['download']['file']]);
        $path = storage_path($f['path']);
        ok(is_file($path));
        if ($fmt === 'csv') {
            eq($n + 1, count(array_filter(explode("\n", (string)file_get_contents($path)))));
        } elseif ($fmt === 'json') {
            $d = json_decode((string)file_get_contents($path), true);
            eq($n, count($d['records']));
            ok(str_contains((string)$d['meta']['notice'], 'DEMO'));
        } else {
            $z = new ZipArchive();
            eq(true, $z->open($path));
        }
        $GLOBALS['EXPORT_' . $fmt] = $r['download'];
    }
});
T::test('download token: valid, wrong token, other user, expired', function () use ($adminId) {
    $d = $GLOBALS['EXPORT_csv'];
    parse_str((string)parse_url($d['url'], PHP_URL_QUERY), $q);
    [$path] = ExportService::resolveDownload($d['file'], $q['token'], $adminId, false);
    ok(is_file($path));
    throws(fn() => ExportService::resolveDownload($d['file'], 'wrong', $adminId, false), 'invalid');
    throws(fn() => ExportService::resolveDownload($d['file'], $q['token'], 999999, false), 'another user');
    DB::query('UPDATE exported_files SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE uuid = ?', [$d['file']]);
    throws(fn() => ExportService::resolveDownload($d['file'], $q['token'], $adminId, false), 'expired');
    ok(ExportService::cleanupExpired() >= 1);
    ok(!is_file($path), 'expired file removed');
});
T::test('large exports are queued for the background worker', function () use ($adminId) {
    App\Core\Settings::set('export.sync_threshold', '5');
    $r = ExportService::request($adminId, 1, 'csv', 'all', ['data_type' => 'DEMO']);
    eq(true, $r['queued']);
    (new WorkerRunner())->runQueue();
    eq('completed', DB::scalar('SELECT status FROM export_jobs WHERE uuid = ?', [$r['uuid']]));
    App\Core\Settings::set('export.sync_threshold', '2000');
});
T::test('exported CSV neutralises formula injection', function () use ($adminId) {
    $jid = (int)DB::scalar('SELECT id FROM extraction_jobs WHERE status = "completed" LIMIT 1');
    DB::query('UPDATE business_records SET name = "=cmd|calc" WHERE job_id = ? LIMIT 1', [$jid]);
    $uuid = DB::scalar('SELECT uuid FROM extraction_jobs WHERE id = ?', [$jid]);
    $r = ExportService::request($adminId, 1, 'csv', 'job', ['data_type' => 'DEMO', 'job' => $uuid]);
    $f = DB::one('SELECT path FROM exported_files WHERE uuid = ?', [$r['download']['file']]);
    $c = (string)file_get_contents(storage_path($f['path']));
    ok(str_contains($c, "'=cmd|calc") && !preg_match('/(^|,)=cmd/m', $c));
});
