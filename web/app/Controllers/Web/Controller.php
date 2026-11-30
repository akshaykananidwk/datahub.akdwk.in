<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\View;
use App\Services\Notifier;

abstract class Controller
{
    protected function render(string $view, array $data = [], string $title = ''): Response
    {
        $data['title'] = $title;
        $data['user'] = Auth::user();
        $data['unread'] = Auth::id() ? Notifier::unreadCount((int)Auth::id()) : 0;
        $data['flashes'] = \App\Core\Session::pullFlash();
        $data['testingMode'] = Settings::get('app.mode', 'testing') === 'testing';
        return Response::html(View::render($view, $data));
    }

    /** Run a form action; on validation/HTTP errors flash the message and return back with input. */
    protected function form(Request $req, callable $fn, string $fallback): Response
    {
        try {
            $res = $fn();
            return $res instanceof Response ? $res : Response::redirect($fallback);
        } catch (HttpException $e) {
            if ($e->status === 403) {
                throw $e;
            }
            $msg = $e->getMessage();
            if (!empty($e->extra['fields'])) {
                $msg = implode(' ', array_map(fn($k, $v) => ucfirst(str_replace('_', ' ', (string)$k)) . ': ' . $v, array_keys($e->extra['fields']), $e->extra['fields']));
            }
            flash('danger', $msg);
            $_SESSION['_old_flash'] = array_diff_key($req->post, array_flip(['password', 'password_confirmation', '_csrf', 'github_token', 'api_key']));
            return Response::back($req, $fallback);
        }
    }

    protected function paginate(int $total, int $page, int $per): array
    {
        $pages = max(1, (int)ceil($total / $per));
        return ['total' => $total, 'page' => min($page, $pages), 'per' => $per, 'pages' => $pages];
    }
}
