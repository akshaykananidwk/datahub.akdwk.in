#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * Headless installer (CI / server provisioning). Same steps as the browser installer.
 * php bin/install.php --db-host=127.0.0.1 --db-name=akdatahub --db-user=u --db-pass=p \
 *     --admin-email=admin@example.com --admin-password='...' [--admin-name=Admin] [--url=https://datahub.akdwk.in] [--demo=600]
 */
if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__) . '/app/bootstrap.php';
if (App\Core\Config::installed()) { fwrite(STDERR, "Already installed (storage/installed.lock exists).\n"); exit(1); }
$o = getopt('', ['db-host::', 'db-port::', 'db-name:', 'db-user:', 'db-pass::', 'admin-email:', 'admin-password:', 'admin-name::', 'url::', 'demo::', 'timezone::']);
foreach (['db-name', 'db-user', 'admin-email', 'admin-password'] as $k) { if (empty($o[$k])) { fwrite(STDERR, "Missing --$k\n"); exit(1); } }
$pw = (string)$o['admin-password'];
if (strlen($pw) < 10 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) { fwrite(STDERR, "Weak admin password (min 10 chars, letters+digits).\n"); exit(1); }
$url = rtrim((string)($o['url'] ?? 'https://datahub.akdwk.in'), '/');
$st = [
    'db' => ['host' => $o['db-host'] ?? '127.0.0.1', 'port' => (int)($o['db-port'] ?? 3306), 'name' => $o['db-name'], 'user' => $o['db-user'], 'pass' => (string)($o['db-pass'] ?? ''), 'socket' => ''],
    'admin' => ['name' => $o['admin-name'] ?? 'Administrator', 'email' => strtolower((string)$o['admin-email']), 'hash' => password_hash($pw, PASSWORD_DEFAULT)],
    'app' => ['url' => $url, 'base_path' => rtrim((string)(parse_url($url, PHP_URL_PATH) ?? ''), '/'), 'timezone' => $o['timezone'] ?? 'Asia/Kolkata', 'demo' => isset($o['demo']) && (int)$o['demo'] > 0, 'demo_count' => max(500, (int)($o['demo'] ?? 600)), 'force_https' => str_starts_with($url, 'https://')],
];
foreach ((new App\Controllers\Web\InstallController())->install($st) as $line) { echo "✔ $line\n"; }
