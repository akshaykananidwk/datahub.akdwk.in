<?php
declare(strict_types=1);

namespace App\Core;

final class Audit
{
    private static array $redact = ['password', 'token', 'secret', 'api_key', 'github_token', 'pass', 'refresh_token', 'access_token', 'signing_secret'];

    public static function log(string $action, ?string $entityType = null, int|string|null $entityId = null, array $details = [], ?int $userId = null, ?int $deviceId = null): void
    {
        try {
            DB::insert('audit_logs', [
                'tenant_id' => Auth::user()['tenant_id'] ?? 1,
                'user_id' => $userId ?? Auth::id(),
                'device_id' => $deviceId,
                'action' => mb_substr($action, 0, 100),
                'entity_type' => $entityType,
                'entity_id' => $entityId !== null ? (string)$entityId : null,
                'ip' => client_ip(),
                'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'cli'), 0, 255),
                'details' => $details ? json_encode(self::scrub($details), JSON_UNESCAPED_UNICODE) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Logger::error('audit write failed', ['e' => $e->getMessage()]);
        }
    }

    public static function scrub(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::scrub($v);
            } elseif (is_string($k)) {
                foreach (self::$redact as $r) {
                    if (stripos($k, $r) !== false) {
                        $data[$k] = '[redacted]';
                        break;
                    }
                }
            }
        }
        return $data;
    }
}
