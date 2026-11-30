<?php
declare(strict_types=1);

/**
 * AK DataHub front controller.
 */

// Built-in dev server: serve static files directly.
if (PHP_SAPI === 'cli-server') {
    $f = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($f !== __DIR__ . '/' && is_file($f) && !str_ends_with($f, '.php')) {
        return false;
    }
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Config;
use App\Core\ErrorHandler;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Core\View;

$req = Request::capture();
try {
    // Installer: available only until installation is locked.
    if (str_starts_with($req->path, '/install')) {
        Session::start($req);
        $res = (new App\Controllers\Web\InstallController())->handle($req);
        $res->send();
        exit;
    }
    if (!Config::installed()) {
        Response::redirect('/install')->send();
        exit;
    }
    if (Config::get('security.force_https') && !$req->isSecure() && PHP_SAPI !== 'cli-server') {
        Response::redirect('https://' . ($req->server['HTTP_HOST'] ?? '') . ($req->server['REQUEST_URI'] ?? '/'), 301)->send();
        exit;
    }
    $isApi = str_starts_with($req->path, '/api/');
    $isDeviceApi = (bool)preg_match('#^/api/v1/(agent/.*|extension/.*|vps/.*|devices/(pair|refresh|heartbeat|status|commands/\d+/ack))$#', $req->path);
    if (!$isDeviceApi && !(str_starts_with($req->path, '/api/') && str_starts_with((string)$req->header('Authorization'), 'Bearer '))) {
        Session::start($req);
        $_SESSION['_old'] = $_SESSION['_old_flash'] ?? [];
        unset($_SESSION['_old_flash']);
    }

    // Maintenance mode (during updates): only logged-in admins may use the web UI.
    if (is_file(AKDH_ROOT . '/storage/maintenance.flag') && !in_array($req->path, ['/login', '/health'], true)) {
        if (!Auth::check() || !Auth::can('updates.manage')) {
            $res = $isApi
                ? Response::error('maintenance', 'AK DataHub is being updated. Please retry shortly.', 503, [], ['Retry-After' => '60'])
                : Response::html(View::render('errors/maintenance', [], 'layouts/blank'), 503);
            $res->headers['Retry-After'] = '60';
            $res->send();
            exit;
        }
    }

    // Code newer than the database (e.g. files uploaded manually): admins are sent to the
    // Update Manager to apply migrations; everyone else sees the maintenance page.
    if (!in_array($req->path, ['/login', '/logout', '/health', '/updates', '/updates/migrate', '/privacy'], true) && App\Services\Migrator::hasPendingCached()) {
        if (!$isApi && Auth::check() && Auth::can('updates.manage')) {
            flash('warning', 'A database update is required before AK DataHub can be used. Review it below and click "Run database migrations".');
            Response::redirect('/updates')->send();
            exit;
        }
        $res = $isApi
            ? Response::error('maintenance', 'AK DataHub is being updated. Please retry shortly.', 503, [], ['Retry-After' => '60'])
            : Response::html(View::render('errors/maintenance', [], 'layouts/blank'), 503);
        $res->send();
        exit;
    }

    $router = new Router();
    (require AKDH_ROOT . '/app/routes.php')($router);
    $res = $router->dispatch($req);
} catch (Throwable $e) {
    $res = ErrorHandler::render($e, $req);
}
$res->send();
