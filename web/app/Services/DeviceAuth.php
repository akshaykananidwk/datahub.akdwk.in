<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;

/**
 * Desktop agent request authentication (docs/AGENT_PROTOCOL.md §3):
 * bearer access token + HMAC-SHA256 request signature + timestamp window + nonce replay protection.
 */
final class DeviceAuth
{
    public const API_PREFIX = '/api/v1';
    public const SKEW = 300;

    public static function stringToSign(string $method, string $path, string $ts, string $nonce, string $body): string
    {
        return strtoupper($method) . "\n" . $path . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body);
    }

    public static function sign(string $secretB64, string $method, string $path, string $ts, string $nonce, string $body): string
    {
        return hash_hmac('sha256', self::stringToSign($method, $path, $ts, $nonce, $body), (string)base64_decode($secretB64, true));
    }

    /** Verify signature/timestamp/nonce. When $requireBearer, also verify the access token. */
    public static function authenticate(Request $req, bool $requireBearer = true): array
    {
        $deviceUuid = (string)$req->header('X-Device-Id');
        $ts = (string)$req->header('X-Timestamp');
        $nonce = strtolower((string)$req->header('X-Nonce'));
        $sig = strtolower((string)$req->header('X-Signature'));
        if ($deviceUuid === '' || $ts === '' || $nonce === '' || $sig === '') {
            throw new HttpException(401, 'missing_signature', 'Signed request headers are required');
        }
        if (!preg_match('/^[0-9a-f]{32}$/', $nonce) || !ctype_digit($ts) || !preg_match('/^[0-9a-f]{64}$/', $sig)) {
            throw new HttpException(401, 'invalid_signature', 'Malformed signature headers');
        }
        $device = DB::one('SELECT * FROM desktop_devices WHERE uuid = ? AND deleted_at IS NULL', [$deviceUuid]);
        if (!$device) {
            throw new HttpException(401, 'unknown_device', 'Unknown device');
        }
        if ($device['status'] === 'revoked') {
            throw new HttpException(403, 'device_revoked', 'This device has been revoked. Pair again to reconnect.');
        }
        if (abs(time() - (int)$ts) > self::SKEW) {
            throw new HttpException(401, 'clock_skew', 'Request timestamp outside the allowed window', ['server_time' => time()]);
        }
        $path = substr($req->pathWithQuery(), strlen(self::API_PREFIX)) ?: '/';
        $secret = (string)Crypto::decrypt((string)$device['signing_secret_enc']);
        $expected = self::sign($secret, $req->method, $path, $ts, $nonce, $req->raw());
        if (!hash_equals($expected, $sig)) {
            throw new HttpException(401, 'invalid_signature', 'Request signature verification failed');
        }
        try {
            DB::insert('device_nonces', ['device_id' => $device['id'], 'nonce' => $nonce, 'created_at' => date('Y-m-d H:i:s')]);
        } catch (\PDOException) {
            throw new HttpException(401, 'replay_detected', 'Nonce already used');
        }
        if ($requireBearer) {
            $authz = (string)$req->header('Authorization');
            if (!str_starts_with($authz, 'Bearer ')) {
                throw new HttpException(401, 'invalid_token', 'Access token required');
            }
            $tok = DB::one('SELECT * FROM device_tokens WHERE token_hash = ? AND type = "access"', [Crypto::hash(substr($authz, 7))]);
            if (!$tok || (int)$tok['device_id'] !== (int)$device['id'] || $tok['revoked_at'] !== null) {
                throw new HttpException(401, 'invalid_token', 'Invalid access token');
            }
            if (strtotime((string)$tok['expires_at']) < time()) {
                throw new HttpException(401, 'token_expired', 'Access token expired; refresh required');
            }
            DB::query('UPDATE device_tokens SET last_used_at = NOW() WHERE id = ?', [$tok['id']]);
        }
        DB::query('UPDATE desktop_devices SET last_ip = ? WHERE id = ?', [$req->ip(), $device['id']]);
        return $device;
    }
}
