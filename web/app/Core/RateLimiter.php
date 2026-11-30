<?php
declare(strict_types=1);

namespace App\Core;

/** Fixed-window rate limiter backed by MySQL (Redis-ready interface). */
final class RateLimiter
{
    /** Returns true when the request is allowed. */
    public static function hit(string $key, int $max, int $windowSeconds): bool
    {
        $k = substr(hash('sha256', $key), 0, 64);
        $window = (int)(floor(time() / $windowSeconds) * $windowSeconds);
        DB::query(
            'INSERT INTO rate_limits (rl_key, window_start, hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE hits = IF(window_start = VALUES(window_start), hits + 1, 1), window_start = VALUES(window_start)',
            [$k, $window]
        );
        $hits = (int)DB::scalar('SELECT hits FROM rate_limits WHERE rl_key = ?', [$k]);
        return $hits <= $max;
    }

    public static function retryAfter(int $windowSeconds): int
    {
        return $windowSeconds - (time() % $windowSeconds);
    }

    public static function clear(string $key): void
    {
        DB::query('DELETE FROM rate_limits WHERE rl_key = ?', [substr(hash('sha256', $key), 0, 64)]);
    }
}
