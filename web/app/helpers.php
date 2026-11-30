<?php
declare(strict_types=1);

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Auth;

/** HTML-escape a value for safe output. */
function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** Build an absolute-path URL relative to the application base path. */
function url(string $path = '', array $query = []): string
{
    $base = rtrim((string)Config::get('app.base_path', ''), '/');
    $u = $base . '/' . ltrim($path, '/');
    if ($query) {
        $u .= '?' . http_build_query($query);
    }
    return $u === '' ? '/' : $u;
}

function asset(string $path): string
{
    $file = AKDH_ROOT . '/public/assets/' . ltrim($path, '/');
    $v = is_file($file) ? substr((string)filemtime($file), -6) : '1';
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(Csrf::token()) . '">';
}

function csrf_token(): string
{
    return Csrf::token();
}

function can(string $permission): bool
{
    return Auth::can($permission);
}

function app_version(): string
{
    static $v = null;
    if ($v === null) {
        $v = trim((string)@file_get_contents(AKDH_ROOT . '/VERSION')) ?: '0.0.0';
    }
    return $v;
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function storage_path(string $sub = ''): string
{
    return AKDH_ROOT . '/storage' . ($sub !== '' ? '/' . ltrim($sub, '/') : '');
}

function human_bytes(int|float $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }
    return round($bytes, $i ? 1 : 0) . ' ' . $units[$i];
}

function time_ago(?string $datetime): string
{
    if (!$datetime) {
        return 'never';
    }
    $diff = time() - strtotime($datetime);
    if ($diff < 5) return 'just now';
    if ($diff < 60) return $diff . 's ago';
    if ($diff < 3600) return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    return floor($diff / 86400) . 'd ago';
}

function status_badge(string $status): string
{
    $map = [
        'queued' => 'secondary', 'running' => 'primary', 'paused' => 'warning', 'completed' => 'success',
        'failed' => 'danger', 'cancelled' => 'dark', 'online' => 'success', 'offline' => 'secondary',
        'revoked' => 'danger', 'pending' => 'secondary', 'success' => 'success', 'rolled_back' => 'warning',
        'done' => 'success', 'tested' => 'success', 'in_progress' => 'primary', 'active' => 'success',
        'disabled' => 'secondary', 'idle' => 'info', 'busy' => 'primary', 'error' => 'danger', 'blocked' => 'warning',
    ];
    $c = $map[$status] ?? 'secondary';
    return '<span class="badge rounded-pill text-bg-' . $c . ' badge-status">' . e(str_replace('_', ' ', $status)) . '</span>';
}

function flash(string $type, string $message, bool $html = false): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message, 'html' => $html];
}

function old(string $key, mixed $default = ''): mixed
{
    return $_SESSION['_old'][$key] ?? $default;
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}
