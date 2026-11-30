<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;

final class AuthController
{
    public function showLogin(Request $req): Response
    {
        return Response::html(View::render('pages/login', ['flashes' => Session::pullFlash()], 'layouts/blank'));
    }

    public function login(Request $req): Response
    {
        [$user, $err] = Auth::attempt($req->str('email', '', 190), (string)($req->post['password'] ?? ''), $req->ip());
        if (!$user) {
            flash('danger', (string)$err);
            $_SESSION['_old_flash'] = ['email' => $req->str('email', '', 190)];
            return Response::redirect('/login');
        }
        Auth::login($user);
        $to = (string)($_SESSION['_intended'] ?? '/dashboard');
        unset($_SESSION['_intended']);
        if (!str_starts_with($to, '/') || str_starts_with($to, '//') || str_starts_with($to, '/api/')) {
            $to = '/dashboard';
        }
        return Response::redirect($to);
    }

    public function logout(Request $req): Response
    {
        Auth::logout();
        Session::start($req);
        flash('success', 'You have been signed out.');
        return Response::redirect('/login');
    }
}
