<?php
require_once 'config.php';

// Recovery tokens are sensitive URL credentials: never expose them via referrers or caches.
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

if (isLoggedIn()) {
    redirect('index.php');
}

$error = '';
$success = '';
$valid = false;
$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));

if ($token !== '' && preg_match('/\\A[a-f0-9]{64}\\z/i', $token) === 1) {
    $stmt = $pdo->prepare(
        "SELECT pr.user_id, u.username
         FROM password_resets pr
         JOIN users u ON u.id = pr.user_id
         WHERE pr.token = ? AND pr.expires_at > NOW()
         LIMIT 1"
    );
    $stmt->execute([$token]);
    $row = $stmt->fetch();

    if ($row) {
        $valid = true;
        $user_id = (int) $row['user_id'];
        $username = (string) $row['username'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyCsrf()) {
    http_response_code(403);
    $error = 'درخواست نامعتبر است. صفحه را تازه‌سازی کنید.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $valid) {
    $password = (string) ($_POST['password'] ?? '');
    $confirm  = (string) ($_POST['confirm_password'] ?? '');

    if (strlen($password) < 8) {
        $error = 'رمز عبور باید حداقل ۸ کاراکتر باشد.';
    } elseif ($password !== $confirm) {
        $error = 'رمز و تکرار آن یکسان نیستند.';
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);

        try {
            // Use the same lock order as self-service/admin password changes:
            // user row first, then reset-token rows. This avoids a user/token lock cycle.
            // ترتیب قفل‌گذاری با تغییر رمز کاربر و مدیر یکسان است: ابتدا کاربر، سپس توکن.
            $pdo->beginTransaction();

            $userLock = $pdo->prepare("SELECT id FROM users WHERE id = ? LIMIT 1 FOR UPDATE");
            $userLock->execute([$user_id]);
            $lockedUserId = $userLock->fetchColumn();

            $lockedTokenUserId = false;
            if ($lockedUserId !== false) {
                // Re-check and lock the exact token inside the transaction.
                $tokenLock = $pdo->prepare(
                    "SELECT user_id
                     FROM password_resets
                     WHERE token = ? AND user_id = ? AND expires_at > NOW()
                     LIMIT 1
                     FOR UPDATE"
                );
                $tokenLock->execute([$token, $user_id]);
                $lockedTokenUserId = $tokenLock->fetchColumn();
            }

            if ($lockedUserId === false || $lockedTokenUserId === false) {
                $pdo->rollBack();
                $valid = false;
                $error = 'لینک بازیابی نامعتبر یا منقضی شده است. دوباره درخواست بازیابی بدهید.';
            } else {
                $update = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
                $update->execute([$hash, (int) $lockedUserId]);

                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('Password reset user update did not affect exactly one row.');
                }

                // Password recovery invalidates every persistent login token.
                RememberMe::revokeAll((int) $lockedUserId);

                // Consume every outstanding reset link for this account.
                $delete = $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?");
                $delete->execute([(int) $lockedUserId]);

                $pdo->commit();
                $success = 'رمز عبور با موفقیت تغییر کرد. حالا می‌توانید وارد شوید.';
                $valid = false;
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Password reset transaction failed: ' . $exception->getMessage());
            $valid = false;
            $error = 'در تغییر رمز عبور خطایی رخ داد. لطفاً دوباره لینک بازیابی درخواست کنید.';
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
    <title>تنظیم رمز جدید | <?= e($siteName) ?></title>
    <link rel="stylesheet" href="assets/vendor/bootstrap.rtl.min.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons.min.css">
    <link href="assets/vendor/vazirmatn.css" rel="stylesheet">

    
    <link rel="stylesheet" href="auth-modern.css?v=6">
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

        

        <div class="auth-form-side">
            <div class="auth-form-avatar" aria-hidden="true"></div>
            <div class="auth-form-header">
                <h1>تنظیم رمز جدید</h1>
                <?php if ($valid): ?>
                    <p>کاربر: <code><?= e($username) ?></code></p>
                <?php endif; ?>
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
                    <i class="bi bi-box-arrow-in-left me-1"></i> ورود به حساب
                </a>
            <?php elseif (!$valid): ?>
                <div class="auth-alert auth-alert-warning">
                    <i class="bi bi-exclamation-circle-fill"></i>
                    <div>لینک نامعتبر یا منقضی شده است.</div>
                </div>
                <a href="forgot_password.php" class="auth-btn" style="display:block;text-align:center;text-decoration:none;">
                    <i class="bi bi-arrow-clockwise me-1"></i> درخواست مجدد
                </a>
            <?php else: ?>
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="token" value="<?= e($token) ?>">

                    <div class="auth-field">
                        <label for="password">رمز عبور جدید</label>
                        <div class="auth-input-wrap">
                            <input type="password" name="password" id="password" placeholder="حداقل ۸ کاراکتر" required minlength="8" autocomplete="new-password">
                            <i class="bi bi-lock"></i>
                            <button type="button" class="toggle-pass" data-target="password" tabindex="-1" title="نمایش رمز">
                                <i class="bi bi-eye"></i>
                            </button>
                        </div>
                    </div>

                    <div class="auth-field">
                        <label for="confirm_password">تکرار رمز جدید</label>
                        <div class="auth-input-wrap">
                            <input type="password" name="confirm_password" id="confirm_password" placeholder="همان رمز بالا" required minlength="8" autocomplete="new-password">
                            <i class="bi bi-lock-fill"></i>
                            <button type="button" class="toggle-pass" data-target="confirm_password" tabindex="-1" title="نمایش رمز">
                                <i class="bi bi-eye"></i>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="auth-btn">
                        <i class="bi bi-check2-circle me-1"></i> ذخیره رمز جدید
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

document.querySelectorAll('.toggle-pass').forEach(function(btn){
    btn.addEventListener('click', function(){
        const tgt = document.getElementById(btn.dataset.target);
        if(!tgt) return;
        const isPass = tgt.type === 'password';
        tgt.type = isPass ? 'text' : 'password';
        btn.innerHTML = isPass ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
    });
});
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
<script src="auth-motion.js?v=1" defer></script>
</body>
</html>