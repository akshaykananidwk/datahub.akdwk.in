<?php
declare(strict_types=1);

namespace App\Core;

/** Converts errors to exceptions, logs them, and never leaks internals to users. */
final class ErrorHandler
{
    public static function register(): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', Config::debug() ? '1' : '0');
        set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
            if (!(error_reporting() & $no)) {
                return false;
            }
            // Deprecations announce future removals; they must never break a request on a newer
            // PHP version (e.g. the curl_close deprecation in PHP 8.5). Log them once and continue.
            if ($no === E_DEPRECATED || $no === E_USER_DEPRECATED) {
                self::logDeprecation($str, $file, $line);
                return true;
            }
            throw new \ErrorException($str, 0, $no, $file, $line);
        });
    }

    private static array $seenDeprecations = [];

    public static function logDeprecation(string $msg, string $file, int $line): void
    {
        $key = $file . ':' . $line;
        if (isset(self::$seenDeprecations[$key])) {
            return;
        }
        self::$seenDeprecations[$key] = true;
        try {
            Logger::warning('PHP deprecation: ' . $msg, ['file' => str_replace(AKDH_ROOT, '', $file) . ':' . $line, 'php' => PHP_VERSION], 'php');
        } catch (\Throwable) {
            // logging must never break the request either
        }
    }

    public static function render(\Throwable $e, Request $req): Response
    {
        if ($e instanceof HttpException) {
            if ($req->wantsJson()) {
                return Response::error($e->errorCode, $e->getMessage(), $e->status, $e->extra, $e->headers);
            }
            return Response::html(View::render('errors/error', ['code' => $e->status, 'message' => $e->getMessage()], 'layouts/blank'), $e->status);
        }
        $ref = substr(bin2hex(random_bytes(6)), 0, 12);
        Logger::error('Unhandled exception', [
            'ref' => $ref,
            'type' => get_class($e),
            'message' => $e->getMessage(),
            'file' => str_replace(AKDH_ROOT, '', $e->getFile()) . ':' . $e->getLine(),
            'path' => $req->path,
        ], 'exception');
        $msg = Config::debug() ? $e->getMessage() : 'An internal error occurred. Reference: ' . $ref;
        if ($req->wantsJson()) {
            return Response::error('server_error', $msg, 500, ['reference' => $ref]);
        }
        try {
            return Response::html(View::render('errors/error', ['code' => 500, 'message' => $msg], 'layouts/blank'), 500);
        } catch (\Throwable) {
            return Response::html('<h1>500</h1><p>' . e($msg) . '</p>', 500);
        }
    }
}
