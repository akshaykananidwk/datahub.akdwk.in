<?php
declare(strict_types=1);

/**
 * AK DataHub test runner.
 *   AKDH_TEST_DB=akdh_test AKDH_TEST_DB_USER=root AKDH_TEST_DB_PASS= php tests/run.php [filter]
 * Creates a fresh database, runs the real installer, starts the app on PHP's built-in
 * server and executes every suite. Writes tests/results.json.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$work = sys_get_temp_dir() . '/akdh-test-' . getmypid();
@mkdir($work, 0770, true);
putenv("AKDH_CONFIG=$work/config.php");
putenv("AKDH_LOCK=$work/installed.lock");
$db = [
    'host' => getenv('AKDH_TEST_DB_HOST') ?: '127.0.0.1', 'port' => (int)(getenv('AKDH_TEST_DB_PORT') ?: 3306),
    'name' => getenv('AKDH_TEST_DB') ?: 'akdh_test', 'user' => getenv('AKDH_TEST_DB_USER') ?: 'akdh',
    'pass' => getenv('AKDH_TEST_DB_PASS') !== false ? (string)getenv('AKDH_TEST_DB_PASS') : 'akdh_dev_pw', 'socket' => '',
];
if (!preg_match('/test/', $db['name'])) {
    fwrite(STDERR, "Refusing to run: test database name must contain 'test'.\n");
    exit(1);
}
$pdo = new PDO("mysql:host={$db['host']};port={$db['port']}", $db['user'], $db['pass']);
$pdo->exec("DROP DATABASE IF EXISTS `{$db['name']}`");
$pdo->exec("CREATE DATABASE `{$db['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

require dirname(__DIR__) . '/app/bootstrap.php';
require __DIR__ . '/lib.php';

// ---- install exactly like the browser installer ----
$GLOBALS['ADMIN'] = ['email' => 'admin@test.local', 'password' => 'Adm1nTestPass'];
$summary = (new App\Controllers\Web\InstallController())->install([
    'db' => $db,
    'admin' => ['name' => 'Test Admin', 'email' => $GLOBALS['ADMIN']['email'], 'hash' => password_hash($GLOBALS['ADMIN']['password'], PASSWORD_DEFAULT)],
    'app' => ['url' => 'http://127.0.0.1', 'base_path' => '', 'timezone' => 'Asia/Kolkata', 'demo' => true, 'demo_count' => 600, 'force_https' => false],
]);
App\Core\Config::load();
App\Core\DB::setPdo(null);
echo "Installed test instance: " . implode('; ', $summary) . "\n";

// ---- start app server ----
$port = 18000 + random_int(0, 999);
$env = array_merge(getenv(), ['AKDH_CONFIG' => "$work/config.php", 'AKDH_LOCK' => "$work/installed.lock"]);
// AKDH_TEST_OPEN_BASEDIR=1: run the web server like aaPanel/BT hosting (only the site dir + /tmp readable)
$serverArgs = [PHP_BINARY];
if (getenv('AKDH_TEST_OPEN_BASEDIR')) {
    $serverArgs = array_merge($serverArgs, ['-d', 'open_basedir=' . AKDH_ROOT . '/:' . sys_get_temp_dir() . '/']);
    echo "Web server runs with open_basedir=" . AKDH_ROOT . '/:' . sys_get_temp_dir() . "/\n";
}
$server = proc_open(array_merge($serverArgs, ['-S', "127.0.0.1:$port", '-t', AKDH_ROOT . '/public', AKDH_ROOT . '/public/index.php']), [1 => ['file', "$work/server.log", 'a'], 2 => ['file', "$work/server.log", 'a']], $pipes, AKDH_ROOT, $env);
$GLOBALS['BASE'] = "http://127.0.0.1:$port";
for ($i = 0; $i < 50; $i++) {
    if (@file_get_contents($GLOBALS['BASE'] . '/health') !== false) {
        break;
    }
    usleep(100000);
}

$filter = $argv[1] ?? '';
foreach (glob(__DIR__ . '/*Test.php') as $file) {
    if ($filter === '' || stripos(basename($file), $filter) !== false) {
        require $file;
    }
}

proc_terminate($server);
$total = T::$pass + count(T::$fail);
file_put_contents(__DIR__ . '/results.json', json_encode(['generated_at' => date('c'), 'php' => PHP_VERSION, 'db' => App\Core\DB::scalar('SELECT VERSION()'), 'passed' => T::$pass, 'failed' => count(T::$fail), 'tests' => array_map(fn($r) => ['suite' => $r[0], 'test' => $r[1], 'result' => $r[2], 'ms' => $r[3], 'error' => $r[4]], T::$results)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
echo "\n" . str_repeat('─', 60) . "\n";
echo T::$fail ? "\033[31m" : "\033[32m";
echo T::$pass . "/$total passed\033[0m\n";
foreach (T::$fail as $f) {
    echo "  ✘ $f\n";
}
if (T::$fail) {
    echo "Server log: $work/server.log\n";
    @copy("$work/server.log", __DIR__ . '/server.log');
    foreach (glob(AKDH_ROOT . '/storage/logs/*.log') ?: [] as $l) { @copy($l, __DIR__ . '/' . basename($l)); }
}
exit(T::$fail ? 1 : 0);
