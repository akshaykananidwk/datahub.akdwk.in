<?php
declare(strict_types=1);

use App\Core\DB;
use App\Services\BackupService;
use App\Services\LocalReleaseSource;
use App\Services\UpdateService;

/** Copy the application into a sandbox directory that plays the role of a live install. */
function akdh_sandbox(): string
{
    $dst = sys_get_temp_dir() . '/akdh-site-' . bin2hex(random_bytes(3));
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(AKDH_ROOT, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen(AKDH_ROOT) + 1);
        if (preg_match('#^(storage/(backups|exports|updates|tmp|cache|logs)/.+|dist/|tests/results\.json)#', $rel)) {
            continue;
        }
        $f->isDir() ? @mkdir("$dst/$rel", 0775, true) : copy($f->getPathname(), "$dst/$rel");
    }
    foreach (['backups', 'exports', 'updates', 'tmp', 'cache', 'logs'] as $d) {
        @mkdir("$dst/storage/$d", 0775, true);
    }
    file_put_contents("$dst/config/config.php", "<?php return ['marker' => 'PROTECTED-CONFIG'];\n");
    file_put_contents("$dst/storage/user-upload.txt", 'user data');
    return $dst;
}

/** Version $n patch releases above the installed one (keeps tests valid across version bumps). */
function akdh_next(int $n): string
{
    [$a, $b, $c] = array_map('intval', explode('.', trim((string)file_get_contents(AKDH_ROOT . '/VERSION'))));
    return "$a.$b." . ($c + $n);
}

/** Build a signed release from a modified copy of $site. Returns release dir. */
function akdh_release(string $site, string $version, string $sk, ?callable $mutate = null, bool $sign = true): string
{
    $src = sys_get_temp_dir() . '/akdh-src-' . bin2hex(random_bytes(3));
    shell_exec('cp -r ' . escapeshellarg($site) . ' ' . escapeshellarg($src));
    file_put_contents("$src/VERSION", $version . "\n");
    file_put_contents("$src/app/ReleaseMarker.php", "<?php // release $version\n");
    file_put_contents("$src/database/migrations/0099_update_test_marker.php", "<?php return ['CREATE TABLE update_test_marker (id INT PRIMARY KEY) ENGINE=InnoDB'];\n");
    $mutate && $mutate($src);
    $out = sys_get_temp_dir() . '/akdh-rel-' . bin2hex(random_bytes(3));
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(AKDH_ROOT . '/bin/make-release.php') . ' --root=' . escapeshellarg($src) . ' --version=' . escapeshellarg($version) . ' --out=' . escapeshellarg($out);
    shell_exec('AKDH_RELEASE_KEY=' . escapeshellarg(base64_encode($sk)) . " $cmd 2>&1");
    if (!$sign) {
        file_put_contents("$out/SHA256SUMS.sig", base64_encode(random_bytes(64)));
    }
    return $out;
}

$kp = sodium_crypto_sign_keypair();
$SK = sodium_crypto_sign_secretkey($kp);
$PK = base64_encode(sodium_crypto_sign_publickey($kp));
DB::query('UPDATE update_configurations SET public_key = ?', [$PK]);

T::suite('Backup manager');
T::test('full encrypted backup and database restore', function () {
    $site = akdh_sandbox();
    $svc = new BackupService($site);
    $b = $svc->create('full', 'manual', $GLOBALS['ADMIN_ID']);
    eq('completed', $b['status']);
    ok(str_ends_with((string)$b['files_path'], '.enc') && str_ends_with((string)$b['db_path'], '.enc'));
    eq(App\Core\Crypto::FILE_MAGIC, substr((string)file_get_contents($site . '/' . $b['db_path']), 0, 8), 'encrypted on disk');
    $before = (int)DB::scalar('SELECT COUNT(*) FROM categories');
    DB::query('INSERT INTO categories (uuid, tenant_id, name, slug, created_at) VALUES (UUID(), 1, "Temp Restore Test", "temp-restore-test", NOW())');
    $svc->restore($b, false, true);
    eq($before, (int)DB::scalar('SELECT COUNT(*) FROM categories'), 'database restored');
    eq('completed', DB::scalar('SELECT status FROM backups WHERE id = ?', [$b['id']]), 'backup record survives its own restore');
    ok((int)DB::scalar('SELECT size_bytes FROM backups WHERE id = ?', [$b['id']]) > 0);
    file_put_contents("$site/app/helpers.php", '<?php // corrupted');
    file_put_contents("$site/database/migrations/0097_added_later.php", "<?php return [];\n");
    $svc->restore($b, true, false, UpdateService::ALLOWLIST);
    ok(!is_file("$site/database/migrations/0097_added_later.php"), 'file newer than the backup removed (point-in-time restore)');
    eq('user data', file_get_contents("$site/storage/user-upload.txt"), 'storage untouched by file restore');
    ok(str_contains((string)file_get_contents("$site/app/helpers.php"), 'function e('), 'files restored');
    eq('PROTECTED-CONFIG', (require "$site/config/config.php")['marker']);
});

T::suite('GitHub auto-update (signed releases)');
T::test('successful update: verify, backup, apply, migrate, health check; protected files preserved', function () use ($SK) {
    $site = akdh_sandbox();
    $rel = akdh_release($site, akdh_next(1), $SK);
    $h = (new UpdateService($site, new LocalReleaseSource($rel)))->apply($GLOBALS['ADMIN_ID']);
    eq('success', $h['status'], (string)$h['error_log']);
    eq(akdh_next(1), trim((string)file_get_contents("$site/VERSION")));
    ok(is_file("$site/app/ReleaseMarker.php"));
    eq('PROTECTED-CONFIG', (require "$site/config/config.php")['marker'], 'config.php untouched');
    eq('user data', file_get_contents("$site/storage/user-upload.txt"), 'storage untouched');
    ok((bool)DB::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = "update_test_marker"'), 'migration applied');
    ok($h['backup_id'] !== null, 'pre-update backup recorded');
    $health = json_decode((string)$h['health_check'], true);
    ok(!in_array(false, $health, true));
    ok(!is_file("$site/storage/maintenance.flag"), 'maintenance disabled');
    ok(count(json_decode((string)$h['steps'], true)) >= 14, 'all steps recorded');
    DB::query('DROP TABLE update_test_marker');
    DB::query('DELETE FROM migrations WHERE version = "0099"');
});
T::test('invalid signature is refused before anything is touched', function () use ($SK) {
    $site = akdh_sandbox();
    $rel = akdh_release($site, akdh_next(2), $SK, null, false);
    $h = (new UpdateService($site, new LocalReleaseSource($rel)))->apply($GLOBALS['ADMIN_ID']);
    eq('failed', $h['status']);
    ok(str_contains((string)$h['error_log'], 'signature'), (string)$h['error_log']);
    eq(trim((string)file_get_contents(AKDH_ROOT . '/VERSION')), trim((string)file_get_contents("$site/VERSION")));
    eq(null, $h['backup_id']);
});
T::test('tampered archive (checksum mismatch) is refused', function () use ($SK) {
    $site = akdh_sandbox();
    $rel = akdh_release($site, akdh_next(3), $SK);
    $zip = glob("$rel/*.zip")[0];
    $z = new ZipArchive();
    $z->open($zip);
    $z->addFromString('app/backdoor.php', '<?php system($_GET["c"]);');
    $z->close();
    $h = (new UpdateService($site, new LocalReleaseSource($rel)))->apply($GLOBALS['ADMIN_ID']);
    eq('failed', $h['status']);
    ok(str_contains((string)$h['error_log'], 'checksum'));
    ok(!is_file("$site/app/backdoor.php"));
});
T::test('signed release that tries to overwrite config.php or leave the allowlist is refused', function () use ($SK) {
    $site = akdh_sandbox();
    foreach ([['config/config.php', 'protected'], ['storage/evil.php', 'protected'], ['index.php', 'allowlist'], ['../escape.php', 'unsafe']] as [$path, $expect]) {
        $rel = akdh_release($site, akdh_next(4), $SK);
        $zip = glob("$rel/*.zip")[0];
        $z = new ZipArchive();
        $z->open($zip);
        $z->addFromString($path, '<?php return ["marker" => "OVERWRITTEN"];');
        $z->close();
        $sums = hash_file('sha256', $zip) . '  ' . basename($zip) . "\n";
        file_put_contents("$rel/SHA256SUMS", $sums);
        file_put_contents("$rel/SHA256SUMS.sig", base64_encode(sodium_crypto_sign_detached($sums, $SK)));
        $h = (new UpdateService($site, new LocalReleaseSource($rel)))->apply($GLOBALS['ADMIN_ID']);
        eq('failed', $h['status'], $path);
        ok(str_contains((string)$h['error_log'], $expect), "$path: " . $h['error_log']);
    }
    eq('PROTECTED-CONFIG', (require "$site/config/config.php")['marker']);
});
T::test('failed health check triggers automatic rollback of files and database', function () use ($SK) {
    $site = akdh_sandbox();
    $origHelpers = file_get_contents("$site/app/helpers.php");
    $rel = akdh_release($site, akdh_next(5), $SK, function ($src) {
        file_put_contents("$src/app/helpers.php", "<?php // broken release\n");
    });
    $h = (new UpdateService($site, new LocalReleaseSource($rel)))->apply($GLOBALS['ADMIN_ID'], false, true);
    eq('rolled_back', $h['status'], (string)$h['error_log']);
    eq($origHelpers, file_get_contents("$site/app/helpers.php"), 'file restored');
    eq(trim((string)file_get_contents(AKDH_ROOT . '/VERSION')), trim((string)file_get_contents("$site/VERSION")), 'version restored');
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = "update_test_marker"'), 'migration rolled back');
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM migrations WHERE version = "0099"'));
    ok(!is_file("$site/database/migrations/0099_update_test_marker.php"), 'file added by failed release removed');
    ok(!is_file("$site/app/ReleaseMarker.php"), 'new app file removed');
    $rb = json_decode((string)$h['rollback_details'], true);
    ok(($rb['files_restored'] ?? 0) > 50);
    ok(!is_file("$site/storage/maintenance.flag"));
    eq('PROTECTED-CONFIG', (require "$site/config/config.php")['marker']);
});
T::test('migration failing half-way is rolled back including the database', function () use ($SK) {
    $site = akdh_sandbox();
    $rel = akdh_release($site, akdh_next(7), $SK, function ($src) {
        file_put_contents("$src/database/migrations/0098_half_broken.php", "<?php return ['CREATE TABLE half_broken_marker (id INT PRIMARY KEY) ENGINE=InnoDB', 'NOT VALID SQL'];\n");
    });
    $h = (new UpdateService($site, new LocalReleaseSource($rel)))->apply($GLOBALS['ADMIN_ID']);
    eq('rolled_back', $h['status'], (string)$h['error_log']);
    ok(str_contains((string)$h['error_log'], 'Migration'), (string)$h['error_log']);
    eq(0, (int)DB::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ("half_broken_marker", "update_test_marker")'), 'DDL from the failed migration undone');
    ok(!is_file("$site/database/migrations/0098_half_broken.php"));
    eq(trim((string)file_get_contents(AKDH_ROOT . '/VERSION')), trim((string)file_get_contents("$site/VERSION")));
});
T::test('update refuses releases without a configured public key', function () use ($SK) {
    DB::query('UPDATE update_configurations SET public_key = NULL');
    $site = akdh_sandbox();
    $rel = akdh_release($site, akdh_next(6), $SK);
    $h = (new UpdateService($site, new LocalReleaseSource($rel)))->apply($GLOBALS['ADMIN_ID']);
    eq('failed', $h['status']);
    ok(str_contains((string)$h['error_log'], 'public key'));
});
T::test('GitHub token is encrypted at rest and never rendered', function () {
    UpdateService::saveConfig(['repo_url' => 'https://github.com/akshaykananidwk/datahub.akdwk.in', 'branch' => 'main', 'github_token' => 'ghp_TESTTOKEN1234567890'], $GLOBALS['ADMIN_ID']);
    $c = UpdateService::config();
    ok(!str_contains((string)$c['token_enc'], 'TESTTOKEN'));
    eq('akshaykananidwk', $c['repo_owner']);
    $page = $GLOBALS['ADMIN_HTTP']->get('/updates')['body'];
    ok(!str_contains($page, 'ghp_TESTTOKEN') && !str_contains($page, (string)$c['token_enc']));
    ok(!str_contains((string)DB::scalar('SELECT GROUP_CONCAT(details) FROM audit_logs'), 'ghp_TESTTOKEN'), 'not in audit log');
});
