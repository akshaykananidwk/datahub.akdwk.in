<?php
declare(strict_types=1);

/**
 * AK DataHub bootstrap: autoloader, config, error handling.
 */

define('AKDH_ROOT', dirname(__DIR__));
define('AKDH_START', microtime(true));

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $file = AKDH_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require AKDH_ROOT . '/app/helpers.php';

App\Core\Config::load();

date_default_timezone_set(App\Core\Config::get('app.timezone', 'Asia/Kolkata'));
mb_internal_encoding('UTF-8');

App\Core\ErrorHandler::register();
