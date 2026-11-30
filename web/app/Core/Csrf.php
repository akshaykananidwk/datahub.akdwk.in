<?php
declare(strict_types=1);

namespace App\Core;

final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public static function verify(Request $req): bool
    {
        $sent = (string)($req->post['_csrf'] ?? $req->header('X-CSRF-Token') ?? ($req->isJson() ? ($req->json()['_csrf'] ?? '') : ''));
        $known = (string)($_SESSION['_csrf'] ?? '');
        return $known !== '' && $sent !== '' && hash_equals($known, $sent);
    }
}
