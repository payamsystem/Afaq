<?php
require_once 'config.php';

// Activation tokens are bearer credentials; do not leak them via referrers or caches.
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

$message = '';
$error = '';
$token = trim((string) ($_GET['token'] ?? ''));

if ($token === '' || preg_match('/\\A[a-f0-9]{64}\\z/i', $token) !== 1) {
    $error = 'لینک نامعتبر است.';
} else {
    $stmt = $pdo->prepare("SELECT id, username, is_active, activation_expires FROM users WHERE activation_token = ?");
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) {
        $error = 'لینک فعال‌سازی نامعتبر است.';
    } elseif ($user['is_active']) {
        $message = 'حساب شما قبلاً فعال شده است. می‌توانید وارد شوید.';
    } elseif (
        empty($user['activation_expires'])
        || strtotime((string) $user['activation_expires']) === false
        || strtotime((string) $user['activation_expires']) < time()
    ) {
        $error = 'لینک فعال‌سازی منقضی شده است. دوباره ثبت‌نام کنید یا با مدیر تماس بگیرید.';
    } else {
        // Consume the bearer token atomically so concurrent requests cannot both activate it.
        $activate = $pdo->prepare(
            "UPDATE users
             SET is_active = 1, activation_token = NULL, activation_expires = NULL
             WHERE id = ?
               AND activation_token = ?
               AND is_active = 0
               AND activation_expires > NOW()"
        );
        $activate->execute([(int) $user['id'], $token]);

        if ($activate->rowCount() === 1) {
            $message = 'حساب شما با موفقیت فعال شد. حالا می‌توانید وارد شوید.';
        } else {
            $error = 'لینک فعال‌سازی نامعتبر یا قبلاً استفاده شده است.';
        }
    }
}

$siteName = function_exists('siteName') ? siteName() : 'دفتر کار من';
$isSuccess = (bool)$message;
$isError = (bool)$error;
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>فعال‌سازی حساب | <?= e($siteName) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css" rel="stylesheet">
    <style>
        :root {
            --auth-bg-1: #0f172a; --auth-bg-2: #1e3a8a; --auth-bg-3: #4c1d95;
            --auth-text: #0f172a; --auth-text-muted: #64748b;
        }
        [data-bs-theme="dark"] { --auth-text: #f1f5f9; --auth-text-muted: #94a3b8; }
        * { box-sizing: border-box; }
        body {
            margin: 0; font-family: Vazirmatn, Tahoma, sans-serif; min-height: 100vh;
            background: linear-gradient(135deg, var(--auth-bg-1), var(--auth-bg-2), var(--auth-bg-3));
            background-size: 200% 200%; animation: authGradient 15s ease infinite;
            color: var(--auth-text); overflow-x: hidden; position: relative;
            display: flex; align-items: center; justify-content: center; padding: 20px;
        }
        @keyframes authGradient { 0%,100%{background-position:0% 50%} 50%{background-position:100% 50%} }
        .auth-blob { position: fixed; border-radius: 50%; filter: blur(80px); opacity: .35; pointer-events: none; z-index: 0; }
        .b1 { width:400px; height:400px; background:#0d6efd; top:-100px; right:-100px; animation: float 20s ease-in-out infinite; }
        .b2 { width:350px; height:350px; background:#7c3aed; bottom:-100px; left:-100px; animation: float 25s ease-in-out infinite reverse; }
        @keyframes float { 0%,100%{transform:translate(0,0)} 50%{transform:translate(30px,-30px) scale(1.1)} }
        .auth-dots { position: fixed; inset: 0; background-image: radial-gradient(rgba(255,255,255,.08) 1px, transparent 1px); background-size: 24px 24px; pointer-events: none; z-index: 1; }
        .auth-card {
            position: relative; z-index: 2; width: 100%; max-width: 480px;
            background: rgba(255,255,255,.95); backdrop-filter: blur(20px);
            border-radius: 24px; padding: 3rem 2.5rem; text-align: center;
            box-shadow: 0 30px 80px rgba(0,0,0,.3);
            border: 1px solid rgba(255,255,255,.3);
            animation: authCardIn .5s cubic-bezier(.4,0,.2,1);
        }
        [data-bs-theme="dark"] .auth-card { background: rgba(30,41,59,.85); border-color: rgba(255,255,255,.1); }
        @keyframes authCardIn { from{opacity:0;transform:translateY(20px) scale(.98)} to{opacity:1;transform:translateY(0) scale(1)} }
        .status-icon {
            width: 80px; height: 80px; margin: 0 auto 1.5rem;
            border-radius: 50%; display: flex; align-items: center; justify-content: center;
            font-size: 2.5rem;
        }
        .status-icon.success { background: linear-gradient(135deg, #198754, #0dcaf0); color: #fff; box-shadow: 0 10px 30px rgba(25,135,84,.3); }
        .status-icon.danger { background: linear-gradient(135deg, #dc3545, #f59e0b); color: #fff; box-shadow: 0 10px 30px rgba(220,53,69,.3); }
        .status-icon.info { background: linear-gradient(135deg, #0d6efd, #6c11c9); color: #fff; box-shadow: 0 10px 30px rgba(13,110,253,.3); }
        .auth-card h2 { font-size: 1.5rem; font-weight: 800; margin-bottom: 1rem; color: var(--auth-text); }
        .auth-card p { color: var(--auth-text-muted); font-size: .95rem; line-height: 1.7; margin-bottom: 2rem; }
        .auth-btn {
            display: inline-block; padding: .9rem 2rem; border: none; border-radius: 12px;
            background: linear-gradient(135deg, #0d6efd 0%, #6c11c9 100%);
            color: #fff; font-size: 1rem; font-weight: 700; text-decoration: none;
            transition: all .25s; box-shadow: 0 4px 15px rgba(13,110,253,.3);
        }
        .auth-btn:hover { transform: translateY(-2px); box-shadow: 0 8px 25px rgba(13,110,253,.45); color: #fff; }
        .auth-btn.secondary { background: linear-gradient(135deg, #64748b, #475569); box-shadow: 0 4px 15px rgba(100,116,139,.3); }
        .auth-btn.secondary:hover { box-shadow: 0 8px 25px rgba(100,116,139,.45); }
        .auth-theme-toggle {
            position: fixed; top: 20px; left: 20px; z-index: 10; width: 44px; height: 44px;
            border-radius: 50%; border: 1px solid rgba(255,255,255,.2);
            background: rgba(255,255,255,.1); backdrop-filter: blur(10px); color: #fff;
            cursor: pointer; display: flex; align-items: center; justify-content: center;
            font-size: 1.15rem; transition: all .2s;
        }
        .auth-theme-toggle:hover { background: rgba(255,255,255,.2); transform: scale(1.05); }
    </style>
    <link rel="stylesheet" href="auth-modern.css?v=7">
    <link rel="stylesheet" href="assets/css/afaq-global-theme.css?v=<?= @filemtime(__DIR__ . '/assets/css/afaq-global-theme.css') ?: time() ?>">
</head>
<body class="afaq-global-theme">
<canvas id="network-bg" aria-hidden="true"></canvas>
<div class="auth-blob b1"></div>
<div class="auth-blob b2"></div>
<div class="auth-dots"></div>

<button type="button" class="auth-theme-toggle" id="themeToggle" title="تغییر تم">
    <i class="bi bi-moon-stars"></i>
</button>

<div class="auth-card">
    <?php if ($isSuccess): ?>
        <div class="status-icon success"><i class="bi bi-check-lg"></i></div>
        <h2>حساب شما فعال شد</h2>
        <p><?= e($message) ?></p>
        <a href="login.php" class="auth-btn">
            <i class="bi bi-box-arrow-in-left me-1"></i> ورود به حساب
        </a>
    <?php elseif ($isError): ?>
        <div class="status-icon danger"><i class="bi bi-x-lg"></i></div>
        <h2>مشکلی پیش آمد</h2>
        <p><?= e($error) ?></p>
        <a href="login.php" class="auth-btn secondary">
            <i class="bi bi-arrow-right me-1"></i> بازگشت به ورود
        </a>
    <?php else: ?>
        <div class="status-icon info"><i class="bi bi-info-lg"></i></div>
        <h2>فعال‌سازی حساب</h2>
        <p>لطفاً از طریق لینک ارسال‌شده در ایمیل، حساب خود را فعال کنید.</p>
        <a href="login.php" class="auth-btn secondary">
            <i class="bi bi-arrow-right me-1"></i> بازگشت به ورود
        </a>
    <?php endif; ?>
</div>

<script>
(function(){
    const html = document.documentElement;
    const t = document.getElementById('themeToggle');
    const s = localStorage.getItem('theme') || 'light';
    html.setAttribute('data-bs-theme', s);
    upd(s);
    t.addEventListener('click', () => {
        const c = html.getAttribute('data-bs-theme');
        const n = c === 'dark' ? 'light' : 'dark';
        html.setAttribute('data-bs-theme', n);
        localStorage.setItem('theme', n);
        upd(n);
    });
    function upd(x){ t.innerHTML = x === 'dark' ? '<i class="bi bi-sun"></i>' : '<i class="bi bi-moon-stars"></i>'; }
})();
</script>

<script src="auth-network.js?v=3" defer></script>
</body>
</html>