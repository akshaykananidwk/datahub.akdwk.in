<?php
declare(strict_types=1);

use App\Core\DB;
use App\Services\DeviceService;
use App\Services\JobService;
use App\Services\MockDataEngine;
use App\Services\RecordQuery;

$B = $GLOBALS['BASE'];

T::suite('Performance & concurrency');
T::test('generate 10,000 additional mock records in < 15 s', function () {
    $t = microtime(true);
    eq(10000, (new MockDataEngine())->generate(10000, 7));
    $s = microtime(true) - $t;
    ok($s < 15, "took {$s}s");
    echo '    · ' . round($s, 2) . " s\n";
});
T::test('5 concurrent desktop agents process 5 jobs with no record processed twice', function () use ($B) {
    DB::query('UPDATE extraction_jobs SET status = "cancelled" WHERE status IN ("queued","running","paused")');
    $agents = [];
    for ($i = 1; $i <= 5; $i++) {
        $a = new FakeAgent($B);
        $a->pair(DeviceService::createPairingCode($GLOBALS['ADMIN_ID'])['code'], "Load-$i");
        $agents[] = $a;
    }
    $jobIds = [];
    foreach (['Gujarat', 'Maharashtra', 'Rajasthan', 'Madhya Pradesh', 'Delhi'] as $st) {
        $jobIds[] = (int)JobService::create(['state' => $st, 'limit' => 300], $GLOBALS['ADMIN_ID'])['id'];
    }
    // run each agent in its own PHP process for real concurrency
    $procs = [];
    $script = sys_get_temp_dir() . '/akdh-agent-' . getmypid() . '.php';
    file_put_contents($script, '<?php require ' . var_export(__DIR__ . '/lib.php', true) . '; $a = new FakeAgent($argv[1]); [$a->deviceId, $a->access, $a->secret] = [$argv[2], $argv[3], $argv[4]]; for ($k = 0; $k < 5; $k++) { if (!$a->work()) { usleep(200000); } }');
    $t = microtime(true);
    foreach ($agents as $a) {
        $procs[] = proc_open([PHP_BINARY, $script, $B, $a->deviceId, $a->access, $a->secret], [], $p);
    }
    foreach ($procs as $p) {
        while (proc_get_status($p)['running']) {
            usleep(50000);
        }
    }
    $secs = microtime(true) - $t;
    $total = 0;
    foreach ($jobIds as $id) {
        $j = JobService::find($id);
        eq('completed', $j['status'], "job $id");
        $total += (int)$j['total_records'];
        eq(0, (int)DB::scalar('SELECT COUNT(*) FROM (SELECT source_ref FROM business_records WHERE job_id = ? GROUP BY source_ref HAVING COUNT(*) > 1) d', [$id]), 'no double processing');
        eq((int)$j['total_records'] - (int)$j['failed_records'], (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE job_id = ?', [$id]));
    }
    $devices = (int)DB::scalar('SELECT COUNT(DISTINCT claimed_by_device_id) FROM extraction_jobs WHERE id IN (' . implode(',', $jobIds) . ')');
    ok($devices >= 3, "work spread over $devices devices");
    echo '    · ' . $total . ' records across ' . count($jobIds) . " jobs by $devices agents in " . round($secs, 2) . ' s (' . round($total / max(0.01, $secs)) . " rec/s)\n";
});
T::test('large-dataset pagination & filtering stays fast (< 300 ms per query)', function () {
    $n = (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE deleted_at IS NULL');
    ok($n >= 1000, "dataset size $n");
    foreach ([['data_type' => 'DEMO'], ['data_type' => 'DEMO', 'q' => 'hotel'], ['data_type' => 'DEMO', 'city' => 'Rajkot', 'sort' => 'rating', 'dir' => 'desc'], ['data_type' => 'DEMO', 'duplicates' => 'hide', 'min_rating' => '4']] as $f) {
        $t = microtime(true);
        $total = RecordQuery::count($f, 1);
        $rows = RecordQuery::page($f, 1, max(1, (int)ceil($total / 25)), 25);
        $ms = (microtime(true) - $t) * 1000;
        ok($ms < 300, json_encode($f) . " took {$ms} ms");
    }
    echo "    · $n records in business_records\n";
});
T::test('Data Management page (last page of results) renders in < 1.5 s', function () {
    $t = microtime(true);
    $r = $GLOBALS['ADMIN_HTTP']->get('/data?per=100&page=50');
    $s = microtime(true) - $t;
    eq(200, $r['status']);
    ok($s < 1.5, "took {$s}s");
});
T::test('server worker throughput: 2,000-record job', function () {
    $j = JobService::create(['limit' => 2000, 'execution_target' => 'server', 'name' => 'Perf server job'], $GLOBALS['ADMIN_ID']);
    $t = microtime(true);
    $w = new App\Services\WorkerRunner();
    while (JobService::find((int)$j['id'])['status'] !== 'completed' && microtime(true) - $t < 120) {
        $w->runServerJobs();
    }
    $s = microtime(true) - $t;
    eq('completed', JobService::find((int)$j['id'])['status']);
    echo '    · ' . $j['total_records'] . ' records in ' . round($s, 2) . ' s (' . round($j['total_records'] / max(0.01, $s)) . " rec/s)\n";
});
T::test('dashboard stats API responds in < 500 ms with large data', function () {
    $t = microtime(true);
    $r = $GLOBALS['ADMIN_HTTP']->get('/api/v1/dashboard/stats');
    $ms = (microtime(true) - $t) * 1000;
    eq(200, $r['status']);
    ok($r['json']['data']['cards']['demo_records'] > 1000);
    ok($ms < 500, "{$ms} ms");
});
