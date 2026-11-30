<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Settings;
use App\Core\Uuid;

/**
 * Chrome Extension integration (docs/EXTENSION_API.md).
 * Extension users are ordinary website users (same accounts, roles, lockout rules);
 * each browser installation is a chrome_extension_devices row with its own rotating sessions.
 */
final class ExtensionService
{
    public const ACCESS_TTL = 3600;
    public const REFRESH_TTL = 30 * 86400;
    public const ONLINE_WINDOW = 600; // seconds since last request to count as "active"

    /** @var array{user: array, device: array, session: array}|null */
    public static ?array $current = null;

    public static function versionInfo(?string $installed): array
    {
        $latest = DB::one('SELECT * FROM chrome_extension_versions WHERE is_active = 1 ORDER BY id DESC LIMIT 1');
        // highest active version wins (ids may not follow version order)
        foreach (DB::all('SELECT * FROM chrome_extension_versions WHERE is_active = 1') as $v) {
            if (!$latest || version_compare($v['version'], $latest['version'], '>')) {
                $latest = $v;
            }
        }
        $min = (string)Settings::get('extension.min_version', '1.0.0');
        $latestV = $latest['version'] ?? $min;
        $download = (string)($latest['download_url'] ?? '/extension');
        if (str_starts_with($download, '/')) {
            $download = rtrim((string)\App\Core\Config::get('app.url', ''), '/') . $download;
        }
        return [
            'installed' => $installed,
            'latest' => $latestV,
            'min_supported' => $min,
            'update_available' => $installed !== null && self::validVersion($installed) && version_compare($latestV, $installed, '>'),
            'supported' => $installed === null || !self::validVersion($installed) || version_compare($installed, $min, '>='),
            'release_notes' => $latest['release_notes'] ?? null,
            'download_url' => $download,
            'released_at' => $latest['released_at'] ?? null,
        ];
    }

    public static function validVersion(string $v): bool
    {
        return (bool)preg_match('/^\d+\.\d+\.\d+$/', $v);
    }

    /** 426 when the installed extension is older than the minimum supported version. */
    public static function assertSupported(?string $installed): void
    {
        if ($installed !== null && self::validVersion($installed)) {
            $v = self::versionInfo($installed);
            if (!$v['supported']) {
                throw new HttpException(426, 'upgrade_required', "This extension version ($installed) is no longer supported. Please install version {$v['min_supported']} or newer.", ['min_version' => $v['min_supported'], 'latest_version' => $v['latest'], 'download_url' => $v['download_url']]);
            }
        }
    }

    public static function login(array $in, Request $req): array
    {
        $dev = is_array($in['device'] ?? null) ? $in['device'] : [];
        $installation = (string)($dev['installation_id'] ?? '');
        if (!Uuid::valid($installation)) {
            throw HttpException::validation(['device.installation_id' => 'A valid installation_id (UUID) is required.']);
        }
        $version = mb_substr((string)($dev['extension_version'] ?? $req->header('X-Extension-Version') ?? ''), 0, 30);
        self::assertSupported($version !== '' ? $version : null);
        [$user, $err] = Auth::attempt((string)($in['email'] ?? ''), (string)($in['password'] ?? ''), $req->ip());
        if (!$user) {
            throw new HttpException(401, 'invalid_credentials', (string)$err);
        }
        Auth::setUser($user);
        if (!Auth::can('extraction.view')) {
            throw new HttpException(403, 'forbidden', 'Your account is not allowed to use the AK DataHub extension.');
        }
        $s = static fn($k, $max) => mb_substr(trim((string)($dev[$k] ?? '')), 0, $max) ?: null;
        $existing = DB::one('SELECT * FROM chrome_extension_devices WHERE user_id = ? AND installation_id = ? AND deleted_at IS NULL', [$user['id'], $installation]);
        if ($existing && $existing['status'] === 'revoked') {
            Audit::log('extension.login_revoked', 'extension_device', $existing['uuid'], [], (int)$user['id']);
            throw new HttpException(403, 'extension_revoked', 'Access for this browser has been revoked by an administrator.');
        }
        $now = date('Y-m-d H:i:s');
        $fields = ['name' => $s('name', 120) ?? 'Chrome extension', 'browser' => $s('browser', 60), 'browser_version' => $s('browser_version', 40), 'os' => $s('os', 80), 'extension_version' => $version ?: null, 'last_seen_at' => $now, 'last_ip' => $req->ip(), 'updated_at' => $now];
        if ($existing) {
            DB::update('chrome_extension_devices', $fields, 'id = :id', ['id' => $existing['id']]);
            $deviceId = (int)$existing['id'];
            // one live session per installation: older sessions end on re-login
            DB::query('UPDATE chrome_extension_sessions SET revoked_at = NOW() WHERE device_id = ? AND revoked_at IS NULL', [$deviceId]);
        } else {
            $deviceId = DB::insert('chrome_extension_devices', $fields + ['uuid' => Uuid::v4(), 'tenant_id' => (int)$user['tenant_id'], 'user_id' => (int)$user['id'], 'installation_id' => $installation, 'status' => 'active', 'created_at' => $now]);
            Notifier::send(null, 'info', 'Chrome extension connected: ' . $fields['name'], $user['name'] . ' signed in from the AK DataHub Chrome extension.', '/extensions');
        }
        $device = DB::one('SELECT * FROM chrome_extension_devices WHERE id = ?', [$deviceId]);
        $tokens = self::issue($deviceId, (int)$user['id'], $req->ip());
        self::log($deviceId, (int)$user['id'], 'info', 'login', 'Signed in', $version);
        Audit::log('extension.login', 'extension_device', $device['uuid'], ['version' => $version], (int)$user['id']);
        return $tokens + [
            'device_id' => $device['uuid'],
            'user' => self::userPayload($user),
            'version' => self::versionInfo($version ?: null),
            'server_time' => time(),
        ];
    }

    private static function userPayload(array $user): array
    {
        Auth::setUser($user);
        return ['uuid' => $user['uuid'], 'name' => $user['name'], 'email' => $user['email'], 'permissions' => array_keys(Auth::permissions())];
    }

    public static function issue(int $deviceId, int $userId, string $ip): array
    {
        $access = 'akdx_' . Crypto::token(32);
        $refresh = 'akdy_' . Crypto::token(40);
        $exp = time() + self::ACCESS_TTL;
        DB::insert('chrome_extension_sessions', [
            'device_id' => $deviceId, 'user_id' => $userId, 'access_token_hash' => Crypto::hash($access), 'refresh_token_hash' => Crypto::hash($refresh),
            'access_expires_at' => date('Y-m-d H:i:s', $exp), 'refresh_expires_at' => date('Y-m-d H:i:s', time() + self::REFRESH_TTL),
            'ip' => $ip, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        return ['access_token' => $access, 'access_expires_at' => gmdate('Y-m-d\TH:i:s\Z', $exp), 'refresh_token' => $refresh];
    }

    public static function refresh(string $refreshToken, Request $req): array
    {
        $result = DB::transaction(function () use ($refreshToken, $req) {
            $s = DB::one('SELECT s.*, d.status device_status, d.uuid device_uuid, u.status user_status, u.deleted_at user_deleted FROM chrome_extension_sessions s JOIN chrome_extension_devices d ON d.id = s.device_id JOIN users u ON u.id = s.user_id WHERE s.refresh_token_hash = ? FOR UPDATE', [Crypto::hash($refreshToken)]);
            if (!$s) {
                throw new HttpException(401, 'invalid_token', 'Invalid refresh token');
            }
            if ($s['device_status'] === 'revoked') {
                throw new HttpException(403, 'extension_revoked', 'Access for this browser has been revoked by an administrator.');
            }
            if ($s['user_status'] !== 'active' || $s['user_deleted'] !== null) {
                throw new HttpException(401, 'invalid_token', 'Account is disabled');
            }
            if ($s['rotated_at'] !== null) {
                return ['reuse' => $s];
            }
            if ($s['revoked_at'] !== null || strtotime((string)$s['refresh_expires_at']) < time()) {
                throw new HttpException(401, 'invalid_token', 'Session expired; please sign in again');
            }
            DB::query('UPDATE chrome_extension_sessions SET rotated_at = NOW(), revoked_at = NOW() WHERE id = ?', [$s['id']]);
            return self::issue((int)$s['device_id'], (int)$s['user_id'], $req->ip());
        });
        if (isset($result['reuse'])) {
            $s = $result['reuse'];
            DB::query('UPDATE chrome_extension_sessions SET revoked_at = NOW() WHERE device_id = ? AND revoked_at IS NULL', [$s['device_id']]);
            self::log((int)$s['device_id'], (int)$s['user_id'], 'warning', 'refresh_reuse', 'Rotated refresh token reused; all sessions revoked', null);
            Audit::log('extension.refresh_reuse_detected', 'extension_device', $s['device_uuid'], [], (int)$s['user_id']);
            throw new HttpException(401, 'invalid_token', 'Refresh token reuse detected; please sign in again');
        }
        return $result;
    }

    /** Bearer authentication for akdx_ tokens. Sets Auth user. */
    public static function authenticate(string $token, Request $req): array
    {
        $s = DB::one('SELECT * FROM chrome_extension_sessions WHERE access_token_hash = ?', [Crypto::hash($token)]);
        if (!$s) {
            throw new HttpException(401, 'invalid_token', 'Invalid or revoked access token');
        }
        $device = DB::one('SELECT * FROM chrome_extension_devices WHERE id = ? AND deleted_at IS NULL', [$s['device_id']]);
        if (!$device) {
            throw new HttpException(401, 'invalid_token', 'This browser is no longer registered');
        }
        // revocation is reported explicitly (checked before the session) so the extension can tell the user
        if ($device['status'] === 'revoked') {
            throw new HttpException(403, 'extension_revoked', 'Access for this browser has been revoked by an administrator.');
        }
        if ($s['revoked_at'] !== null) {
            throw new HttpException(401, 'invalid_token', 'Invalid or revoked access token');
        }
        if (strtotime((string)$s['access_expires_at']) < time()) {
            throw new HttpException(401, 'token_expired', 'Access token expired; refresh required');
        }
        $user = DB::one('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL AND status = "active"', [$s['user_id']]);
        if (!$user) {
            throw new HttpException(401, 'invalid_token', 'Account is disabled');
        }
        $version = $req->header('X-Extension-Version');
        $version = $version !== null && self::validVersion($version) ? $version : null;
        self::assertSupported($version);
        DB::query('UPDATE chrome_extension_sessions SET last_used_at = NOW() WHERE id = ?', [$s['id']]);
        DB::query('UPDATE chrome_extension_devices SET last_seen_at = NOW(), last_ip = ?, extension_version = COALESCE(?, extension_version) WHERE id = ?', [$req->ip(), $version, $device['id']]);
        Auth::setUser($user);
        return self::$current = ['user' => $user, 'device' => $device, 'session' => $s];
    }

    public static function logout(): void
    {
        if (self::$current) {
            DB::query('UPDATE chrome_extension_sessions SET revoked_at = NOW() WHERE id = ?', [self::$current['session']['id']]);
            self::log((int)self::$current['device']['id'], (int)self::$current['user']['id'], 'info', 'logout', 'Signed out', null);
        }
    }

    public static function revoke(int $deviceId, ?int $by): void
    {
        $d = DB::one('SELECT uuid FROM chrome_extension_devices WHERE id = ?', [$deviceId]);
        if (!$d) {
            throw new HttpException(404, 'not_found', 'Extension installation not found');
        }
        DB::query('UPDATE chrome_extension_devices SET status = "revoked", revoked_at = NOW(), revoked_by = ? WHERE id = ?', [$by, $deviceId]);
        DB::query('UPDATE chrome_extension_sessions SET revoked_at = NOW() WHERE device_id = ? AND revoked_at IS NULL', [$deviceId]);
        self::log($deviceId, null, 'warning', 'revoked', 'Access revoked by administrator', null);
        Audit::log('extension.revoked', 'extension_device', $d['uuid'], [], $by);
    }

    public static function restore(int $deviceId, ?int $by): void
    {
        DB::query('UPDATE chrome_extension_devices SET status = "active", revoked_at = NULL, revoked_by = NULL WHERE id = ?', [$deviceId]);
        Audit::log('extension.restored', 'extension_device', $deviceId, [], $by);
    }

    public static function remove(int $deviceId, ?int $by): void
    {
        self::revoke($deviceId, $by);
        DB::query('UPDATE chrome_extension_devices SET deleted_at = NOW() WHERE id = ?', [$deviceId]);
        Audit::log('extension.removed', 'extension_device', $deviceId, [], $by);
    }

    public static function log(?int $deviceId, ?int $userId, string $level, string $event, ?string $message, ?string $version): void
    {
        DB::insert('chrome_extension_logs', [
            'device_id' => $deviceId, 'user_id' => $userId,
            'level' => in_array($level, ['info', 'warning', 'error'], true) ? $level : 'info',
            'event' => mb_substr((string)preg_replace('/[^a-z0-9_.-]/i', '_', $event), 0, 60) ?: 'event',
            'message' => $message !== null ? mb_substr($message, 0, 500) : null,
            'extension_version' => $version, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Parse an (optional) Google Maps context URL; returns [host, path+query] or nulls. Rejects non-Google hosts. */
    public static function contextUrl(?string $url): array
    {
        if ($url === null || $url === '') {
            return [null, null];
        }
        $p = parse_url($url);
        $host = strtolower((string)($p['host'] ?? ''));
        $isGoogle = (bool)preg_match('/^(www\.|maps\.)?google\.[a-z]{2,3}(\.[a-z]{2})?$/', $host);
        if (($p['scheme'] ?? '') !== 'https' || !$isGoogle || ($host !== 'maps.google.com' && !str_starts_with((string)($p['path'] ?? ''), '/maps') && !preg_match('/^maps\./', $host))) {
            throw HttpException::validation(['context.url' => 'Only Google Maps URLs are accepted as search context.']);
        }
        return [$host, mb_substr(($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : ''), 0, 500)];
    }

    /** Create a job from the extension through the central job engine. */
    public static function createJob(array $in): array
    {
        $cur = self::$current ?? throw new HttpException(401, 'unauthenticated', 'Extension authentication required');
        $ctx = is_array($in['context'] ?? null) ? $in['context'] : [];
        [$host, $path] = self::contextUrl(isset($ctx['url']) ? (string)$ctx['url'] : null);
        $location = mb_substr(trim((string)($in['location'] ?? '')), 0, 200);
        $jobIn = [
            'mode' => ($in['mode'] ?? 'demo') === 'live' ? 'live' : 'demo',
            'category_id' => $in['category_id'] ?? null,
            'keyword' => $in['keyword'] ?? null,
            'business_name' => $in['business_name'] ?? null,
            'city' => $in['city'] ?? null,
            'state' => $in['state'] ?? null,
            'district' => $in['district'] ?? null,
            'country' => $in['country'] ?? null,
            'postal_code' => $in['postal_code'] ?? null,
            'locations' => $location !== '' && empty($in['city']) && empty($in['state']) ? [$location] : [],
            'limit' => $in['limit'] ?? 100,
            'execution_target' => ($in['execution_target'] ?? 'server') === 'agent' ? 'agent' : 'server',
        ];
        if (isset($ctx['latitude'], $ctx['longitude']) && !empty($in['use_coordinates'])) {
            $jobIn += ['latitude' => $ctx['latitude'], 'longitude' => $ctx['longitude'], 'radius_km' => $in['radius_km'] ?? 10];
        }
        $job = JobService::create($jobIn, (int)$cur['user']['id'], (int)$cur['user']['tenant_id'], 'CHROME_EXTENSION');
        $num = static fn($v, $lim) => is_numeric($v) && abs((float)$v) <= $lim ? (float)$v : null;
        DB::insert('chrome_extension_jobs', [
            'job_id' => $job['id'], 'device_id' => $cur['device']['id'], 'user_id' => $cur['user']['id'],
            'context_host' => $host, 'context_path' => $path,
            'search_query' => isset($ctx['query']) ? mb_substr((string)$ctx['query'], 0, 255) : null,
            'search_location' => $location ?: null,
            'latitude' => $num($ctx['latitude'] ?? null, 90), 'longitude' => $num($ctx['longitude'] ?? null, 180), 'zoom' => $num($ctx['zoom'] ?? null, 30),
            'extension_version' => $cur['device']['extension_version'], 'created_at' => date('Y-m-d H:i:s'),
        ]);
        self::log((int)$cur['device']['id'], (int)$cur['user']['id'], 'info', 'job_created', 'Job ' . $job['uuid'], null);
        return self::presentJob(JobService::find((int)$job['id']));
    }

    public static function presentJob(array $j): array
    {
        $loc = DB::scalar('SELECT search_location FROM chrome_extension_jobs WHERE job_id = ?', [$j['id']]);
        return [
            'uuid' => $j['uuid'], 'id' => (int)$j['id'], 'name' => $j['name'], 'status' => $j['status'], 'mode' => $j['mode'],
            'source_type' => $j['source_type'] ?? 'WEB', 'data_type' => $j['provider'] === 'mock' ? 'DEMO' : 'LIVE',
            'category' => $j['category_name'] ?? null, 'keyword' => $j['keyword'], 'location' => $loc ?: $j['location_text'],
            'total' => (int)$j['total_records'], 'processed' => (int)$j['processed_records'], 'failed' => (int)$j['failed_records'],
            'duplicates' => (int)$j['duplicate_records'], 'progress' => (float)$j['progress'], 'error' => $j['error_message'],
            'created_at' => $j['created_at'], 'completed_at' => $j['completed_at'],
            'url' => rtrim((string)\App\Core\Config::get('app.url', ''), '/') . '/jobs/' . $j['uuid'],
        ];
    }

    /** A job visible to the calling installation (created by it). */
    public static function ownJob(string $uuid): array
    {
        $cur = self::$current ?? throw new HttpException(401, 'unauthenticated', 'Extension authentication required');
        $id = DB::scalar('SELECT j.id FROM extraction_jobs j JOIN chrome_extension_jobs x ON x.job_id = j.id WHERE j.uuid = ? AND x.device_id = ? AND j.deleted_at IS NULL', [$uuid, $cur['device']['id']]);
        if (!$id) {
            throw new HttpException(404, 'not_found', 'Job not found');
        }
        return JobService::find((int)$id);
    }

    public static function stats(int $tenantId): array
    {
        $since = date('Y-m-d H:i:s', time() - self::ONLINE_WINDOW);
        return [
            'installed' => (int)DB::scalar('SELECT COUNT(*) FROM chrome_extension_devices WHERE tenant_id = ? AND deleted_at IS NULL', [$tenantId]),
            'active' => (int)DB::scalar('SELECT COUNT(*) FROM chrome_extension_devices WHERE tenant_id = ? AND deleted_at IS NULL AND status = "active" AND last_seen_at >= ?', [$tenantId, $since]),
            'disconnected' => (int)DB::scalar('SELECT COUNT(*) FROM chrome_extension_devices WHERE tenant_id = ? AND deleted_at IS NULL AND status = "active" AND (last_seen_at IS NULL OR last_seen_at < ?)', [$tenantId, $since]),
            'revoked' => (int)DB::scalar('SELECT COUNT(*) FROM chrome_extension_devices WHERE tenant_id = ? AND deleted_at IS NULL AND status = "revoked"', [$tenantId]),
            'users' => (int)DB::scalar('SELECT COUNT(DISTINCT user_id) FROM chrome_extension_devices WHERE tenant_id = ? AND deleted_at IS NULL', [$tenantId]),
            'jobs' => (int)DB::scalar('SELECT COUNT(*) FROM extraction_jobs WHERE tenant_id = ? AND source_type = "CHROME_EXTENSION" AND deleted_at IS NULL', [$tenantId]),
            'records' => (int)DB::scalar('SELECT COUNT(*) FROM business_records WHERE tenant_id = ? AND source_type = "CHROME_EXTENSION" AND deleted_at IS NULL', [$tenantId]),
        ];
    }
}
