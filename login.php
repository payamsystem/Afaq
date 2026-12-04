<?php
require_once 'config.php';
require_once __DIR__ . '/app/Core/RateLimiter.php';

if (isLoggedIn()) {
    redirect('index.php');
}

// Failed login messages use POST/Redirect/GET so refreshing the page never
// resubmits credentials. Only the username is kept for the next GET request.
$error = (string) ($_SESSION['login_error'] ?? '');
$username = (string) ($_SESSION['login_username'] ?? '');
$rememberMe = !empty($_SESSION['login_remember']);
unset($_SESSION['login_error'], $_SESSION['login_username'], $_SESSION['login_remember']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $submittedUsername = trim((string) ($_POST['username'] ?? ''));

    if (!verifyCsrf()) {
        $error = 'درخواست نامعتبر است. صفحه را تازه‌سازی کنید.';
        $username = '';
        $rememberMe = false;
    } else {
        $username = $submittedUsername;
        $rememberMe = isset($_POST['remember_me']) && $_POST['remember_me'] === '1';
        $password = (string) ($_POST['password'] ?? '');
        $clientIp = $_SERVER['REMOTE_ADDR'] ?? '';

        if ($username !== '' && $password !== '') {
            if (RateLimiter::tooManyAttempts($username, $clientIp)) {
                $error = 'تلاش‌های ناموفق بیش از حد مجاز است. لطفاً ۱۵ دقیقه دیگر دوباره تلاش کنید.';
            } else {
                $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
                $stmt->execute([$username]);
                $user = $stmt->fetch();

                if ($user && password_verify($password, $user['password'])) {
                    if (!(int) $user['is_active']) {
                        $error = 'حساب کاربری شما هنوز فعال نشده است. منتظر تأیید مدیر باشید.';
                    } else {
                        RateLimiter::clear($username, $clientIp);

                        // A new login replaces any persistent token from an older account.
                        RememberMe::revokeCurrent();

                        session_regenerate_id(true);
                        $_SESSION['user_id'] = (int) $user['id'];
                        $_SESSION['username'] = (string) $user['username'];
                        $_SESSION['role'] = $user['role'] ?? 'user';
                        $_SESSION['user_lang'] = $user['language'] ?? 'fa';
                        $_SESSION['lang'] = $user['language'] ?? getSetting('default_language', 'fa');
                        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                        if ($rememberMe) {
                            RememberMe::issue((int) $user['id']);
                        }

                        redirect('index.php');
                    }
                } else {
                    RateLimiter::hit($username, $clientIp);
                    $error = 'نام کاربری یا رمز عبور اشتباه است.';
                }
            }
        } else {
            $error = 'لطفاً همه فیلدها را پر کنید.';
        }
    }

    $_SESSION['login_error'] = $error;
    $_SESSION['login_username'] = $username;
    $_SESSION['login_remember'] = $rememberMe;
    redirect('login.php');
}

$allow_registration = getSetting('allow_registration', '1') === '1';
$siteName = function_exists('siteName') ? siteName() : 'دفتر کار من';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ورود | <?= e($siteName) ?></title>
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

        /* Decorative floating circles */
        .auth-blob {
            position: fixed;
            border-radius: 50%;
            filter: blur(80px);
            opacity: 0.35;
            pointer-events: none;
            z-index: 0;
        }
        .auth-blob.b1 {
            width: 400px;
            height: 400px;
            background: #0d6efd;
            top: -100px;
            right: -100px;
            animation: float 20s ease-in-out infinite;
        }
        .auth-blob.b2 {
            width: 350px;
            height: 350px;
            background: #7c3aed;
            bottom: -100px;
            left: -100px;
            animation: float 25s ease-in-out infinite reverse;
        }
        .auth-blob.b3 {
            width: 250px;
            height: 250px;
            background: #0dcaf0;
            top: 40%;
            left: 30%;
            animation: float 30s ease-in-out infinite;
        }

        @keyframes float {
            0%, 100% { transform: translate(0, 0) scale(1); }
            50% { transform: translate(30px, -30px) scale(1.1); }
        }

        /* Dot pattern overlay */
        .auth-dots {
            position: fixed;
            inset: 0;
            background-image: radial-gradient(rgba(255,255,255,0.08) 1px, transparent 1px);
            background-size: 24px 24px;
            pointer-events: none;
            z-index: 1;
        }

        /* Main container */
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
            from {
                opacity: 0;
                transform: translateY(20px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        /* Branding side */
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
            top: -50px;
            right: -50px;
            width: 200px;
            height: 200px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.1);
        }

        .auth-brand::after {
            content: '';
            position: absolute;
            bottom: -80px;
            left: -80px;
            width: 250px;
            height: 250px;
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

        .auth-brand-body {
            position: relative;
            z-index: 1;
        }

        .auth-brand-body h2 {
            font-size: 2rem;
            font-weight: 800;
            line-height: 1.4;
            margin-bottom: 1rem;
        }

        .auth-brand-body p {
            color: rgba(255, 255, 255, 0.85);
            font-size: 0.95rem;
            line-height: 1.8;
            margin-bottom: 2rem;
        }

        .auth-features {
            list-style: none;
            padding: 0;
            margin: 0;
        }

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
            width: 32px;
            height: 32px;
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

        /* Form side */
        .auth-form-side {
            padding: 3rem;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .auth-form-header {
            margin-bottom: 2rem;
        }

        .auth-form-header h1 {
            font-size: 1.75rem;
            font-weight: 800;
            margin-bottom: 0.5rem;
            color: var(--auth-text);
        }

        .auth-form-header p {
            color: var(--auth-text-muted);
            font-size: 0.9rem;
            margin: 0;
        }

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

        .auth-alert i { font-size: 1.1rem; flex-shrink: 0; margin-top: 1px; }

        .auth-field {
            margin-bottom: 1.25rem;
        }

        .auth-field label {
            display: block;
            font-weight: 600;
            font-size: 0.85rem;
            margin-bottom: 0.5rem;
            color: var(--auth-text);
        }

        .auth-input-wrap {
            position: relative;
        }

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
            width: 100%;
            padding: 0.85rem 2.85rem 0.85rem 1rem;
            background: var(--auth-input-bg);
            border: 1.5px solid var(--auth-input-border);
            border-radius: 12px;
            font-size: 0.95rem;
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

        .auth-input-wrap .toggle-pass:hover {
            color: var(--auth-input-focus);
        }

        .auth-input-wrap .toggle-pass svg {
            display: block;
            width: 20px;
            height: 20px;
        }

        .auth-remember {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            margin: 0;
            color: var(--auth-text-muted);
            cursor: pointer;
            user-select: none;
        }

        .auth-remember input {
            width: 16px;
            height: 16px;
            margin: 0;
            accent-color: var(--auth-input-focus);
            cursor: pointer;
        }

        .auth-row {
            display: flex;
            justify-content: center;
            align-items: center;
            flex-wrap: wrap;
            column-gap: 1.25rem;
            row-gap: 0.65rem;
            margin-bottom: 1.5rem;
            font-size: 0.85rem;
            text-align: center;
        }

        .auth-remember {
            justify-content: center;
        }

        .auth-row a {
            color: var(--auth-input-focus);
            text-decoration: none;
            font-weight: 500;
            transition: opacity 0.2s;
        }

        .auth-row a:hover {
            opacity: 0.75;
        }

        .auth-btn {
            width: 100%;
            padding: 0.9rem 1.5rem;
            border: none;
            border-radius: 12px;
            background: linear-gradient(135deg, #0d6efd 0%, #6c11c9 100%);
            color: #fff;
            font-size: 1rem;
            font-weight: 700;
            font-family: inherit;
            cursor: pointer;
            transition: all 0.25s;
            box-shadow: 0 4px 15px rgba(13, 110, 253, 0.3);
            position: relative;
            overflow: hidden;
        }

        .auth-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(13, 110, 253, 0.45);
        }

        .auth-btn:active {
            transform: translateY(0);
        }

        .auth-divider {
            display: flex;
            align-items: center;
            gap: 1rem;
            margin: 1.5rem 0;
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
            font-size: 0.9rem;
            color: var(--auth-text-muted);
            margin-top: 1.5rem;
        }

        .auth-footer-text a {
            color: var(--auth-input-focus);
            font-weight: 600;
            text-decoration: none;
        }

        .auth-footer-text a:hover {
            text-decoration: underline;
        }

        /* Theme toggle */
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

        .auth-theme-toggle:hover {
            background: rgba(255, 255, 255, 0.2);
            transform: scale(1.05);
        }

        /* Responsive */
        
        /* Keep authentication forms visually centered across all auth pages. */
        .auth-form-header {
            text-align: center;
        }

        .auth-field > label {
            display: block;
            width: 100%;
            text-align: center;
        }

        .auth-alert {
            justify-content: center;
            align-items: center;
            text-align: center;
        }

        .auth-alert > div {
            text-align: center;
        }

        .auth-footer-text {
            width: 100%;
            text-align: center;
        }

        .auth-divider {
            justify-content: center;
            text-align: center;
        }

        @media (max-width: 900px) {
            .auth-container {
                grid-template-columns: 1fr;
                max-width: 480px;
            }
            .auth-brand {
                padding: 2rem;
            }
            .auth-brand-body h2 { font-size: 1.5rem; }
            .auth-brand-body p { display: none; }
            .auth-features { display: none; }
            .auth-brand-footer { display: none; }
            .auth-form-side {
                padding: 2rem;
            }
        }

        @media (max-width: 480px) {
            .auth-wrapper { padding: 12px; }
            .auth-container { border-radius: 20px; }
            .auth-brand { padding: 1.5rem; }
            .auth-form-side { padding: 1.5rem; }
            .auth-form-header h1 { font-size: 1.35rem; }
        }
    </style>
</head>
<body>

<!-- Decorative background -->
<div class="auth-blob b1"></div>
<div class="auth-blob b2"></div>
<div class="auth-blob b3"></div>
<div class="auth-dots"></div>

<!-- Theme toggle -->
<button type="button" class="auth-theme-toggle" id="themeToggle" title="تغییر تم">
    <i class="bi bi-moon-stars"></i>
</button>

<div class="auth-wrapper">
    <div class="auth-container">

        <!-- Branding -->
        <div class="auth-brand">
            <div class="auth-brand-logo">
                <i class="bi bi-journal-bookmark"></i>
                <span><?= e($siteName) ?></span>
            </div>

            <div class="auth-brand-body">
                <h2>به دفتر کار خودت خوش آمدی</h2>
                <p>همه‌ی کارها، یادداشت‌ها، یادآورها و عادت‌هات در یک‌جا — ساده، سریع، منظم.</p>
                <ul class="auth-features">
                    <li><i class="bi bi-check2-circle"></i> مدیریت کارها با دسته و اولویت</li>
                    <li><i class="bi bi-journal-text"></i> یادداشت‌ها با پیوست</li>
                    <li><i class="bi bi-calendar3"></i> تقویم شمسی هوشمند</li>
                    <li><i class="bi bi-fire"></i> پیگیری عادت‌های روزانه</li>
                </ul>
            </div>

            <div class="auth-brand-footer">
                © <?= jdate('Y') ?> — <?= e($siteName) ?>
            </div>
        </div>

        <!-- Form -->
        <div class="auth-form-side">
            <div class="auth-form-header">
                <h1>ورود به حساب</h1>
                <p>برای ادامه، وارد حساب کاربری خود شوید</p>
            </div>

            <?php if ($error): ?>
                <div class="auth-alert auth-alert-danger">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <div><?= e($error) ?></div>
                </div>
            <?php endif; ?>

            <form method="POST" autocomplete="on">
                <?= csrfField() ?>

                <div class="auth-field">
                    <label for="username">نام کاربری</label>
                    <div class="auth-input-wrap">
                        <input type="text" name="username" id="username" value="<?= e($username) ?>" placeholder="نام کاربری خود را وارد کنید"
                               required <?= $username === '' ? 'autofocus' : '' ?> autocomplete="username">
                        <i class="bi bi-person"></i>
                    </div>
                </div>

                <div class="auth-field">
                    <label for="password">رمز عبور</label>
                    <div class="auth-input-wrap">
                        <input type="password" name="password" id="password" placeholder="رمز عبور خود را وارد کنید"
                               required <?= $username !== '' ? 'autofocus' : '' ?> autocomplete="current-password">
                        <i class="bi bi-lock"></i>
                        <button type="button" class="toggle-pass" id="togglePass" aria-label="نمایش رمز عبور" aria-pressed="false" title="نمایش رمز">
                            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"></path>
                                <circle cx="12" cy="12" r="3"></circle>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="auth-row">
                    <label class="auth-remember" for="remember_me">
                        <input type="checkbox" name="remember_me" id="remember_me" value="1" <?= $rememberMe ? 'checked' : '' ?>>
                        <span>مرا به خاطر بسپار</span>
                    </label>
                    <a href="forgot_password.php">رمز را فراموش کردی؟</a>
                </div>

                <button type="submit" class="auth-btn">
                    <i class="bi bi-box-arrow-in-left me-1"></i> ورود به حساب
                </button>

                <?php if ($allow_registration): ?>
                    <div class="auth-divider">یا</div>
                    <div class="auth-footer-text">
                        حساب نداری؟ <a href="register.php">ثبت‌نام کن</a>
                    </div>
                <?php endif; ?>
            </form>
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
    const toggle = document.getElementById('togglePass');
    const passInput = document.getElementById('password');
    if (!toggle || !passInput) return;

    const eyeIcon = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
    const eyeOffIcon = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m3 3 18 18"></path><path d="M10.6 5.2A10.7 10.7 0 0 1 12 5c6.4 0 10 7 10 7a15.7 15.7 0 0 1-3.1 3.8"></path><path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7c1.4 0 2.7-.3 3.8-.8"></path><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path></svg>';

    toggle.addEventListener('click', function() {
        const isPass = passInput.type === 'password';
        passInput.type = isPass ? 'text' : 'password';
        toggle.innerHTML = isPass ? eyeOffIcon : eyeIcon;
        toggle.setAttribute('aria-pressed', isPass ? 'true' : 'false');
        toggle.setAttribute('aria-label', isPass ? 'پنهان کردن رمز عبور' : 'نمایش رمز عبور');
        toggle.title = isPass ? 'پنهان کردن رمز' : 'نمایش رمز';
    });
})();
</script>

</body>
</html>