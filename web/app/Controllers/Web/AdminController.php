<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Uuid;
use App\Core\Validator;
use App\Services\Notifier;
use App\Services\Seeder;

final class AdminController extends Controller
{
    public const PASSWORD_RULE = 'min:10|max:200';

    public static function assertStrongPassword(string $pw): void
    {
        if (strlen($pw) < 10 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
            throw HttpException::validation(['password' => 'Use at least 10 characters including letters and numbers.']);
        }
    }

    // ---------------- users ----------------
    public function users(Request $req): Response
    {
        $users = DB::all('SELECT u.*, GROUP_CONCAT(r.name ORDER BY r.name SEPARATOR ", ") role_names, GROUP_CONCAT(r.id) role_ids FROM users u LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id WHERE u.tenant_id = ? AND u.deleted_at IS NULL GROUP BY u.id ORDER BY u.name', [Auth::tenantId()]);
        $edit = $req->str('edit') !== '' ? DB::one('SELECT u.*, (SELECT GROUP_CONCAT(role_id) FROM user_roles WHERE user_id = u.id) role_ids FROM users u WHERE uuid = ? AND tenant_id = ? AND deleted_at IS NULL', [$req->str('edit'), Auth::tenantId()]) : null;
        return $this->render('pages/users', ['users' => $users, 'roles' => DB::all('SELECT * FROM roles ORDER BY id'), 'edit' => $edit], 'User Management');
    }

    public function saveUser(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $d = Validator::validate($req->post, ['name' => 'required|max:120', 'email' => 'required|email|max:190', 'password' => 'max:200', 'status' => 'required|in:active,disabled', 'uuid' => 'uuid']);
            $roleIds = array_map('intval', (array)($req->post['roles'] ?? []));
            if (!$roleIds) {
                throw HttpException::validation(['roles' => 'Assign at least one role.']);
            }
            $email = mb_strtolower($d['email']);
            $existing = DB::one('SELECT id, uuid FROM users WHERE email = ?', [$email]);
            $superRole = (int)DB::scalar('SELECT id FROM roles WHERE slug = "super_admin"');
            if (in_array($superRole, $roleIds, true) && !in_array('super_admin', Auth::roles(), true)) {
                throw new HttpException(403, 'forbidden', 'Only a Super Admin can grant the Super Admin role.');
            }
            DB::transaction(function () use ($d, $email, $existing, $roleIds, $superRole) {
                if ($d['uuid']) {
                    $u = DB::one('SELECT * FROM users WHERE uuid = ? AND tenant_id = ? AND deleted_at IS NULL', [$d['uuid'], Auth::tenantId()]);
                    if (!$u) {
                        throw new HttpException(404, 'not_found', 'User not found');
                    }
                    if ($existing && (int)$existing['id'] !== (int)$u['id']) {
                        throw HttpException::validation(['email' => 'Email already in use.']);
                    }
                    if ((int)$u['id'] === Auth::id() && ($d['status'] !== 'active' || !in_array($superRole, $roleIds, true) && in_array('super_admin', Auth::roles(), true))) {
                        throw HttpException::validation(['status' => 'You cannot disable yourself or remove your own Super Admin role.']);
                    }
                    $upd = ['name' => $d['name'], 'email' => $email, 'status' => $d['status'], 'updated_at' => now()];
                    if ($d['password']) {
                        self::assertStrongPassword($d['password']);
                        $upd['password_hash'] = password_hash($d['password'], PASSWORD_DEFAULT);
                    }
                    DB::update('users', $upd, 'id = :id', ['id' => $u['id']]);
                    $uid = (int)$u['id'];
                    $uuid = $u['uuid'];
                } else {
                    if ($existing) {
                        throw HttpException::validation(['email' => 'Email already in use.']);
                    }
                    self::assertStrongPassword((string)$d['password']);
                    $uuid = Uuid::v4();
                    $uid = DB::insert('users', ['uuid' => $uuid, 'tenant_id' => Auth::tenantId(), 'name' => $d['name'], 'email' => $email, 'password_hash' => password_hash((string)$d['password'], PASSWORD_DEFAULT), 'status' => $d['status'], 'created_at' => now(), 'updated_at' => now()]);
                }
                DB::query('DELETE FROM user_roles WHERE user_id = ?', [$uid]);
                foreach ($roleIds as $rid) {
                    DB::query('INSERT IGNORE INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE id = ?', [$uid, $rid]);
                }
                if ($d['status'] !== 'active' || $d['password']) {
                    DB::query('UPDATE api_tokens SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [$uid]);
                }
                Audit::log($d['uuid'] ? 'user.updated' : 'user.created', 'user', $uuid, ['roles' => $roleIds]);
            });
            flash('success', 'User saved.');
            return Response::redirect('/users');
        }, '/users');
    }

    public function deleteUser(Request $req, string $uuid): Response
    {
        return $this->form($req, function () use ($uuid) {
            $u = DB::one('SELECT * FROM users WHERE uuid = ? AND tenant_id = ? AND deleted_at IS NULL', [$uuid, Auth::tenantId()]);
            if (!$u) {
                throw new HttpException(404, 'not_found', 'User not found');
            }
            if ((int)$u['id'] === Auth::id()) {
                throw new HttpException(422, 'self', 'You cannot delete your own account.');
            }
            DB::update('users', ['deleted_at' => now(), 'status' => 'disabled', 'email' => 'deleted+' . $u['id'] . '+' . $u['email']], 'id = :id', ['id' => $u['id']]);
            DB::query('UPDATE api_tokens SET revoked_at = NOW() WHERE user_id = ?', [$u['id']]);
            Audit::log('user.deleted', 'user', $uuid);
            flash('success', 'User deleted.');
        }, '/users');
    }

    // ---------------- roles ----------------
    public function roles(Request $req): Response
    {
        $roles = DB::all('SELECT r.*, (SELECT COUNT(*) FROM user_roles ur WHERE ur.role_id = r.id) users FROM roles r ORDER BY r.id');
        $perms = DB::all('SELECT * FROM permissions ORDER BY group_name, id');
        $matrix = [];
        foreach (DB::all('SELECT role_id, permission_id FROM role_permissions') as $rp) {
            $matrix[$rp['role_id']][$rp['permission_id']] = true;
        }
        return $this->render('pages/roles', ['roles' => $roles, 'perms' => $perms, 'matrix' => $matrix], 'Roles & Permissions');
    }

    public function saveRole(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            if ($req->str('action') === 'create') {
                $d = Validator::validate($req->post, ['name' => 'required|max:100', 'description' => 'max:255']);
                $slug = str_replace('-', '_', Seeder::slug($d['name']));
                if (DB::scalar('SELECT id FROM roles WHERE slug = ?', [$slug])) {
                    throw HttpException::validation(['name' => 'Role exists']);
                }
                DB::insert('roles', ['slug' => $slug, 'name' => $d['name'], 'description' => $d['description'], 'is_system' => 0, 'created_at' => now()]);
                Audit::log('role.created', 'role', $slug);
                flash('success', 'Role created.');
                return null;
            }
            $matrix = (array)($req->post['perm'] ?? []);
            DB::transaction(function () use ($matrix) {
                foreach (DB::all('SELECT id, slug FROM roles') as $role) {
                    if ($role['slug'] === 'super_admin') {
                        continue; // always has everything
                    }
                    DB::query('DELETE FROM role_permissions WHERE role_id = ?', [$role['id']]);
                    foreach (array_keys((array)($matrix[$role['id']] ?? [])) as $pid) {
                        DB::query('INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE id = ?', [$role['id'], (int)$pid]);
                    }
                }
            });
            Audit::log('roles.permissions_saved', 'role');
            flash('success', 'Permissions saved.');
        }, '/roles');
    }

    public function deleteRole(Request $req, string $id): Response
    {
        return $this->form($req, function () use ($id) {
            $r = DB::one('SELECT * FROM roles WHERE id = ?', [(int)$id]);
            if (!$r || $r['is_system']) {
                throw new HttpException(422, 'system_role', 'System roles cannot be deleted.');
            }
            DB::query('DELETE FROM roles WHERE id = ?', [(int)$id]);
            Audit::log('role.deleted', 'role', $r['slug']);
            flash('success', 'Role deleted.');
        }, '/roles');
    }

    // ---------------- notifications ----------------
    public function notifications(Request $req): Response
    {
        $page = max(1, $req->int('page', 1));
        return $this->render('pages/notifications', ['rows' => Notifier::forUser((int)Auth::id(), 50, ($page - 1) * 50), 'page' => $page], 'Notifications');
    }

    public function markRead(Request $req): Response
    {
        Notifier::markRead((int)Auth::id(), $req->int('id') ?: null);
        return $req->wantsJson() ? Response::ok(['unread' => Notifier::unreadCount((int)Auth::id())]) : Response::back($req, '/notifications');
    }

    // ---------------- profile ----------------
    public function profile(Request $req): Response
    {
        return $this->render('pages/profile', ['roles' => Auth::roles()], 'My Profile');
    }

    public function saveProfile(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $u = Auth::user();
            $d = Validator::validate($req->post, ['name' => 'required|max:120', 'theme' => 'in:light,dark,auto', 'current_password' => 'max:200', 'password' => 'max:200']);
            $upd = ['name' => $d['name'], 'theme' => $d['theme'] ?? 'auto', 'updated_at' => now()];
            if ($d['password']) {
                if (!password_verify((string)$d['current_password'], (string)$u['password_hash'])) {
                    throw HttpException::validation(['current_password' => 'Current password is incorrect.']);
                }
                if ($d['password'] !== ($req->post['password_confirmation'] ?? '')) {
                    throw HttpException::validation(['password' => 'Passwords do not match.']);
                }
                self::assertStrongPassword($d['password']);
                $upd['password_hash'] = password_hash($d['password'], PASSWORD_DEFAULT);
            }
            DB::update('users', $upd, 'id = :id', ['id' => $u['id']]);
            if (isset($upd['password_hash'])) {
                DB::query('UPDATE api_tokens SET revoked_at = NOW() WHERE user_id = ?', [$u['id']]);
                Auth::login(DB::one('SELECT * FROM users WHERE id = ?', [$u['id']]));
                Audit::log('user.password_changed', 'user', $u['uuid']);
            }
            flash('success', 'Profile updated.');
        }, '/profile');
    }

    // ---------------- documentation ----------------
    public const DOCS = [
        'index' => 'Overview', 'user-guide' => 'User Guide', 'api' => 'REST API', 'agent-protocol' => 'Desktop Agent Protocol',
        'security' => 'Security', 'deployment' => 'Deployment', 'backup' => 'Backup & Restore', 'updates' => 'Auto Update',
        'chrome-extension' => 'Chrome Extension', 'extension-api' => 'Extension API', 'vps-browser' => 'VPS Remote Browser',
    ];

    public function docs(Request $req, string $page = 'index'): Response
    {
        if (!isset(self::DOCS[$page])) {
            throw new HttpException(404, 'not_found', 'Document not found');
        }
        $file = AKDH_ROOT . '/docs/' . $page . '.md';
        $md = is_file($file) ? (string)file_get_contents($file) : '# ' . self::DOCS[$page] . "\n\nDocument not found.";
        return $this->render('pages/docs', ['pages' => self::DOCS, 'page' => $page, 'html' => \App\Services\Markdown::render($md)], 'Documentation');
    }
}
