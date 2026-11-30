<?php
declare(strict_types=1);

use App\Core\DB;
use App\Core\Uuid;

$B = $GLOBALS['BASE'];
$A = $GLOBALS['ADMIN'];

// a viewer account for permission tests
$viewerPw = 'Viewer12345pass';
DB::insert('users', ['uuid' => Uuid::v4(), 'tenant_id' => 1, 'name' => 'Vera Viewer', 'email' => 'viewer@test.local', 'password_hash' => password_hash($viewerPw, PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => now()]);
DB::query('INSERT INTO user_roles (user_id, role_id) SELECT u.id, r.id FROM users u, roles r WHERE u.email = "viewer@test.local" AND r.slug = "viewer"');

T::suite('HTTP: authentication & sessions');
T::test('landing, health and login pages render; installer locked (404)', function () use ($B) {
    $h = new Http($B);
    eq(200, $h->get('/')['status']);
    eq(200, $h->get('/login')['status']);
    $hl = $h->get('/health');
    eq('ok', $hl['json']['status']);
    eq(404, $h->get('/install')['status']);
});
T::test('security headers present (CSP, nosniff, frame options); session cookie HttpOnly + SameSite', function () use ($B) {
    $h = new Http($B);
    $r = $h->get('/login');
    ok(str_contains($r['headers']['content-security-policy'] ?? '', "script-src 'self'"));
    eq('nosniff', $r['headers']['x-content-type-options'] ?? '');
    eq('SAMEORIGIN', $r['headers']['x-frame-options'] ?? '');
    $raw = shell_exec('curl -s -D - -o /dev/null ' . escapeshellarg($B . '/login'));
    ok(str_contains((string)$raw, 'HttpOnly') && str_contains((string)$raw, 'SameSite=Lax'));
});
T::test('unauthenticated access redirects to login; API returns 401', function () use ($B) {
    $h = new Http($B);
    $r = $h->get('/dashboard');
    eq(302, $r['status']);
    ok(str_ends_with($r['headers']['location'] ?? '', '/login'));
    eq(401, $h->get('/api/v1/jobs')['status']);
    eq(401, $h->get('/data')['status'] === 302 ? 401 : 0);
});
T::test('login with wrong password fails; correct password succeeds; logout ends session', function () use ($B, $A) {
    $h = new Http($B);
    $r = $h->login($A['email'], 'wrong-password');
    eq(302, $r['status']);
    ok(str_ends_with($r['headers']['location'], '/login'));
    $r = $h->login($A['email'], $A['password']);
    ok(str_ends_with($r['headers']['location'], '/dashboard'));
    eq(200, $h->get('/dashboard')['status']);
    $tok = $h->csrf();
    $h->post('/logout', ['_csrf' => $tok]);
    eq(302, $h->get('/dashboard')['status']);
});
T::test('account locks after 5 failed logins', function () use ($B) {
    DB::insert('users', ['uuid' => Uuid::v4(), 'tenant_id' => 1, 'name' => 'Lock Me', 'email' => 'lock@test.local', 'password_hash' => password_hash('Correct12345', PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => now()]);
    $h = new Http($B);
    for ($i = 0; $i < 5; $i++) {
        $h->login('lock@test.local', 'bad' . $i);
    }
    ok(DB::scalar('SELECT locked_until FROM users WHERE email = "lock@test.local"') !== null, 'locked_until set');
    $h->login('lock@test.local', 'Correct12345');
    eq(302, $h->get('/dashboard')['status'], 'correct password refused while locked');
});

T::suite('HTTP: CSRF, XSS, SQL injection');
$admin = new Http($B);
$admin->login($A['email'], $A['password']);
$GLOBALS['ADMIN_HTTP'] = $admin;
T::test('POST without CSRF token is rejected (419)', function () use ($admin) {
    $r = $admin->post('/categories', ['name' => 'No Csrf Cat']);
    eq(419, $r['status']);
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM categories WHERE name = "No Csrf Cat"'));
    $r = $admin->req('POST', '/api/v1/jobs', ['keyword' => 'x'], [], true);
    eq(419, $r['status']);
});
T::test('stored XSS payload in category name is HTML-escaped on render', function () use ($admin) {
    $tok = $admin->csrf('/categories');
    $admin->post('/categories', ['_csrf' => $tok, 'name' => '<script>alert(1)</script>Evil', 'icon' => 'tag', 'is_active' => '1']);
    ok((bool)DB::scalar('SELECT COUNT(*) FROM categories WHERE name LIKE "<script>%"'), 'stored as data');
    $page = $admin->get('/categories')['body'];
    ok(!str_contains($page, '<script>alert(1)</script>'), 'raw script tag must not appear');
    ok(str_contains($page, '&lt;script&gt;alert(1)&lt;/script&gt;Evil'));
});
T::test('reflected XSS in search parameter is escaped', function () use ($admin) {
    $page = $admin->get('/data?q=' . urlencode('"><img src=x onerror=alert(1)>'))['body'];
    ok(!str_contains($page, '<img src=x onerror=alert(1)>'));
});
T::test('SQL injection attempts in filters and sort are neutralised', function () use ($admin) {
    $all = (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE data_type = "DEMO" AND deleted_at IS NULL');
    $r = $admin->get('/data?q=' . urlencode("' OR '1'='1") . '&per=100');
    eq(200, $r['status']);
    ok(str_contains($r['body'], 'No records found'), 'injection must match nothing');
    $r = $admin->get('/data?sort=' . urlencode('name; DROP TABLE users;--') . '&dir=' . urlencode('asc,(SELECT SLEEP(5))'));
    eq(200, $r['status']);
    ok((bool)DB::scalar('SELECT COUNT(*) FROM users'), 'users table intact');
    $r = $admin->get('/api/v1/jobs?status=' . urlencode("completed' OR 1=1 --"));
    eq(200, $r['status']);
    eq($all, (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE data_type = "DEMO" AND deleted_at IS NULL'));
});
T::test('internal errors are not exposed', function () use ($admin) {
    $r = $admin->get('/jobs/not-a-real-uuid');
    eq(404, $r['status']);
    ok(!str_contains($r['body'], 'PDOException') && !str_contains($r['body'], '/home/'));
});

T::suite('HTTP: RBAC & permission escalation');
$viewer = new Http($B);
$viewer->login('viewer@test.local', $viewerPw);
T::test('viewer can read dashboard and data', function () use ($viewer) {
    eq(200, $viewer->get('/dashboard')['status']);
    eq(200, $viewer->get('/data')['status']);
});
T::test('viewer is forbidden from admin pages and write actions', function () use ($viewer) {
    foreach (['/users', '/roles', '/settings', '/updates', '/backups', '/api-settings', '/mock-data', '/categories'] as $p) {
        eq(403, $viewer->get($p)['status'], $p);
    }
    $tok = $viewer->csrf();
    eq(403, $viewer->post('/extraction', ['_csrf' => $tok, 'keyword' => 'x'])['status']);
    eq(403, $viewer->post('/devices/pairing-code', ['_csrf' => $tok])['status']);
    eq(403, $viewer->post('/data/delete', ['_csrf' => $tok, 'ids' => ['x']])['status']);
});
T::test('viewer cannot escalate by assigning themselves roles', function () use ($viewer) {
    $tok = $viewer->csrf();
    $me = DB::one('SELECT uuid FROM users WHERE email = "viewer@test.local"');
    $r = $viewer->post('/users', ['_csrf' => $tok, 'uuid' => $me['uuid'], 'name' => 'V', 'email' => 'viewer@test.local', 'status' => 'active', 'roles' => [1]]);
    eq(403, $r['status']);
    eq(['viewer'], DB::column('SELECT r.slug FROM roles r JOIN user_roles ur ON ur.role_id = r.id JOIN users u ON u.id = ur.user_id WHERE u.email = "viewer@test.local"'));
});
T::test('admin (non-super) cannot grant super_admin', function () use ($B) {
    DB::insert('users', ['uuid' => Uuid::v4(), 'tenant_id' => 1, 'name' => 'Ad Min', 'email' => 'admin2@test.local', 'password_hash' => password_hash('Admin2pass123', PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => now()]);
    DB::query('INSERT INTO user_roles (user_id, role_id) SELECT u.id, r.id FROM users u, roles r WHERE u.email = "admin2@test.local" AND r.slug = "admin"');
    $h = new Http($B);
    $h->login('admin2@test.local', 'Admin2pass123');
    $tok = $h->csrf('/users');
    $super = (int)DB::scalar('SELECT id FROM roles WHERE slug = "super_admin"');
    $r = $h->post('/users', ['_csrf' => $tok, 'name' => 'Evil', 'email' => 'evil@test.local', 'password' => 'EvilPass12345', 'status' => 'active', 'roles' => [$super]]);
    eq(403, $r['status']);
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM users WHERE email = "evil@test.local"'));
});

T::suite('HTTP: REST API (bearer tokens)');
T::test('POST /auth/login → bearer token; create & read job; refresh rotation; logout revokes', function () use ($B, $A) {
    $h = new Http($B);
    $r = $h->req('POST', '/api/v1/auth/login', ['email' => $A['email'], 'password' => $A['password']], [], true);
    eq(200, $r['status']);
    $t = $r['json']['data'];
    ok(str_starts_with($t['access_token'], 'akdu_'));
    $auth = ['Authorization' => 'Bearer ' . $t['access_token']];
    $c = $h->req('POST', '/api/v1/jobs', ['keyword' => 'college', 'limit' => 5, 'execution_target' => 'server'], $auth, true);
    eq(201, $c['status']);
    $id = $c['json']['data']['uuid'];
    eq(200, $h->req('GET', "/api/v1/jobs/$id", null, $auth)['status']);
    eq(200, $h->req('GET', '/api/v1/dashboard/stats', null, $auth)['status']);
    eq(200, $h->req('GET', '/api/v1/categories', null, $auth)['status']);
    eq(200, $h->req('POST', "/api/v1/jobs/$id/cancel", null, $auth, true)['status']);
    $rf = $h->req('POST', '/api/v1/auth/refresh', ['refresh_token' => $t['refresh_token']], [], true);
    eq(200, $rf['status']);
    eq(401, $h->req('POST', '/api/v1/auth/refresh', ['refresh_token' => $t['refresh_token']], [], true)['status'], 'old refresh token reuse');
    $auth2 = ['Authorization' => 'Bearer ' . $rf['json']['data']['access_token']];
    eq(401, $h->req('GET', '/api/v1/jobs', null, $auth2)['status'], 'reuse revokes all tokens');
    eq(401, $h->req('GET', '/api/v1/jobs', null, ['Authorization' => 'Bearer akdu_forged'])['status']);
});
T::test('validation errors return 422 JSON with field details', function () use ($B, $A) {
    $h = new Http($B);
    $t = $h->req('POST', '/api/v1/auth/login', ['email' => $A['email'], 'password' => $A['password']], [], true)['json']['data'];
    $r = $h->req('POST', '/api/v1/jobs', ['category_id' => 999999], ['Authorization' => 'Bearer ' . $t['access_token']], true);
    eq(422, $r['status']);
    eq('validation_failed', $r['json']['error']['code']);
});
T::test('API login is rate limited', function () use ($B) {
    $h = new Http($B);
    $codes = [];
    for ($i = 0; $i < 12; $i++) {
        $codes[] = $h->req('POST', '/api/v1/auth/login', ['email' => 'nobody@test.local', 'password' => 'x'], [], true)['status'];
    }
    ok(in_array(429, $codes, true), 'expected a 429: ' . implode(',', $codes));
});
