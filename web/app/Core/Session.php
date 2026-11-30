<?php
declare(strict_types=1);

namespace App\Core;

final class Session
{
    public static function start(?Request $req = null): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (PHP_SAPI === 'cli') {
            // Pure CLI (worker, tests): in-memory session array only.
            $_SESSION ??= [];
            return;
        }
        $secure = $req?->isSecure() ?? false;
        session_name('AKDHSESSID');
        $savePath = storage_path('cache/sessions');
        if (!is_dir($savePath)) {
            @mkdir($savePath, 0770, true);
        }
        if (is_writable($savePath)) {
            session_save_path($savePath);
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string)Config::get('security.session_lifetime', 7200));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => rtrim((string)Config::get('app.base_path', ''), '/') . '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        $life = (int)Config::get('security.session_lifetime', 7200);
        if (isset($_SESSION['_last']) && time() - (int)$_SESSION['_last'] > $life) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['_last'] = time();
    }

    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            session_destroy();
        }
    }

    public static function pullFlash(): array
    {
        $f = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $f;
    }
}
