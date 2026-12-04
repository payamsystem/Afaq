<?php
require_once 'config.php';

if (isLoggedIn()) {
    redirect('index.php');
}

$allow_registration = getSetting('allow_registration', '1') === '1';

$error = '';
$success = '';

$registrationSiteUrl = trim((string) SITE_URL);
$registrationUrlParts = $registrationSiteUrl !== '' ? parse_url($registrationSiteUrl) : false;
$registrationUrlValid = filter_var($registrationSiteUrl, FILTER_VALIDATE_URL)
    && is_array($registrationUrlParts)
    && strtolower((string) ($registrationUrlParts['scheme'] ?? '')) === 'https'
    && !empty($registrationUrlParts['host'])
    && !isset($registrationUrlParts['user'])
    && !isset($registrationUrlParts['pass'])
    && !isset($registrationUrlParts['query'])
    && !isset($registrationUrlParts['fragment'])
    && !preg_match('/[\\r\\n\\x00-\\x20]/', $registrationSiteUrl);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $allow_registration) {
    if (!verifyCsrf()) {
        http_response_code(403);
        $error = 'درخواست نامعتبر است. صفحه را رفرش کنید.';
    }

    $username   = trim((string) ($_POST['username'] ?? ''));
    $email      = trim((string) ($_POST['email'] ?? ''));
    $password   = (string) ($_POST['password'] ?? '');
    $confirm    = (string) ($_POST['confirm_password'] ?? '');
    $full_name  = trim((string) ($_POST['full_name'] ?? ''));

    if ($error !== '') {
        // CSRF validation failed.
    } elseif (!$username || !$email || !$password || !$confirm) {
        $error = 'لطفاً همه فیلدهای ضروری را پر کنید.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'ایمیل معتبر نیست.';
    } elseif ($password !== $confirm) {
        $error = 'رمز عبور و تکرار آن یکسان نیستند.';
    } elseif (strlen($password) < 8) {
        $error = 'رمز عبور باید حداقل ۸ کاراکتر باشد.';
    } elseif (!$registrationUrlValid) {
        error_log('Registration blocked: canonical HTTPS SITE_URL is not configured.');
        $error = 'ثبت‌نام در حال حاضر امکان‌پذیر نیست. لطفاً بعداً تلاش کنید.';
    } else {
        $requestIp = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP)
            ? (string) $_SERVER['REMOTE_ADDR']
            : null;
        $rateIdentity = substr(strtolower($email), 0, 190);

        $emailCountStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM login_attempts
             WHERE username_or_email = ?
               AND failure_reason = 'registration'
               AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
        );
        $emailCountStmt->execute([$rateIdentity]);
        $emailRequestCount = (int) $emailCountStmt->fetchColumn();

        $ipRequestCount = 0;
        if ($requestIp !== null) {
            $ipCountStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM login_attempts
                 WHERE ip_address = ?
                   AND failure_reason = 'registration'
                   AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
            );
            $ipCountStmt->execute([$requestIp]);
            $ipRequestCount = (int) $ipCountStmt->fetchColumn();
        }

        if ($requestIp === null || $emailRequestCount >= 5 || $ipRequestCount >= 5) {
            $error = 'تعداد درخواست‌های ثبت‌نام بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.';
        } else {
            $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
            $pdo->prepare(
                "INSERT INTO login_attempts
                 (username_or_email, ip_address, is_successful, failure_reason, user_agent, attempted_at)
                 VALUES (?, ?, 0, 'registration', ?, NOW())"
            )->execute([$rateIdentity, $requestIp, $userAgent]);

            $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
            $stmt->execute([$username, $email]);
            if ($stmt->fetch()) {
                $error = 'نام کاربری یا ایمیل قبلاً ثبت شده است.';
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO users (username, email, full_name, password, role, is_active) VALUES (?, ?, ?, ?, 'user', 0)");
                $stmt->execute([$username, $email, $full_name, $hash]);

                $newUserId = (int) $pdo->lastInsertId();
                $activationToken = bin2hex(random_bytes(32));
                $activationExpires = date('Y-m-d H:i:s', time() + 86400 * 2);
                $pdo->prepare("UPDATE users SET activation_token = ?, activation_expires = ? WHERE id = ?")
                    ->execute([$activationToken, $activationExpires, $newUserId]);

                require_once 'includes/mailer.php';

                $adminEmail = getSetting('admin_email', '');
                if ($adminEmail && filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                    $adminBody = '
                    <div style="font-family:Tahoma,Arial;direction:rtl;text-align:right">
                        <h3>ثبت‌نام کاربر جدید</h3>
                        <p>یک کاربر جدید در سایت ثبت‌نام کرده است:</p>
                        <ul>
                            <li>نام کاربری: <b>' . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . '</b></li>
                            <li>ایمیل: ' . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') . '</li>
                            <li>نام: ' . htmlspecialchars($full_name ?: '—', ENT_QUOTES, 'UTF-8') . '</li>
                        </ul>
                        <p>از پنل مدیریت می‌توانید حساب را فعال کنید.</p>
                    </div>';
                    @sendMail($adminEmail, 'ثبت‌نام کاربر جدید - ' . siteName(), $adminBody);
                }

                $activateLink = rtrim($registrationSiteUrl, '/') . '/activate.php?token=' . rawurlencode($activationToken);
                $userBody = '
                <div style="font-family:Tahoma,Arial;direction:rtl;text-align:right">
                    <h3>خوش آمدید به ' . htmlspecialchars(siteName(), ENT_QUOTES, 'UTF-8') . '</h3>
                    <p>سلام ' . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . '،</p>
                    <p>ثبت‌نام شما انجام شد. برای فعال‌سازی حساب روی دکمه زیر کلیک کنید:</p>
                    <p><a href="' . htmlspecialchars($activateLink, ENT_QUOTES, 'UTF-8') . '" style="background:#0d6efd;color:#fff;padding:10px 20px;text-decoration:none;border-radius:6px;">فعال‌سازی حساب</a></p>
                    <p style="color:#666;font-size:13px">اگر لینک کار نکرد، ممکن است نیاز به تأیید نهایی مدیر باشد.</p>
                    <p style="color:#666;font-size:13px">این لینک تا ۲ روز معتبر است.</p>
                </div>';
                @sendMail($email, 'فعال‌سازی حساب - ' . siteName(), $userBody);

                $success = 'ثبت‌نام با موفقیت انجام شد. لینک فعال‌سازی به ایمیل شما ارسال شد.';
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
    <title>ثبت‌نام | <?= e($siteName) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css" rel="stylesheet">

    <style>
        :root {
            --auth-bg-1: #0f172a;
            --auth-bg-2: #1e3a8a;
            --auth-bg-3: #4c1d95;
            --auth-card-bg: rgba(255, 255, 255, 0.95);
            --auth-card-border: rgba(255, 255, 255, 0.3);
            --auth-text: #0f172a;
            --auth-text-muted: #64748b;
            --auth-input-bg: #f8fafc;
            --auth-input-border: #e2e8f0;
            --auth-input-focus: #0d6efd;
        }
        [data-bs-theme="dark"] {
            --auth-card-bg: rgba(30, 41, 59, 0.85);
            --auth-card-border: rgba(255, 255, 255, 0.1);
            --auth-text: #f1f5f9;
            --auth-text-muted: #94a3b8;
            --auth-input-bg: #0f172a;
            --auth-input-border: #334155;
        }

        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: Vazirmatn, Tahoma, sans-serif;
            min-height: 100vh;
            background: linear-gradient(135deg, var(--auth-bg-1) 0%, var(--auth-bg-2) 50%, var(--auth-bg-3) 100%);
            background-size: 200% 200%;
            animation: authGradient 15s ease infinite;
            color: var(--auth-text);
            overflow-x: hidden;
            position: relative;
        }
        @keyframes authGradient {
            0%, 100% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
        }

        .auth-blob {
            position: fixed;
            border-radius: 50%;
            filter: blur(80px);
            opacity: 0.35;
            pointer-events: none;
            z-index: 0;
        }
        .auth-blob.b1 { width: 400px; height: 400px; background: #0d6efd; top: -100px; right: -100px; animation: float 20s ease-in-out infinite; }
        .auth-blob.b2 { width: 350px; height: 350px; background: #7c3aed; bottom: -100px; left: -100px; animation: float 25s ease-in-out infinite reverse; }
        .auth-blob.b3 { width: 250px; height: 250px; background: #0dcaf0; top: 40%; left: 30%; animation: float 30s ease-in-out infinite; }
        @keyframes float {
            0%, 100% { transform: translate(0, 0) scale(1); }
            50% { transform: translate(30px, -30px) scale(1.1); }
        }

        .auth-dots {
            position: fixed;
            inset: 0;
            background-image: radial-gradient(rgba(255,255,255,0.08) 1px, transparent 1px);
            background-size: 24px 24px;
            pointer-events: none;
            z-index: 1;
        }

        .auth-wrapper {
            position: relative;
            z-index: 2;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .auth-container {
            display: grid;
            grid-template-columns: 1fr 1fr;
            width: 100%;
            max-width: 1100px;
            background: var(--auth-card-bg);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border-radius: 24px;
            overflow: hidden;
            box-shadow: 0 30px 80px rgba(0, 0, 0, 0.3);
            border: 1px solid var(--auth-card-border);
            animation: authCardIn 0.5s cubic-bezier(0.4, 0, 0.2, 1);
        }
        @keyframes authCardIn {
            from { opacity: 0; transform: translateY(20px) scale(0.98); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }

        .auth-brand {
            background: linear-gradient(135deg, #0d6efd 0%, #6c11c9 100%);
            padding: 3rem;
            color: #fff;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
            overflow: hidden;
        }
        .auth-brand::before {
            content: '';
            position: absolute;
            top: -50px; right: -50px;
            width: 200px; height: 200px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.1);
        }
        .auth-brand::after {
            content: '';
            position: absolute;
            bottom: -80px; left: -80px;
            width: 250px; height: 250px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.08);
        }

        .auth-brand-logo {
            font-size: 1.5rem;
            font-weight: 800;
            display: flex;
            align-items: center;
            gap: 0.6rem;
            position: relative;
            z-index: 1;
        }
        .auth-brand-logo i {
            font-size: 1.8rem;
            background: rgba(255, 255, 255, 0.2);
            padding: 0.5rem;
            border-radius: 12px;
        }

        .auth-brand-body { position: relative; z-index: 1; }
        .auth-brand-body h2 { font-size: 2rem; font-weight: 800; line-height: 1.4; margin-bottom: 1rem; }
        .auth-brand-body p { color: rgba(255, 255, 255, 0.85); font-size: 0.95rem; line-height: 1.8; margin-bottom: 2rem; }

        .auth-features { list-style: none; padding: 0; margin: 0; }
        .auth-features li {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            color: rgba(255, 255, 255, 0.9);
            font-size: 0.9rem;
            margin-bottom: 0.9rem;
        }
        .auth-features li i {
            font-size: 1.1rem;
            background: rgba(255, 255, 255, 0.15);
            width: 32px; height: 32px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
        }

        .auth-brand-footer {
            position: relative;
            z-index: 1;
            font-size: 0.8rem;
            color: rgba(255, 255, 255, 0.7);
        }

        .auth-form-side {
            padding: 2.5rem 3rem;
            display: flex;
            flex-direction: column;
            justify-content: center;
            max-height: 92vh;
            overflow-y: auto;
        }

        .auth-form-header { margin-bottom: 1.5rem; }
        .auth-form-header h1 { font-size: 1.65rem; font-weight: 800; margin-bottom: 0.5rem; color: var(--auth-text); }
        .auth-form-header p { color: var(--auth-text-muted); font-size: 0.88rem; margin: 0; }

        .auth-alert {
            padding: 0.85rem 1rem;
            border-radius: 12px;
            font-size: 0.88rem;
            margin-bottom: 1.25rem;
            display: flex;
            align-items: flex-start;
            gap: 0.6rem;
            animation: alertIn 0.3s ease;
        }
        @keyframes alertIn {
            from { opacity: 0; transform: translateY(-5px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .auth-alert-danger {
            background: rgba(220, 53, 69, 0.1);
            color: #dc3545;
            border: 1px solid rgba(220, 53, 69, 0.2);
        }
        .auth-alert-success {
            background: rgba(25, 135, 84, 0.1);
            color: #198754;
            border: 1px solid rgba(25, 135, 84, 0.2);
        }
        .auth-alert i { font-size: 1.1rem; flex-shrink: 0; margin-top: 1px; }

        .auth-field { margin-bottom: 1rem; }
        .auth-field label {
            display: block;
            font-weight: 600;
            font-size: 0.82rem;
            margin-bottom: 0.4rem;
            color: var(--auth-text);
        }

        .auth-input-wrap { position: relative; }
        .auth-input-wrap i {
            position: absolute;
            right: 1rem;
            top: 50%;
            transform: translateY(-50%);
            color: var(--auth-text-muted);
            font-size: 1.05rem;
            pointer-events: none;
            transition: color 0.2s;
        }

        .auth-input-wrap input {
            text-align: center;
            width: 100%;
            padding: 0.75rem 2.85rem 0.75rem 1rem;
            background: var(--auth-input-bg);
            border: 1.5px solid var(--auth-input-border);
            border-radius: 12px;
            font-size: 0.92rem;
            color: var(--auth-text);
            font-family: inherit;
            transition: all 0.2s;
            outline: none;
        }
        .auth-input-wrap input:focus {
            border-color: var(--auth-input-focus);
            background: var(--auth-card-bg);
            box-shadow: 0 0 0 4px rgba(13, 110, 253, 0.12);
        }
        .auth-input-wrap input:focus + i,
        .auth-input-wrap input:not(:placeholder-shown) + i {
            color: var(--auth-input-focus);
        }

        .auth-input-wrap .toggle-pass {
            position: absolute;
            left: 0.75rem;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: var(--auth-text-muted);
            cursor: pointer;
            padding: 0.25rem;
            pointer-events: auto;
            font-size: 1.05rem;
            transition: color 0.2s;
        }
        .auth-input-wrap .toggle-pass:hover { color: var(--auth-input-focus); }
        .auth-input-wrap .toggle-pass svg { display: block; width: 20px; height: 20px; }

        .auth-btn {
            width: 100%;
            padding: 0.85rem 1.5rem;
            border: none;
            border-radius: 12px;
            background: linear-gradient(135deg, #0d6efd 0%, #6c11c9 100%);
            color: #fff;
            font-size: 0.95rem;
            font-weight: 700;
            font-family: inherit;
            cursor: pointer;
            transition: all 0.25s;
            box-shadow: 0 4px 15px rgba(13, 110, 253, 0.3);
            margin-top: 0.5rem;
        }
        .auth-btn:hover { transform: translateY(-2px); box-shadow: 0 8px 25px rgba(13, 110, 253, 0.45); }
        .auth-btn:active { transform: translateY(0); }

        .auth-divider {
            display: flex;
            align-items: center;
            gap: 1rem;
            margin: 1.25rem 0;
            color: var(--auth-text-muted);
            font-size: 0.8rem;
        }
        .auth-divider::before,
        .auth-divider::after {
            content: '';
            flex: 1;
            height: 1px;
            background: var(--auth-input-border);
        }

        .auth-footer-text {
            text-align: center;
            font-size: 0.88rem;
            color: var(--auth-text-muted);
            margin-top: 1rem;
        }
        .auth-footer-text a { color: var(--auth-input-focus); font-weight: 600; text-decoration: none; }
        .auth-footer-text a:hover { text-decoration: underline; }

        .auth-theme-toggle {
            position: fixed;
            top: 20px;
            left: 20px;
            z-index: 10;
            width: 44px;
            height: 44px;
            border-radius: 50%;
            border: 1px solid rgba(255, 255, 255, 0.2);
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(10px);
            color: #fff;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            transition: all 0.2s;
        }
        .auth-theme-toggle:hover { background: rgba(255, 255, 255, 0.2); transform: scale(1.05); }

        .auth-disabled-box {
            text-align: center;
            padding: 2rem 1rem;
        }
        .auth-disabled-box i {
            font-size: 3rem;
            color: #f59e0b;
            display: block;
            margin-bottom: 1rem;
        }
        .auth-disabled-box h3 { font-size: 1.1rem; margin-bottom: 0.75rem; }
        .auth-disabled-box p { color: var(--auth-text-muted); font-size: 0.9rem; }

        @media (max-width: 900px) {
            .auth-container { grid-template-columns: 1fr; max-width: 480px; }
            .auth-brand { padding: 2rem; }
            .auth-brand-body h2 { font-size: 1.4rem; }
            .auth-brand-body p { display: none; }
            .auth-features { display: none; }
            .auth-brand-footer { display: none; }
            .auth-form-side { padding: 2rem; max-height: none; }
        }
        @media (max-width: 480px) {
            .auth-wrapper { padding: 12px; }
            .auth-container { border-radius: 20px; }
            .auth-brand { padding: 1.5rem; }
            .auth-form-side { padding: 1.5rem; }
            .auth-form-header h1 { font-size: 1.3rem; }
        }
    </style>
    <link rel="stylesheet" href="auth-modern.css?v=1">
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
                <i class="bi bi-journal-bookmark"></i>
                <span><?= e($siteName) ?></span>
            </div>
            <div class="auth-brand-body">
                <h2>همین حالا شروع کن</h2>
                <p>حساب کاربری بساز و همه‌ی کارها، یادداشت‌ها و عادت‌هات رو یک‌جا مدیریت کن.</p>
                <ul class="auth-features">
                    <li><i class="bi bi-check2-circle"></i> کاملاً رایگان</li>
                    <li><i class="bi bi-shield-check"></i> رمزهای هش‌شده و امن</li>
                    <li><i class="bi bi-phone"></i> روی موبایل و دسکتاپ</li>
                </ul>
            </div>
            <div class="auth-brand-footer">
                © <?= jdate('Y') ?> — <?= e($siteName) ?>
            </div>
        </div>

        <div class="auth-form-side">
            <div class="auth-form-header">
                <h1>ساخت حساب جدید</h1>
                <p>فقط چند ثانیه تا شروع فاصله داری</p>
            </div>

            <?php if (!$allow_registration): ?>
                <div class="auth-disabled-box">
                    <i class="bi bi-exclamation-circle"></i>
                    <h3>ثبت‌نام غیرفعال است</h3>
                    <p>در حال حاضر امکان ثبت‌نام جدید وجود ندارد. با مدیر تماس بگیرید.</p>
                    <a href="login.php" class="auth-btn" style="display:inline-block; text-decoration:none; margin-top:1rem;">
                        <i class="bi bi-box-arrow-in-left me-1"></i> بازگشت به ورود
                    </a>
                </div>
            <?php else: ?>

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
                    <a href="login.php" class="auth-btn" style="display:block; text-align:center; text-decoration:none;">
                        <i class="bi bi-box-arrow-in-left me-1"></i> رفتن به صفحه ورود
                    </a>
                <?php else: ?>

                <form method="POST" autocomplete="on">
                    <?= csrfField() ?>

                    <div class="auth-field">
                        <label for="username">نام کاربری *</label>
                        <div class="auth-input-wrap">
                            <input type="text" name="username" id="username" placeholder="مثلاً: ali_ahmadi" required
                                   value="<?= e($_POST['username'] ?? '') ?>" autocomplete="username">
                            <i class="bi bi-person"></i>
                        </div>
                    </div>

                    <div class="auth-field">
                        <label for="email">ایمیل *</label>
                        <div class="auth-input-wrap">
                            <input type="email" name="email" id="email" placeholder="you@example.com" required
                                   value="<?= e($_POST['email'] ?? '') ?>" autocomplete="email">
                            <i class="bi bi-envelope"></i>
                        </div>
                    </div>

                    <div class="auth-field">
                        <label for="full_name">نام کامل (اختیاری)</label>
                        <div class="auth-input-wrap">
                            <input type="text" name="full_name" id="full_name" placeholder="نام و نام خانوادگی"
                                   value="<?= e($_POST['full_name'] ?? '') ?>" autocomplete="name">
                            <i class="bi bi-person-badge"></i>
                        </div>
                    </div>

                    <div class="auth-field">
                        <label for="password">رمز عبور *</label>
                        <div class="auth-input-wrap">
                            <input type="password" name="password" id="password" placeholder="حداقل ۸ کاراکتر" required minlength="8"
                                   autocomplete="new-password">
                            <i class="bi bi-lock"></i>
                            <button type="button" class="toggle-pass" data-target="password" aria-label="نمایش رمز عبور" aria-pressed="false" title="نمایش رمز">
                                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="auth-field">
                        <label for="confirm_password">تکرار رمز عبور *</label>
                        <div class="auth-input-wrap">
                            <input type="password" name="confirm_password" id="confirm_password" placeholder="همان رمز بالا" required minlength="8"
                                   autocomplete="new-password">
                            <i class="bi bi-lock-fill"></i>
                            <button type="button" class="toggle-pass" data-target="confirm_password" aria-label="نمایش رمز عبور" aria-pressed="false" title="نمایش رمز">
                                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="auth-btn">
                        <i class="bi bi-person-plus me-1"></i> ایجاد حساب
                    </button>

                    <div class="auth-divider">یا</div>
                    <div class="auth-footer-text">
                        قبلاً ثبت‌نام کرده‌ای؟ <a href="login.php">وارد شو</a>
                    </div>
                </form>

                <?php endif; ?>
            <?php endif; ?>
        </div>

    </div>
</div>

<script>
// ─── Theme toggle ───
(function() {
    const html = document.documentElement;
    const toggle = document.getElementById('themeToggle');
    const saved = localStorage.getItem('theme') || 'light';
    html.setAttribute('data-bs-theme', saved);
    updateIcon(saved);

    toggle.addEventListener('click', function() {
        const current = html.getAttribute('data-bs-theme');
        const next = current === 'dark' ? 'light' : 'dark';
        html.setAttribute('data-bs-theme', next);
        localStorage.setItem('theme', next);
        updateIcon(next);
    });

    function updateIcon(theme) {
        toggle.innerHTML = theme === 'dark'
            ? '<i class="bi bi-sun"></i>'
            : '<i class="bi bi-moon-stars"></i>';
    }
})();

// ─── Toggle password visibility ───
(function() {
    const eyeIcon = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
    const eyeOffIcon = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m3 3 18 18"></path><path d="M10.6 5.2A10.7 10.7 0 0 1 12 5c6.4 0 10 7 10 7a15.7 15.7 0 0 1-3.1 3.8"></path><path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7c1.4 0 2.7-.3 3.8-.8"></path><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path></svg>';

    document.querySelectorAll('.toggle-pass[data-target]').forEach(function(toggle) {
        const passInput = document.getElementById(toggle.dataset.target);
        if (!passInput) return;

        toggle.addEventListener('click', function() {
            const isPass = passInput.type === 'password';
            passInput.type = isPass ? 'text' : 'password';
            toggle.innerHTML = isPass ? eyeOffIcon : eyeIcon;
            toggle.setAttribute('aria-pressed', isPass ? 'true' : 'false');
            toggle.setAttribute('aria-label', isPass ? 'پنهان کردن رمز عبور' : 'نمایش رمز عبور');
            toggle.title = isPass ? 'پنهان کردن رمز' : 'نمایش رمز';
        });
    });
})();
</script>

</body>
</html>