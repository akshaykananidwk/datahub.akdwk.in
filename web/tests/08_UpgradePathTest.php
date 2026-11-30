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
