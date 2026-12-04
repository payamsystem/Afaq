<?php
require_once __DIR__ . '/config.php';

requireLogin();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('درخواست خروج معتبر نیست. لطفاً از دکمه خروج استفاده کنید.');
}

if (!verifyCsrf()) {
    http_response_code(403);
    exit('درخواست خروج معتبر نیست یا منقضی شده است. صفحه را تازه‌سازی و دوباره تلاش کنید.');
}

// Revoke the persistent login token before destroying the session.
RememberMe::revokeCurrent();

// پاک کردن کامل session
$_SESSION = [];

// پاک کردن کوکی session از مرورگر
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]
    );
}

session_destroy();

redirect('login.php');
