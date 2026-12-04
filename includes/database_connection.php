<?php
declare(strict_types=1);

/**
 * Shared PDO bootstrap for legacy pages and the Core runtime.
 * Credentials are supplied only by the deployment-local config.local.php.
 */

$applicationRoot = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__);
$localConfigFile = getenv('APP_CONFIG_FILE') ?: ($applicationRoot . '/config.local.php');

if (!is_file($localConfigFile) || !is_readable($localConfigFile)) {
    error_log('Application database configuration is missing or unreadable.');
    http_response_code(500);
    exit('تنظیمات اتصال سامانه انجام نشده است.');
}

require_once $localConfigFile;

$requiredConstants = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'];
foreach ($requiredConstants as $constantName) {
    if (!defined($constantName)) {
        error_log('Application database configuration is incomplete.');
        http_response_code(500);
        exit('تنظیمات اتصال سامانه ناقص است.');
    }
}

if (!defined('DB_CHARSET')) {
    define('DB_CHARSET', 'utf8mb4');
}

if (!isset($GLOBALS['pdo']) || !$GLOBALS['pdo'] instanceof PDO) {
    try {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $GLOBALS['pdo'] = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => false,
        ]);
    } catch (Throwable $exception) {
        error_log('Database connection error: ' . $exception->getMessage());
        http_response_code(500);
        exit('خطا در اتصال به پایگاه داده. لطفاً بعداً دوباره تلاش کنید.');
    }
}

$pdo = $GLOBALS['pdo'];
