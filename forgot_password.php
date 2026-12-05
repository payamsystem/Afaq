<?php
require_once 'config.php';
require_once 'includes/mailer.php';

if (isLoggedIn()) {
    redirect('index.php');
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        http_response_code(403);
        $error = 'درخواست نامعتبر است. صفحه را تازه‌سازی کنید.';
    } else {
        $email = trim($_POST['email'] ?? '');

        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'ایمیل معتبر وارد کنید.';
        } else {
            $success = 'اگر این ایمیل در سیستم ثبت شده باشد، لینک بازیابی برای شما ارسال خواهد شد.';

            // Rate-limit recovery requests by both normalized email and source IP.
            // Every accepted request is recorded, including requests for unknown email addresses.
            $requestIp = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP)
                ? (string) $_SERVER['REMOTE_ADDR']
                : null;
            $rateIdentity = substr(strtolower($email), 0, 190);
            $maxRequests = 5;

            $emailCountStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM login_attempts
                 WHERE username_or_email = ?
                   AND failure_reason = 'password_reset'
                   AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
            );
            $emailCountStmt->execute([$rateIdentity]);
            $emailRequestCount = (int) $emailCountStmt->fetchColumn();

            $ipRequestCount = 0;
            if ($requestIp !== null) {
                $ipCountStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM login_attempts
                     WHERE ip_address = ?
                       AND failure_reason = 'password_reset'
                       AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
                );
                $ipCountStmt->execute([$requestIp]);
                $ipRequestCount = (int) $ipCountStmt->fetchColumn();
            }

            if ($emailRequestCount < $maxRequests && $ipRequestCount < $maxRequests) {
                $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
                $pdo->prepare(
                    "INSERT INTO login_attempts
                     (username_or_email, ip_address, is_successful, failure_reason, user_agent, attempted_at)
                     VALUES (?, ?, 0, 'password_reset', ?, NOW())"
                )->execute([$rateIdentity, $requestIp, $userAgent]);

                $stmt = $pdo->prepare("SELECT id, username, email FROM users WHERE email = ? AND is_active = 1");
                $stmt->execute([$email]);
                $user = $stmt->fetch();

                if ($user) {
                    $siteUrl = trim((string) SITE_URL);
                    $siteUrlParts = $siteUrl !== '' ? parse_url($siteUrl) : false;
                    $validSiteUrl = filter_var($siteUrl, FILTER_VALIDATE_URL)
                        && is_array($siteUrlParts)
                        && strtolower((string) ($siteUrlParts['scheme'] ?? '')) === 'https'
                        && !empty($siteUrlParts['host'])
                        && !isset($siteUrlParts['user'])
                        && !isset($siteUrlParts['pass'])
                        && !isset($siteUrlParts['query'])
                        && !isset($siteUrlParts['fragment'])
                        && !preg_match('/[\\r\\n\\x00-\\x20]/', $siteUrl);

                    if (!$validSiteUrl) {
                        // Never construct recovery links from request headers.
                        error_log('Password reset link not sent: canonical HTTPS SITE_URL is not configured.');
                    } else {
                        $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?")->execute([$user['id']]);
                        $token = bin2hex(random_bytes(32));
                        $expires = date('Y-m-d H:i:s', time() + 3600);
                        $pdo->prepare("INSERT INTO password_resets (user_id, token, expires_at) VALUES (?, ?, ?)")
                            ->execute([$user['id'], $token, $expires]);

                        $resetLink = rtrim($siteUrl, '/') . '/reset_password.php?token=' . rawurlencode($token);

                        $body = '
                            <div style="font-family:Tahoma,Arial,sans-serif;direction:rtl;text-align:right">
                                <h3>بازیابی رمز عبور</h3>
                                <p>سلام ' . htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8') . '،</p>
                                <p>برای تنظیم رمز عبور جدید روی دکمه زیر کلیک کنید:</p>
                                <p><a href="' . htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8') . '" style="background:#0d6efd;color:#fff;padding:10px 20px;text-decoration:none;border-radius:6px;">تنظیم رمز جدید</a></p>
                                <p style="color:#666;font-size:13px">این لینک فقط ۱ ساعت معتبر است.</p>
                                <p style="color:#666;font-size:13px">اگر شما این درخواست را نداده‌اید، این ایمیل را نادیده بگیرید.</p>
                            </div>
                        ';
                        @sendMail($user['email'], 'بازیابی رمز عبور - ' . siteName(), $body);
                    }
                }
            }
        }
    }
}

$siteName = function_exists('siteName') ? siteName() : 'دفتر کار من';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>فراموشی رمز | <?= e($siteName) ?></title>
    <link rel="stylesheet" href="assets/vendor/bootstrap.rtl.min.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons.min.css">
    <link href="assets/vendor/vazirmatn.css" rel="stylesheet">

    
    <link rel="stylesheet" href="auth-modern.css?v=5">
</head>
<body>
<div class="auth-blob b1"></div>
<div class="auth-blob b2"></div>
<div class="auth-blob b3"></div>
<div class="auth-dots"></div>

<button type="button" class="auth-theme-toggle" id="themeToggle" title="تغییر تم">
    <i class="bi bi-moon-stars"></i>
</button>

<div class="auth-wrapper">
    <div class="auth-container">

        <div class="auth-brand">
            <div class="auth-brand-logo">
                <svg class="afaq-mark" viewBox="0 0 64 64" role="img" aria-label="نشان آفاق" xmlns="http://www.w3.org/2000/svg">
                    <defs><linearGradient id="afaqMarkBlue" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#3989e8"/><stop offset="1" stop-color="#174f9d"/></linearGradient></defs>
                    <circle cx="45" cy="15" r="8" fill="#f6ad4d"/>
                    <path d="M5 48 22 22l10 14 8-11 19 23H5Z" fill="url(#afaqMarkBlue)"/>
                    <path d="m22 22 5 7-5-2-4 5 4-10Z" fill="#fff" opacity=".92"/>
                    <path d="M8 53c13-7 28-7 47-1" fill="none" stroke="#f6ad4d" stroke-width="3.5" stroke-linecap="round"/>
                  </svg>
                <span>آفاق<small>مدیریت هوشمند، برنامه‌ریزی بهتر</small></span>
            </div>
            <div class="auth-brand-body">
                <h2>نگران نباش، کمکت می‌کنیم</h2>
                <p>ایمیلت رو وارد کن تا یه لینک بازیابی برات بفرستیم. با چند کلیک رمز جدید تنظیم کن.</p>
            </div>
            <ul class="auth-features">
                    <li><i class="bi bi-shield-check"></i> امن و مطمئن</li>
                    <li><i class="bi bi-lightning-charge"></i> سریع و کارآمد</li>
                    <li><i class="bi bi-headset"></i> پشتیبانی حرفه‌ای</li>
                </ul>
            <div class="auth-brand-footer">
                © <?= jdate('Y') ?> — <?= e($siteName) ?>
            </div>
        </div>

        <div class="auth-form-side">
            <div class="auth-form-avatar" aria-hidden="true"></div>
            <div class="auth-form-header">
                <h1>فراموشی رمز عبور</h1>
                <p>ایمیل حساب خود را وارد کنید</p>
            </div>

            <?php if ($error): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <div><?= e($error) ?></div>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="auth-alert auth-alert-success">
                    <i class="bi bi-check-circle-fill"></i>
                    <div><?= e($success) ?></div>
                </div>
                <a href="login.php" class="auth-btn" style="display:block;text-align:center;text-decoration:none;">
                    <i class="bi bi-box-arrow-in-left me-1"></i> بازگشت به ورود
                </a>
            <?php else: ?>
                <form method="POST">
                    <?= csrfField() ?>
                    <div class="auth-field">
                        <label for="email">ایمیل</label>
                        <div class="auth-input-wrap">
                            <input type="email" name="email" id="email" placeholder="you@example.com" required autofocus autocomplete="email">
                            <i class="bi bi-envelope"></i>
                        </div>
                    </div>

                    <button type="submit" class="auth-btn">
                        <i class="bi bi-send me-1"></i> ارسال لینک بازیابی
                    </button>

                    <div class="auth-divider">یا</div>
                    <div class="auth-footer-text">
                        <a href="login.php">بازگشت به ورود</a>
                    </div>
                </form>
            <?php endif; ?>
        </div>

    </div>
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

<script>
/* Prevent accidental double submission and provide a quiet loading cue. */
document.querySelectorAll('.auth-form-side form').forEach(function(form) {
    form.addEventListener('submit', function(event) {
        if (!form.checkValidity()) return;
        const submitButton = event.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
        if (!submitButton || submitButton.disabled) return;
        submitButton.classList.add('is-loading');
        submitButton.setAttribute('aria-busy', 'true');
        submitButton.disabled = true;
    });
});
</script>

<footer class="auth-page-footer">با <span class="heart">♥</span> از همراهی شما سپاسگزاریم <span class="footer-separator">·</span> <strong>آفاق | نسخه ۲.۰</strong></footer>
</body>
</html>