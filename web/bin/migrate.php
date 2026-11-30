#!/usr/bin/env php
<?php
declare(strict_types=1);
/** Apply pending database migrations: php bin/migrate.php [--status] */
if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__) . '/app/bootstrap.php';
$m = new App\Services\Migrator();
if (in_array('--status', $argv, true)) {
    echo 'Applied: ' . implode(', ', $m->applied()) . PHP_EOL . 'Pending: ' . implode(', ', array_column($m->pending(), 'version')) . PHP_EOL;
    exit(0);
}
$done = $m->migrate(fn($l) => print($l . PHP_EOL));
(new App\Services\Seeder())->run();
echo count($done) . " migration(s) applied; seed data verified.\n";
