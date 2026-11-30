<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Settings;
use App\Core\Uuid;

final class DeviceService
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    public const CODE_TTL = 600;
    public const ACCESS_TTL = 3600;
    public const REFRESH_TTL = 30 * 86400;
    public const COMMANDS = ['restart_worker', 'pause_worker', 'resume_worker', 'disconnect', 'check_update'];

    /** @return array{code:string, expires_at:string} plain code shown once */
    public static function createPairingCode(?int $userId, int $tenantId = 1, string $deviceType = 'desktop'): array
    {
        $deviceType = $deviceType === 'vps' ? 'vps' : 'desktop';
        $raw = '';
        for ($i = 0; $i < 8; $i++) {
            $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $exp = date('Y-m-d H:i:s', time() + self::CODE_TTL);
        DB::insert('device_pairing_codes', ['tenant_id' => $tenantId, 'device_type' => $deviceType, 'code_hash' => Crypto::hash($raw), 'code_hint' => substr($raw, -4), 'created_by' => $userId, 'expires_at' => $exp, 'created_at' => date('Y-m-d H:i:s')]);
        Audit::log('device.pairing_code_created', 'pairing_code', substr($raw, -4), ['type' => $deviceType]);
        return ['code' => substr($raw, 0, 4) . '-' . substr($raw, 4), 'expires_at' => $exp, 'ttl' => self::CODE_TTL, 'device_type' => $deviceType];
    }

    public static function normalizeCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    public static function pair(array $in, string $ip): array
    {
        if (!RateLimiter::hit('pair:' . $ip, 10, 600)) {
            throw new HttpException(429, 'rate_limited', 'Too many pairing attempts. Try again later.', [], ['Retry-After' => (string)RateLimiter::retryAfter(600)]);
        }
        $code = self::normalizeCode((string)($in['pairing_code'] ?? ''));
        if (strlen($code) !== 8) {
            throw new HttpException(422, 'invalid_code', 'Pairing code must be 8 characters.');
        }
        return DB::transaction(function () use ($in, $code, $ip) {
            $pc = DB::one('SELECT * FROM device_pairing_codes WHERE code_hash = ? FOR UPDATE', [Crypto::hash($code)]);
            if (!$pc || $pc['used_at'] !== null) {
                throw new HttpException(401, 'invalid_code', 'Invalid or already used pairing code.');
            }
            if (strtotime((string)$pc['expires_at']) < time()) {
                throw new HttpException(401, 'code_expired', 'This pairing code has expired. Generate a new one.');
            }
            $type = ($pc['device_type'] ?? 'desktop') === 'vps' ? 'vps' : 'desktop';
            $label = $type === 'vps' ? 'VPS Browser' : 'Desktop Agent';
            $name = mb_substr(trim((string)($in['device_name'] ?? '')), 0, 120) ?: mb_substr(trim((string)($in['hostname'] ?? $label)), 0, 120);
            $secret = base64_encode(random_bytes(32));
            $now = date('Y-m-d H:i:s');
            $uuid = Uuid::v4();
            $fp = (string)($in['machine_fingerprint'] ?? '');
            $deviceId = DB::insert('desktop_devices', [
                'uuid' => $uuid, 'tenant_id' => (int)$pc['tenant_id'], 'device_type' => $type, 'name' => $name ?: $label,
                'hostname' => mb_substr((string)($in['hostname'] ?? ''), 0, 120) ?: null, 'os' => mb_substr((string)($in['os'] ?? ''), 0, 160) ?: null,
                'agent_version' => mb_substr((string)($in['agent_version'] ?? ''), 0, 30) ?: null,
                'machine_fingerprint' => preg_match('/^[0-9a-f]{64}$/', $fp) ? $fp : null,
                'status' => 'online', 'worker_status' => 'idle', 'last_heartbeat_at' => $now, 'last_ip' => $ip,
                'signing_secret_enc' => Crypto::encrypt($secret), 'paired_by' => $pc['created_by'], 'paired_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::update('device_pairing_codes', ['used_at' => $now, 'used_by_device_id' => $deviceId], 'id = :id', ['id' => $pc['id']]);
            $tokens = self::issueTokens($deviceId);
            Audit::log('device.paired', 'device', $uuid, ['name' => $name, 'ip' => $ip], $pc['created_by'] ? (int)$pc['created_by'] : null, $deviceId);
            Notifier::send(null, 'success', $label . ' connected: ' . $name, 'A new device was paired successfully.', $type === 'vps' ? '/vps' : '/devices');
            return array_merge(['device_id' => $uuid, 'device_type' => $type], $tokens, [
                'signing_secret' => $secret,
                'heartbeat_interval' => (int)Settings::get('devices.heartbeat_interval', 30),
                'server_time' => time(),
            ]);
        });
    }

    public static function issueTokens(int $deviceId): array
    {
        $access = 'akda_' . Crypto::token(32);
        $refresh = 'akdf_' . Crypto::token(40);
        $now = date('Y-m-d H:i:s');
        $accessExp = time() + self::ACCESS_TTL;
        DB::insert('device_tokens', ['device_id' => $deviceId, 'type' => 'access', 'token_hash' => Crypto::hash($access), 'expires_at' => date('Y-m-d H:i:s', $accessExp), 'created_at' => $now]);
        DB::insert('device_tokens', ['device_id' => $deviceId, 'type' => 'refresh', 'token_hash' => Crypto::hash($refresh), 'expires_at' => date('Y-m-d H:i:s', time() + self::REFRESH_TTL), 'created_at' => $now]);
        return ['access_token' => $access, 'access_expires_at' => gmdate('Y-m-d\TH:i:s\Z', $accessExp), 'refresh_token' => $refresh];
    }

    /** Rotate tokens. Reuse of an already-rotated refresh token revokes everything (theft detection). */
    public static function refresh(array $device, string $refreshToken): array
    {
        $result = DB::transaction(function () use ($device, $refreshToken) {
            $tok = DB::one('SELECT * FROM device_tokens WHERE token_hash = ? AND type = "refresh" FOR UPDATE', [Crypto::hash($refreshToken)]);
            if (!$tok || (int)$tok['device_id'] !== (int)$device['id']) {
                throw new HttpException(401, 'invalid_token', 'Invalid refresh token');
            }
            if ($tok['rotated_at'] !== null || $tok['revoked_at'] !== null) {
                return 'reuse'; // handled after the transaction so the revocation is committed
            }
            if (strtotime((string)$tok['expires_at']) < time()) {
                throw new HttpException(401, 'token_expired', 'Refresh token expired; re-pair required');
            }
            DB::query('UPDATE device_tokens SET rotated_at = NOW() WHERE id = ?', [$tok['id']]);
            DB::query('UPDATE device_tokens SET revoked_at = NOW() WHERE device_id = ? AND type = "access" AND revoked_at IS NULL', [$device['id']]);
            return self::issueTokens((int)$device['id']);
        });
        if ($result === 'reuse') {
            DB::query('UPDATE device_tokens SET revoked_at = NOW() WHERE device_id = ? AND revoked_at IS NULL', [$device['id']]);
            Audit::log('device.refresh_reuse_detected', 'device', $device['uuid'], [], null, (int)$device['id']);
            Notifier::send(null, 'warning', 'Security: refresh token reuse on ' . $device['name'], 'All tokens for this device were revoked. The device must re-pair.', '/devices');
            throw new HttpException(401, 'invalid_token', 'Refresh token reuse detected; all device tokens revoked');
        }
        return $result;
    }

    public static function heartbeat(array $device, array $in): array
    {
        $ws = in_array($in['worker_status'] ?? '', ['idle', 'busy', 'paused', 'error', 'stopped'], true) ? $in['worker_status'] : 'idle';
        $num = static fn($v, float $max) => is_numeric($v) ? max(0, min($max, (float)$v)) : null;
        $jobId = isset($in['current_job_id']) && is_numeric($in['current_job_id']) ? (int)$in['current_job_id'] : null;
        $now = date('Y-m-d H:i:s');
        $wasOffline = $device['status'] !== 'online';
        $isVps = ($device['device_type'] ?? 'desktop') === 'vps';
        DB::update('desktop_devices', [
            'status' => 'online', 'worker_status' => $ws, 'cpu_percent' => $num($in['cpu_percent'] ?? null, 100), 'ram_percent' => $num($in['ram_percent'] ?? null, 100),
            'ram_used_mb' => is_numeric($in['ram_used_mb'] ?? null) ? (int)$in['ram_used_mb'] : null, 'current_job_id' => $jobId,
            'uptime_seconds' => is_numeric($in['uptime_seconds'] ?? null) ? (int)$in['uptime_seconds'] : null,
            'agent_version' => mb_substr((string)($in['agent_version'] ?? $device['agent_version']), 0, 30),
            'last_error' => isset($in['last_error']) && $in['last_error'] !== null ? mb_substr((string)$in['last_error'], 0, 500) : null,
            'last_heartbeat_at' => $now, 'updated_at' => $now,
        ] + ($isVps ? [
            'disk_percent' => $num($in['disk_percent'] ?? null, 100),
            'meta' => json_encode(VpsService::telemetry($in), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'hostname' => mb_substr((string)($in['vps']['hostname'] ?? $device['hostname'] ?? ''), 0, 120) ?: null,
            'os' => mb_substr((string)($in['vps']['os'] ?? $device['os'] ?? ''), 0, 160) ?: null,
        ] : []), 'id = :id', ['id' => $device['id']]);
        DB::insert('device_heartbeats', [
            'device_id' => $device['id'], 'worker_status' => $ws, 'cpu_percent' => $num($in['cpu_percent'] ?? null, 100), 'ram_percent' => $num($in['ram_percent'] ?? null, 100),
            'ram_used_mb' => is_numeric($in['ram_used_mb'] ?? null) ? (int)$in['ram_used_mb'] : null, 'current_job_id' => $jobId, 'agent_version' => mb_substr((string)($in['agent_version'] ?? ''), 0, 30), 'created_at' => $now,
        ]);
        if ($wasOffline) {
            Audit::log('device.reconnected', 'device', $device['uuid'], [], null, (int)$device['id']);
        }
        $cmds = DB::all('SELECT id, type, payload FROM device_commands WHERE device_id = ? AND status = "pending" AND created_at > NOW() - INTERVAL 1 DAY ORDER BY id', [$device['id']]);
        if ($cmds) {
            DB::query('UPDATE device_commands SET status = "sent", sent_at = NOW() WHERE id IN (' . implode(',', array_map(fn($c) => (int)$c['id'], $cmds)) . ')');
        }
        return [
            'server_time' => time(),
            'next_heartbeat_seconds' => (int)Settings::get('devices.heartbeat_interval', 30),
            'device_name' => (string)DB::scalar('SELECT name FROM desktop_devices WHERE id = ?', [$device['id']]),
            'commands' => array_map(fn($c) => ['id' => (int)$c['id'], 'type' => $c['type'], 'payload' => json_decode((string)($c['payload'] ?? '{}'), true) ?: new \stdClass()], $cmds),
        ] + ($isVps ? ['config' => VpsService::config()] : []);
    }

    public static function ackCommand(array $device, int $cmdId, string $status, ?string $message): void
    {
        $n = DB::update('device_commands', ['status' => $status === 'done' ? 'done' : 'failed', 'message' => $message ? mb_substr($message, 0, 500) : null, 'acked_at' => date('Y-m-d H:i:s')], 'id = :id AND device_id = :d', ['id' => $cmdId, 'd' => $device['id']]);
        if ($n === 0) {
            throw new HttpException(404, 'not_found', 'Command not found');
        }
    }

    public static function queueCommand(int $deviceId, string $type, array $payload, ?int $userId): int
    {
        $dev = DB::one('SELECT uuid, status, device_type FROM desktop_devices WHERE id = ? AND deleted_at IS NULL', [$deviceId]);
        if (!$dev || $dev['status'] === 'revoked') {
            throw new HttpException(409, 'device_unavailable', 'Device is revoked or removed');
        }
        // strict per-type allowlist: commands are operation names, never shell
        if (!in_array($type, $dev['device_type'] === 'vps' ? VpsService::COMMANDS : self::COMMANDS, true)) {
            throw new HttpException(422, 'invalid_command', 'Unsupported command');
        }
        $id = DB::insert('device_commands', ['device_id' => $deviceId, 'type' => $type, 'payload' => json_encode($payload ?: new \stdClass()), 'status' => 'pending', 'created_by' => $userId, 'created_at' => date('Y-m-d H:i:s')]);
        Audit::log('device.command', 'device', $dev['uuid'], ['type' => $type]);
        return $id;
    }

    public static function revoke(int $deviceId): void
    {
        $dev = DB::one('SELECT * FROM desktop_devices WHERE id = ?', [$deviceId]);
        if (!$dev) {
            throw new HttpException(404, 'not_found', 'Device not found');
        }
        DB::transaction(function () use ($deviceId) {
            DB::query('UPDATE desktop_devices SET status = "revoked", revoked_at = NOW(), worker_status = NULL, updated_at = NOW() WHERE id = ?', [$deviceId]);
            DB::query('UPDATE device_tokens SET revoked_at = NOW() WHERE device_id = ? AND revoked_at IS NULL', [$deviceId]);
            // free any job held by the device
            $jobs = DB::column('SELECT id FROM extraction_jobs WHERE claimed_by_device_id = ? AND status IN ("running","queued","paused")', [$deviceId]);
            foreach ($jobs as $jid) {
                DB::query('UPDATE extraction_jobs SET claimed_by_device_id = NULL, claimed_at = NULL, assigned_device_id = IF(assigned_device_id = ?, NULL, assigned_device_id) WHERE id = ?', [$deviceId, $jid]);
                DB::query('UPDATE extraction_job_items SET status = "pending", batch_id = NULL WHERE job_id = ? AND status = "leased"', [$jid]);
                JobService::log((int)$jid, 'warning', 'Device revoked; job returned to queue');
            }
            VpsService::onRevoke($deviceId);
        });
        Audit::log('device.revoked', 'device', $dev['uuid']);
    }

    public static function remove(int $deviceId): void
    {
        self::revoke($deviceId);
        DB::query('UPDATE desktop_devices SET deleted_at = NOW() WHERE id = ?', [$deviceId]);
        Audit::log('device.removed', 'device', $deviceId);
    }

    public static function rename(int $deviceId, string $name): void
    {
        $name = mb_substr(trim($name), 0, 120);
        if ($name === '') {
            throw HttpException::validation(['name' => 'Name is required']);
        }
        DB::update('desktop_devices', ['name' => $name, 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $deviceId]);
        Audit::log('device.renamed', 'device', $deviceId, ['name' => $name]);
    }

    /** Mark devices offline when heartbeats stop. */
    public static function sweep(): int
    {
        $after = (int)Settings::get('devices.offline_after', 90);
        return DB::query('UPDATE desktop_devices SET status = "offline", worker_status = NULL WHERE status = "online" AND (last_heartbeat_at IS NULL OR last_heartbeat_at < NOW() - INTERVAL ? SECOND)', [$after])->rowCount();
    }

    public static function present(array $d): array
    {
        unset($d['signing_secret_enc'], $d['machine_fingerprint']);
        return $d;
    }
}
