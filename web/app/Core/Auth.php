<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Authentication & RBAC. Web uses PHP sessions; API clients use bearer tokens
 * issued by /api/v1/auth/login (stored hashed in api_tokens).
 */
final class Auth
{
    private static ?array $user = null;
    private static ?array $perms = null;

    public const MAX_FAILED = 5;
    public const LOCK_MINUTES = 15;

    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        $id = (int)($_SESSION['user_id'] ?? 0);
        if ($id > 0) {
            $u = DB::one('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL AND status = "active"', [$id]);
            if ($u && hash_equals((string)($_SESSION['pw_fp'] ?? ''), self::passwordFingerprint($u))) {
                self::$user = $u;
            } else {
                unset($_SESSION['user_id']);
            }
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        return isset(self::user()['id']) ? (int)self::user()['id'] : null;
    }

    public static function tenantId(): int
    {
        return (int)(self::user()['tenant_id'] ?? 1);
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function setUser(?array $user): void
    {
        self::$user = $user;
        self::$perms = null;
    }

    /** Changing the password invalidates other sessions. */
    private static function passwordFingerprint(array $u): string
    {
        return substr(hash('sha256', (string)$u['password_hash']), 0, 16);
    }

    /**
     * Attempt login. Returns [user|null, errorMessage|null].
     */
    public static function attempt(string $email, string $password, string $ip): array
    {
        $email = mb_strtolower(trim($email));
        if (!RateLimiter::hit('login_ip:' . $ip, 20, 900)) {
            return [null, 'Too many login attempts. Please wait a few minutes and try again.'];
        }
        $u = DB::one('SELECT * FROM users WHERE email = ? AND deleted_at IS NULL', [$email]);
        if (!$u) {
            password_verify($password, '$2y$10$dvScrCoF6Peh8uMFNkiEFeq1de30/MrXjjdvmUjaLqln7npgqCsUy'); // timing equalisation
            Audit::log('auth.login_failed', 'user', null, ['email' => $email]);
            return [null, 'Invalid email or password.'];
        }
        if ($u['locked_until'] && strtotime((string)$u['locked_until']) > time()) {
            return [null, 'Account temporarily locked due to repeated failed logins. Try again later.'];
        }
        if ($u['status'] !== 'active') {
            return [null, 'This account is disabled.'];
        }
        if (!password_verify($password, (string)$u['password_hash'])) {
            $failed = (int)$u['failed_logins'] + 1;
            $lock = $failed >= self::MAX_FAILED ? date('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60) : null;
            DB::update('users', ['failed_logins' => $lock ? 0 : $failed, 'locked_until' => $lock], 'id = :id', ['id' => $u['id']]);
            Audit::log('auth.login_failed', 'user', (int)$u['id'], ['locked' => (bool)$lock], (int)$u['id']);
            return [null, $lock ? 'Account locked for ' . self::LOCK_MINUTES . ' minutes after repeated failed logins.' : 'Invalid email or password.'];
        }
        if (password_needs_rehash((string)$u['password_hash'], PASSWORD_DEFAULT)) {
            $u['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            DB::update('users', ['password_hash' => $u['password_hash']], 'id = :id', ['id' => $u['id']]);
        }
        DB::update('users', ['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => now(), 'last_login_ip' => $ip], 'id = :id', ['id' => $u['id']]);
        return [$u, null];
    }

    public static function login(array $u): void
    {
        Session::regenerate();
        $_SESSION['user_id'] = (int)$u['id'];
        $_SESSION['pw_fp'] = self::passwordFingerprint($u);
        unset($_SESSION['_csrf']);
        self::setUser($u);
        Audit::log('auth.login', 'user', (int)$u['id']);
    }

    public static function logout(): void
    {
        if (self::id()) {
            Audit::log('auth.logout', 'user', self::id());
        }
        self::setUser(null);
        Session::destroy();
    }

    public static function permissions(): array
    {
        if (self::$perms !== null) {
            return self::$perms;
        }
        $uid = self::id();
        if (!$uid) {
            return self::$perms = [];
        }
        $rows = DB::column(
            'SELECT DISTINCT p.slug FROM permissions p
             JOIN role_permissions rp ON rp.permission_id = p.id
             JOIN user_roles ur ON ur.role_id = rp.role_id
             WHERE ur.user_id = ?',
            [$uid]
        );
        $isSuper = (bool)DB::scalar('SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug = "super_admin"', [$uid]);
        if ($isSuper) {
            $rows = DB::column('SELECT slug FROM permissions');
        }
        return self::$perms = array_fill_keys($rows, true);
    }

    public static function can(string $permission): bool
    {
        return isset(self::permissions()[$permission]);
    }

    public static function roles(?int $uid = null): array
    {
        $uid ??= self::id();
        return DB::column('SELECT r.slug FROM roles r JOIN user_roles ur ON ur.role_id = r.id WHERE ur.user_id = ?', [(int)$uid]);
    }

    // ---------- API bearer tokens for users ----------

    public static function issueApiTokens(int $userId): array
    {
        $access = 'akdu_' . Crypto::token(32);
        $refresh = 'akdr_' . Crypto::token(40);
        $accessExp = time() + 3600;
        DB::insert('api_tokens', ['user_id' => $userId, 'type' => 'access', 'token_hash' => Crypto::hash($access), 'expires_at' => date('Y-m-d H:i:s', $accessExp), 'created_at' => now()]);
        DB::insert('api_tokens', ['user_id' => $userId, 'type' => 'refresh', 'token_hash' => Crypto::hash($refresh), 'expires_at' => date('Y-m-d H:i:s', time() + 30 * 86400), 'created_at' => now()]);
        return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => 3600, 'refresh_token' => $refresh];
    }

    public static function userFromBearer(string $token): ?array
    {
        $row = DB::one('SELECT t.*, u.status FROM api_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND t.type = "access" AND t.revoked_at IS NULL AND u.deleted_at IS NULL', [Crypto::hash($token)]);
        if (!$row || strtotime((string)$row['expires_at']) < time() || $row['status'] !== 'active') {
            return null;
        }
        DB::query('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?', [$row['id']]);
        return DB::one('SELECT * FROM users WHERE id = ?', [$row['user_id']]);
    }
}
