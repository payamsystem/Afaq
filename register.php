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
            <div class="auth-form-avatar" aria-hidden="true"></div>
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