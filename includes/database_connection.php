<?php
declare(strict_types=1);

/**
 * Shared PDO bootstrap for legacy pages and the Core runtime.
 *
 * Production credentials are loaded from a private directory outside the
 * application document root. APP_CONFIG_FILE may override the default path,
 * but it must be an absolute path outside the application root.
 */

$applicationRoot = realpath(
    defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__)
);

if ($applicationRoot === false) {
    error_log('Application root could not be resolved.');
    http_response_code(500);
    exit('مسیر اصلی سامانه قابل شناسایی نیست.');
}

$environmentConfigPath = getenv('APP_CONFIG_FILE');

if ($environmentConfigPath !== false && trim($environmentConfigPath) !== '') {
    $requestedConfigPath = trim($environmentConfigPath);

    // Require an absolute path when explicitly configured.
    $isAbsolutePath = (
        isset($requestedConfigPath[0]) && $requestedConfigPath[0] === DIRECTORY_SEPARATOR
    ) || preg_match('/^[A-Za-z]:[\\\\\\/]/', $requestedConfigPath);

    if (!$isAbsolutePath) {
        error_log('APP_CONFIG_FILE must be an absolute path.');
        http_response_code(500);
        exit('مسیر فایل تنظیمات معتبر نیست.');
    }
} else {
    // cPanel layout: application and private config are sibling directories.
    $requestedConfigPath = dirname($applicationRoot)
        . DIRECTORY_SEPARATOR . 'afaq-private'
        . DIRECTORY_SEPARATOR . 'config.local.php';
}

$localConfigFile = realpath($requestedConfigPath);
$applicationRootPrefix = rtrim($applicationRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

// Reject missing files, unreadable files, and any config located inside the web root.
if (
    $localConfigFile === false
    || !is_file($localConfigFile)
    || !is_readable($localConfigFile)
    || $localConfigFile === $applicationRoot
    || strpos($localConfigFile, $applicationRootPrefix) === 0
) {
    error_log('Private application database configuration is missing, unreadable, or inside the application root.');
    http_response_code(500);
    exit('تنظیمات اتصال سامانه انجام نشده یا در مسیر امن قرار ندارد.');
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
