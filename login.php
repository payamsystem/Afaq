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
    <link rel="stylesheet" href="assets/vendor/bootstrap.rtl.min.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons.min.css">
    <link href="assets/vendor/vazirmatn.css" rel="stylesheet">

    
    <link rel="stylesheet" href="auth-modern.css?v=5">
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
                <h2>به آفاق خوش آمدید</h2>
                <p>با یک حساب کاربری، دنیای برنامه‌ریزی و مدیریت را در اختیار داشته باشید.</p>
                <ul class="auth-features">
                    <li><i class="bi bi-shield-check"></i> امن و مطمئن</li>
                    <li><i class="bi bi-lightning-charge"></i> سریع و کارآمد</li>
                    <li><i class="bi bi-headset"></i> پشتیبانی حرفه‌ای</li>
                </ul>
            </div>

            <div class="auth-brand-footer">
                © <?= jdate('Y') ?> — <?= e($siteName) ?>
            </div>
        </div>

        <!-- Form -->
        <div class="auth-form-side">
            <div class="auth-form-avatar" aria-hidden="true"></div>
            <div class="auth-form-header">
                <h1>ورود به حساب</h1>
                <p>برای ادامه، نام کاربری و رمز عبور خود را وارد کنید.</p>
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
                    <a href="forgot_password.php">رمز را فراموش کرده‌اید؟</a>
                </div>

                <button type="submit" class="auth-btn">
                    ورود
                </button>

                <?php if ($allow_registration): ?>
                    <div class="auth-divider">یا</div>
                    <div class="auth-footer-text">
                        <a href="register.php" class="auth-register-link">ساخت حساب کاربری جدید</a>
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