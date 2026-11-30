<?php
declare(strict_types=1);

use App\Core\DB;

T::suite('Manual upgrade path (files uploaded before the database is migrated)');
T::test('pending migration: admin → Update Manager, viewer → maintenance, API → 503; web button applies it with a backup first', function () {
    $file = AKDH_ROOT . '/database/migrations/0090_test_pending_marker.php';
    file_put_contents($file, "<?php return ['CREATE TABLE test_pending_marker (id INT PRIMARY KEY) ENGINE=InnoDB'];\n");
    try {
        $admin = $GLOBALS['ADMIN_HTTP'];
        $r = $admin->get('/dashboard');
        eq(302, $r['status']);
        ok(str_ends_with($r['headers']['location'] ?? '', '/updates'), 'admin redirected to Update Manager');
        $u = $admin->get('/updates');
        ok(str_contains($u['body'], 'Database update required') && str_contains($u['body'], '0090_test_pending_marker'));
        $viewer = new Http($GLOBALS['BASE']);
        $viewer->login('viewer@test.local', 'Viewer12345pass');
        eq(503, $viewer->get('/dashboard')['status'], 'viewer sees maintenance');
        eq(503, $admin->get('/api/v1/dashboard/stats')['status'], 'API answers 503 maintenance');
        eq(200, (new Http($GLOBALS['BASE']))->get('/health')['status'], 'health stays reachable');
        $backups = (int)DB::scalar('SELECT COUNT(*) FROM backups');
        $tok = $admin->csrf('/updates');
        $admin->post('/updates/migrate', ['_csrf' => $tok]);
        ok((bool)DB::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = "test_pending_marker"'), 'migration applied');
        eq($backups + 1, (int)DB::scalar('SELECT COUNT(*) FROM backups'), 'database backup taken first');
        eq(200, $admin->get('/dashboard')['status'], 'site usable again');
    } finally {
        @unlink($file);
        DB::query('DROP TABLE IF EXISTS test_pending_marker');
        DB::query('DELETE FROM migrations WHERE version = "0090"');
    }
});
T::test('a failing migration via the web button restores the database', function () {
    $file = AKDH_ROOT . '/database/migrations/0091_test_failing.php';
    file_put_contents($file, "<?php return ['CREATE TABLE test_failing_half (id INT PRIMARY KEY) ENGINE=InnoDB', 'NOT VALID SQL'];\n");
    try {
        $admin = $GLOBALS['ADMIN_HTTP'];
        $tok = $admin->csrf('/updates');
        $admin->post('/updates/migrate', ['_csrf' => $tok]);
        eq(0, (int)DB::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = "test_failing_half"'), 'half-applied DDL rolled back');
        eq(0, (int)DB::scalar('SELECT COUNT(*) FROM migrations WHERE version = "0091"'));
    } finally {
        @unlink($file);
        DB::query('DROP TABLE IF EXISTS test_failing_half');
    }
});

T::suite('Background worker visibility (shared hosting without cron)');
T::test('no cron worker → banner with cron command; "Run worker now" processes waiting jobs from the browser', function () {
    DB::query('DELETE FROM worker_heartbeats');
    DB::query('UPDATE extraction_jobs SET status = "cancelled" WHERE status IN ("queued","running","paused")');
    $job = App\Services\JobService::create(['keyword' => 'clinic', 'limit' => 15, 'execution_target' => 'server', 'allow_duplicate' => true], $GLOBALS['ADMIN_ID']);
    $admin = $GLOBALS['ADMIN_HTTP'];
    $page = $admin->get('/dashboard')['body'];
    ok(str_contains($page, 'Background worker is not running'), 'banner shown');
    ok(str_contains($page, '/bin/worker.php --once --max-time=55 --quiet'), 'cron command shown');
    ok(str_contains($page, '1</strong> job(s)'), 'backlog shown');
    $tok = $admin->csrf();
    $admin->post('/system/run-worker', ['_csrf' => $tok]);
    eq('completed', App\Services\JobService::find((int)$job['id'])['status'], 'job processed from the browser');
    ok(!App\Services\WorkerRunner::cronAlive(), 'a browser run does not pretend cron is configured');
    (new App\Services\WorkerRunner())->run(5, true); // a real (CLI) worker run
    ok(App\Services\WorkerRunner::cronAlive());
    ok(!str_contains($admin->get('/dashboard')['body'], 'Background worker is not running'), 'banner disappears once cron runs');
    $viewer = new Http($GLOBALS['BASE']);
    $viewer->login('viewer@test.local', 'Viewer12345pass');
    DB::query('DELETE FROM worker_heartbeats');
    ok(!str_contains($viewer->get('/dashboard')['body'], 'Background worker is not running'), 'viewers are not shown the admin banner');
    eq(403, $viewer->post('/system/run-worker', ['_csrf' => $viewer->csrf()])['status']);
});
