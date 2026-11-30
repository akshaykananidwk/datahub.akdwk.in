<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

final class AuthApi
{
    public function login(Request $req): Response
    {
        $in = $req->json();
        [$user, $err] = Auth::attempt((string)($in['email'] ?? ''), (string)($in['password'] ?? ''), $req->ip());
        if (!$user) {
            throw new HttpException(401, 'invalid_credentials', (string)$err);
        }
        Auth::setUser($user);
        Audit::log('auth.api_login', 'user', (int)$user['id']);
        return Response::ok(Auth::issueApiTokens((int)$user['id']) + ['user' => ['uuid' => $user['uuid'], 'name' => $user['name'], 'email' => $user['email']]]);
    }

    public function refresh(Request $req): Response
    {
        $rt = (string)($req->json()['refresh_token'] ?? '');
        $row = DB::one('SELECT * FROM api_tokens WHERE token_hash = ? AND type = "refresh"', [Crypto::hash($rt)]);
        if (!$row || $row['revoked_at'] !== null || strtotime((string)$row['expires_at']) < time()) {
            if ($row && $row['revoked_at'] !== null) {
                DB::query('UPDATE api_tokens SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [$row['user_id']]); // reuse → revoke all
            }
            throw new HttpException(401, 'invalid_token', 'Invalid or expired refresh token');
        }
        DB::query('UPDATE api_tokens SET revoked_at = NOW() WHERE id = ?', [$row['id']]);
        return Response::ok(Auth::issueApiTokens((int)$row['user_id']));
    }

    public function logout(Request $req): Response
    {
        $authz = (string)$req->header('Authorization');
        if (str_starts_with($authz, 'Bearer ')) {
            DB::query('UPDATE api_tokens SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [Auth::id()]);
        }
        Audit::log('auth.api_logout', 'user', Auth::id());
        return Response::ok(['logged_out' => true]);
    }

    public function me(Request $req): Response
    {
        $u = Auth::user();
        return Response::ok(['uuid' => $u['uuid'], 'name' => $u['name'], 'email' => $u['email'], 'roles' => Auth::roles(), 'permissions' => array_keys(Auth::permissions())]);
    }
}
