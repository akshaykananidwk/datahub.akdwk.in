<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\DeviceAuth;

final class Middleware
{
    public static ?array $device = null;

    public static function handle(string $mw, Request $req): ?Response
    {
        [$name, $arg] = array_pad(explode(':', $mw, 2), 2, null);
        return match ($name) {
            'auth' => self::auth($req),
            'guest' => Auth::check() ? Response::redirect('/dashboard') : null,
            'csrf' => self::csrf($req),
            'perm' => self::perm($req, (string)$arg),
            'api' => self::api($req),
            'device' => self::device($req),
            'extension' => self::extension($req),
            'throttle' => self::throttle($req, (string)$arg),
            default => throw new \LogicException("Unknown middleware $name"),
        };
    }

    private static function auth(Request $req): ?Response
    {
        if (Auth::check()) {
            return null;
        }
        if ($req->wantsJson()) {
            throw new HttpException(401, 'unauthenticated', 'Authentication required');
        }
        $_SESSION['_intended'] = $req->path;
        return Response::redirect('/login');
    }

    private static function csrf(Request $req): ?Response
    {
        if (in_array($req->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }
        if (!empty($req->params['_bearer'])) {
            return null;
        }
        if (!Csrf::verify($req)) {
            throw new HttpException(419, 'csrf_mismatch', 'Your session expired or the form token is invalid. Please reload and try again.');
        }
        return null;
    }

    private static function perm(Request $req, string $perm): ?Response
    {
        foreach (explode('|', $perm) as $p) {
            if (Auth::can($p)) {
                return null;
            }
        }
        Audit::log('auth.forbidden', 'permission', $perm, ['path' => $req->path]);
        throw new HttpException(403, 'forbidden', 'You do not have permission to perform this action.');
    }

    /** API auth: session (+CSRF on writes) or user bearer token. */
    private static function api(Request $req): ?Response
    {
        $authz = (string)$req->header('Authorization');
        if (str_starts_with($authz, 'Bearer akdu_')) {
            $user = Auth::userFromBearer(substr($authz, 7));
            if (!$user) {
                throw new HttpException(401, 'invalid_token', 'Invalid or expired access token');
            }
            Auth::setUser($user);
            $req->params['_bearer'] = '1';
            if (!RateLimiter::hit('api_user:' . $user['id'], 300, 60)) {
                throw new HttpException(429, 'rate_limited', 'Too many requests', [], ['Retry-After' => (string)RateLimiter::retryAfter(60)]);
            }
            return null;
        }
        if (!Auth::check()) {
            throw new HttpException(401, 'unauthenticated', 'Authentication required');
        }
        if (!in_array($req->method, ['GET', 'HEAD'], true) && !Csrf::verify($req)) {
            throw new HttpException(419, 'csrf_mismatch', 'Invalid CSRF token');
        }
        if (!RateLimiter::hit('api_user:' . Auth::id(), 600, 60)) {
            throw new HttpException(429, 'rate_limited', 'Too many requests', [], ['Retry-After' => (string)RateLimiter::retryAfter(60)]);
        }
        return null;
    }

    /** Chrome extension bearer tokens (akdx_…), docs/EXTENSION_API.md */
    private static function extension(Request $req): ?Response
    {
        $authz = (string)$req->header('Authorization');
        if (!str_starts_with($authz, 'Bearer akdx_')) {
            throw new HttpException(401, 'invalid_token', 'Extension access token required');
        }
        $cur = \App\Services\ExtensionService::authenticate(substr($authz, 7), $req);
        $req->params['_bearer'] = '1';
        if (!RateLimiter::hit('extension:' . $cur['device']['id'], 300, 60)) {
            throw new HttpException(429, 'rate_limited', 'Too many requests', [], ['Retry-After' => (string)RateLimiter::retryAfter(60)]);
        }
        return null;
    }

    private static function device(Request $req): ?Response
    {
        self::$device = DeviceAuth::authenticate($req);
        if (!RateLimiter::hit('device:' . self::$device['id'], 240, 60)) {
            throw new HttpException(429, 'rate_limited', 'Too many requests', [], ['Retry-After' => (string)RateLimiter::retryAfter(60)]);
        }
        return null;
    }

    private static function throttle(Request $req, string $arg): ?Response
    {
        [$name, $max, $sec] = array_pad(explode(',', $arg), 3, null);
        $max = (int)($max ?: 30);
        $sec = (int)($sec ?: 60);
        if (!RateLimiter::hit("throttle:$name:" . $req->ip(), $max, $sec)) {
            throw new HttpException(429, 'rate_limited', 'Too many requests. Please slow down.', [], ['Retry-After' => (string)RateLimiter::retryAfter($sec)]);
        }
        return null;
    }
}
