<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;

final class PublicController
{
    public function landing(Request $req): Response
    {
        $stats = [
            'categories' => (int)DB::scalar('SELECT COUNT(*) FROM categories WHERE deleted_at IS NULL'),
            'locations' => (int)DB::scalar('SELECT COUNT(*) FROM locations WHERE deleted_at IS NULL'),
        ];
        return Response::html(View::render('pages/landing', ['stats' => $stats, 'loggedIn' => Auth::check()], 'layouts/blank'));
    }

    /** Public privacy policy (also the Chrome Web Store privacy-policy URL). */
    public function privacy(Request $req): Response
    {
        return Response::html(View::render('pages/privacy', ['title' => 'Privacy Policy'], 'layouts/blank'));
    }

    /** Liveness/readiness probe — reveals no internals. */
    public function health(Request $req): Response
    {
        try {
            $db = (int)DB::scalar('SELECT 1') === 1;
        } catch (\Throwable) {
            $db = false;
        }
        $ok = $db && is_writable(storage_path());
        return Response::json(['status' => $ok ? 'ok' : 'degraded', 'version' => app_version(), 'maintenance' => is_file(storage_path('maintenance.flag')), 'time' => date('c')], $ok ? 200 : 503);
    }
}
