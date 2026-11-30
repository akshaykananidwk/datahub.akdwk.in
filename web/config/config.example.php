<?php
/**
 * Example only. The browser installer (/install) or `php bin/install.php` generates
 * config/config.php automatically — no manual editing is required.
 * config/config.php is a PROTECTED file: it is git-ignored, excluded from releases
 * and never overwritten by the updater.
 */
return [
    'app' => ['name' => 'AK DataHub', 'url' => 'https://datahub.akdwk.in', 'base_path' => '', 'env' => 'production', 'debug' => false, 'timezone' => 'Asia/Kolkata', 'key' => 'base64:GENERATED_BY_INSTALLER'],
    'db' => ['host' => 'localhost', 'port' => 3306, 'name' => 'akdatahub', 'user' => 'akdatahub', 'pass' => 'CHANGE_ME', 'socket' => ''],
    'security' => ['session_lifetime' => 7200, 'force_https' => true],
];
