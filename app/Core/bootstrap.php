<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__, 2));
require_once __DIR__ . '/Autoloader.php';
require_once __DIR__ . '/ErrorHandler.php';
require_once '/home/hmasnavi/my.hmasnavi.ir/private/database.php';
require_once __DIR__ . '/Config.php';
Config::load();

date_default_timezone_set(Config::get('timezone', 'Asia/Tehran'));

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_secure' => true,
        'cookie_samesite' => 'Lax',
        'use_strict_mode' => true,
    ]);
}

$classes = [
    'Session',
    'Csrf',
    'Validator',
    'Security',
    'Database',
    'Permission',
    'Auth',
    'Access',
    'RoleManager',
    'Middleware',
    'Logger',
    'Transaction',
    'Response',
    'Router',
    'Request',
    'View',
    'FileManager',
    'PasswordPolicy',
    'RateLimiter',
];

foreach ($classes as $class) {
    require_once __DIR__ . '/' . $class . '.php';
}
