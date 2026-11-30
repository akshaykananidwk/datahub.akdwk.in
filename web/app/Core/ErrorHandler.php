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
            throw new \ErrorException($str, 0, $no, $file, $line);
        });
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
