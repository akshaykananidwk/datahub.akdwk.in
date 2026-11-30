<?php
declare(strict_types=1);

namespace App\Core;

/** Writes to storage/logs/app-YYYY-MM-DD.log and the system_logs table (warning+). */
final class Logger
{
    private static bool $writingDb = false;

    public static function log(string $level, string $message, array $context = [], string $channel = 'app'): void
    {
        $context = Audit::scrub($context);
        $line = sprintf("[%s] %s.%s: %s %s\n", date('c'), $channel, strtoupper($level), $message, $context ? json_encode($context, JSON_UNESCAPED_SLASHES) : '');
        $dir = AKDH_ROOT . '/storage/logs';
        if (is_dir($dir) && is_writable($dir)) {
            @file_put_contents($dir . '/app-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
        }
        if (in_array($level, ['warning', 'error', 'critical', 'info'], true) && !self::$writingDb && Config::installed()) {
            self::$writingDb = true;
            try {
                DB::insert('system_logs', [
                    'level' => $level,
                    'channel' => mb_substr($channel, 0, 50),
                    'message' => mb_substr($message, 0, 1000),
                    'context' => $context ? json_encode($context, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
                    'created_at' => now(),
                ]);
            } catch (\Throwable) {
                // DB unavailable — file log is the fallback.
            } finally {
                self::$writingDb = false;
            }
        }
    }

    public static function info(string $m, array $c = [], string $ch = 'app'): void { self::log('info', $m, $c, $ch); }
    public static function warning(string $m, array $c = [], string $ch = 'app'): void { self::log('warning', $m, $c, $ch); }
    public static function error(string $m, array $c = [], string $ch = 'app'): void { self::log('error', $m, $c, $ch); }
    public static function debug(string $m, array $c = [], string $ch = 'app'): void { self::log('debug', $m, $c, $ch); }
}
