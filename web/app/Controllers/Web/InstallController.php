<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Csrf;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Uuid;
use App\Core\View;
use App\Services\MockDataEngine;
use App\Services\Migrator;
use App\Services\Seeder;

/**
 * Browser-based one-click installer (/install). Permanently disabled once
 * storage/installed.lock exists (returns 404).
 */
final class InstallController
{
    public const STEPS = [1 => 'Requirements', 2 => 'Database', 3 => 'Administrator', 4 => 'Application', 5 => 'Install', 6 => 'Finished'];

    public function handle(Request $req): Response
    {
        if (Config::installed() && empty($_SESSION['install_done'])) {
            throw new HttpException(404, 'not_found', 'Page not found');
        }
        $step = max(1, min(6, (int)($req->query['step'] ?? $_SESSION['install_step'] ?? 1)));
        if (Config::installed()) {
            $step = 6;
        }
        $error = null;
        if ($req->method === 'POST') {
            if (!Csrf::verify($req)) {
                $error = 'Form expired. Please try again.';
            } else {
                try {
                    $step = $this->post($req, $step);
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }
        $data = ['step' => $step, 'steps' => self::STEPS, 'error' => $error, 'state' => $_SESSION['install'] ?? []];
        if ($step === 1) {
            $data['checks'] = self::requirements($req);
        }
        if ($step === 6) {
            $data['summary'] = $_SESSION['install_summary'] ?? [];
            unset($_SESSION['install_done']);
        }
        $_SESSION['install_step'] = $step;
        return Response::html(View::render('install/wizard', $data, null));
    }

    public static function requirements(Request $req): array
    {
        $ext = ['pdo_mysql', 'mbstring', 'json', 'sodium', 'openssl', 'curl', 'zip', 'fileinfo', 'ctype'];
        $checks = [];
        $checks[] = ['PHP version ≥ 8.2', version_compare(PHP_VERSION, '8.2.0', '>='), PHP_VERSION, true];
        foreach ($ext as $e) {
            $checks[] = ["Extension: $e", extension_loaded($e), extension_loaded($e) ? 'loaded' : 'missing', true];
        }
        $server = (string)($req->server['SERVER_SOFTWARE'] ?? PHP_SAPI);
        $checks[] = ['Web server (Apache recommended)', true, $server, false];
        $checks[] = ['mod_rewrite / URL rewriting', function_exists('apache_get_modules') ? in_array('mod_rewrite', apache_get_modules(), true) : true, function_exists('apache_get_modules') ? '' : 'cannot detect; .htaccess included', false];
        foreach (['config', 'storage', 'storage/logs', 'storage/exports', 'storage/backups', 'storage/cache', 'storage/tmp', 'storage/updates'] as $d) {
            $p = AKDH_ROOT . '/' . $d;
            if (!is_dir($p)) {
                @mkdir($p, 0775, true);
            }
            $checks[] = ["Writable: $d/", is_writable($p), is_writable($p) ? 'writable' : 'not writable', true];
        }
        $checks[] = ['SSL / HTTPS', $req->isSecure(), $req->isSecure() ? 'enabled' : 'not detected (required in production)', false];
        $free = @disk_free_space(AKDH_ROOT);
        $checks[] = ['Free disk space ≥ 500 MB', $free === false || $free > 500 * 1024 * 1024, $free === false ? 'unknown' : human_bytes($free), false];
        return $checks;
    }

    private function post(Request $req, int $step): int
    {
        $st = $_SESSION['install'] ?? [];
        switch ($step) {
            case 1:
                foreach (self::requirements($req) as [$name, $ok, , $required]) {
                    if ($required && !$ok) {
                        throw new \RuntimeException("Requirement not met: $name");
                    }
                }
                return 2;
            case 2:
                $db = ['host' => trim((string)($req->post['db_host'] ?? '127.0.0.1')), 'port' => (int)($req->post['db_port'] ?? 3306), 'name' => trim((string)($req->post['db_name'] ?? '')), 'user' => trim((string)($req->post['db_user'] ?? '')), 'pass' => (string)($req->post['db_pass'] ?? ''), 'socket' => ''];
                if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $db['name'])) {
                    throw new \RuntimeException('Database name may contain letters, numbers and underscores only.');
                }
                try {
                    $pdo = DB::connect($db);
                    $ver = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
                } catch (\PDOException $e) {
                    throw new \RuntimeException('Could not connect to MySQL: ' . preg_replace('/\s+/', ' ', $e->getMessage()));
                }
                $isMaria = stripos($ver, 'mariadb') !== false;
                $num = preg_replace('/[^0-9.].*$/', '', $ver);
                if ((!$isMaria && version_compare($num, '8.0.0', '<')) || ($isMaria && version_compare($num, '10.6.0', '<'))) {
                    throw new \RuntimeException("Database server $ver is too old (need MySQL 8.0+ or MariaDB 10.6+).");
                }
                $tables = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
                if ($tables > 0 && empty($req->post['allow_existing'])) {
                    throw new \RuntimeException("The database already contains $tables tables. Use an empty database (or tick the confirmation to install into it).");
                }
                $st['db'] = $db;
                $st['db_version'] = $ver;
                $_SESSION['install'] = $st;
                return 3;
            case 3:
                $name = trim((string)($req->post['admin_name'] ?? ''));
                $email = mb_strtolower(trim((string)($req->post['admin_email'] ?? '')));
                $pw = (string)($req->post['admin_password'] ?? '');
                if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new \RuntimeException('Enter a name and a valid email address.');
                }
                if (strlen($pw) < 10 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
                    throw new \RuntimeException('Password must be at least 10 characters and include letters and numbers.');
                }
                if ($pw !== (string)($req->post['admin_password_confirmation'] ?? '')) {
                    throw new \RuntimeException('Passwords do not match.');
                }
                $st['admin'] = ['name' => mb_substr($name, 0, 120), 'email' => $email, 'hash' => password_hash($pw, PASSWORD_DEFAULT)];
                $_SESSION['install'] = $st;
                return 4;
            case 4:
                $url = rtrim(trim((string)($req->post['app_url'] ?? '')), '/');
                if (!filter_var($url, FILTER_VALIDATE_URL)) {
                    throw new \RuntimeException('Enter the full site URL, e.g. https://datahub.akdwk.in');
                }
                $tz = (string)($req->post['timezone'] ?? 'Asia/Kolkata');
                if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
                    throw new \RuntimeException('Invalid timezone');
                }
                $st['app'] = ['url' => $url, 'base_path' => rtrim((string)(parse_url($url, PHP_URL_PATH) ?? ''), '/'), 'timezone' => $tz, 'demo' => !empty($req->post['generate_demo']), 'demo_count' => max(500, min(5000, (int)($req->post['demo_count'] ?? 600))), 'force_https' => !empty($req->post['force_https'])];
                $_SESSION['install'] = $st;
                return 5;
            case 5:
                if (empty($st['db']) || empty($st['admin']) || empty($st['app'])) {
                    throw new \RuntimeException('Installation data incomplete. Please start again.');
                }
                $_SESSION['install_summary'] = $this->install($st);
                $_SESSION['install_done'] = true;
                unset($_SESSION['install']);
                return 6;
        }
        return $step;
    }

    /** Steps 5–9: migrate, seed, keys, verify, lock. */
    public function install(array $st): array
    {
        $summary = [];
        $key = Crypto::generateKey();
        Config::set('app.key', $key);
        Config::set('db', $st['db']);
        DB::setPdo(DB::connect($st['db']));
        $migrated = (new Migrator())->migrate();
        $summary[] = 'Applied ' . count($migrated) . ' database migration(s)';
        (new Seeder())->run();
        $summary[] = 'Created default roles, permissions, ' . count(Seeder::CATEGORIES) . ' categories and ' . count(Seeder::LOCATIONS) . ' locations';
        $uid = (int)DB::scalar('SELECT id FROM users WHERE email = ?', [$st['admin']['email']]);
        if (!$uid) {
            $uid = DB::insert('users', ['uuid' => Uuid::v4(), 'tenant_id' => 1, 'name' => $st['admin']['name'], 'email' => $st['admin']['email'], 'password_hash' => $st['admin']['hash'], 'status' => 'active', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        }
        DB::query('INSERT IGNORE INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE slug = "super_admin"', [$uid]);
        $summary[] = 'Administrator account created';
        if ($st['app']['demo']) {
            $n = (new MockDataEngine())->generate((int)$st['app']['demo_count'], 20261130);
            $summary[] = "Generated $n simulated DEMO source records (Mock Data Engine)";
        }
        $summary[] = 'Generated a unique 256-bit application encryption key';
        $config = [
            'app' => ['name' => 'AK DataHub', 'url' => $st['app']['url'], 'base_path' => $st['app']['base_path'], 'env' => 'production', 'debug' => false, 'timezone' => $st['app']['timezone'], 'key' => $key],
            'db' => $st['db'],
            'security' => ['session_lifetime' => 7200, 'force_https' => $st['app']['force_https']],
        ];
        $php = "<?php\n// AK DataHub configuration — generated by the installer on " . date('c') . ".\n// PROTECTED FILE: never committed, never overwritten by updates. Keep a secure copy of app.key:\n// without it encrypted secrets and backups cannot be decrypted.\nreturn " . var_export($config, true) . ";\n";
        $cfgFile = getenv('AKDH_CONFIG') ?: AKDH_ROOT . '/config/config.php';
        if (file_put_contents($cfgFile, $php, LOCK_EX) === false) {
            throw new \RuntimeException('Could not write config/config.php');
        }
        @chmod($cfgFile, 0640);
        // verification
        $verify = [
            'config readable' => is_array(require $cfgFile),
            'tables' => (int)DB::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()') >= 40,
            'admin' => (bool)DB::scalar('SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug = "super_admin"', [$uid]),
            'encryption' => Crypto::decrypt(Crypto::encrypt('ok')) === 'ok',
            'migrations' => count((new Migrator())->pending()) === 0,
        ];
        if (in_array(false, $verify, true)) {
            throw new \RuntimeException('Installation verification failed: ' . implode(', ', array_keys(array_filter($verify, fn($v) => !$v))));
        }
        $summary[] = 'Installation verified (' . implode(', ', array_keys($verify)) . ')';
        file_put_contents(Config::lockFile(), json_encode(['installed_at' => date('c'), 'version' => app_version()]));
        $summary[] = 'Installer locked — /install is now permanently disabled';
        return $summary;
    }
}
