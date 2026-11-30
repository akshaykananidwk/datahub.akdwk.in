#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * AK DataHub background worker.
 *   php bin/worker.php                      run forever (systemd / supervisor)
 *   php bin/worker.php --once --max-time=55 cron mode (every minute)
 */
if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__) . '/app/bootstrap.php';
if (!App\Core\Config::installed()) { fwrite(STDERR, "AK DataHub is not installed.\n"); exit(1); }
$opts = getopt('', ['once', 'max-time::', 'quiet']);
$max = isset($opts['max-time']) ? (int)$opts['max-time'] : 0;
$lock = fopen(storage_path('cache/worker-cron.lock'), 'c');
if (isset($opts['once']) && !flock($lock, LOCK_EX | LOCK_NB)) { exit(0); } // previous cron run still busy
$out = isset($opts['quiet']) ? null : fn(string $m) => print($m . PHP_EOL);
(new App\Services\WorkerRunner($out ? Closure::fromCallable($out) : null))->run($max, isset($opts['once']));
