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
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css" rel="stylesheet">

    <style>
        :root {
            --auth-bg-1: #0f172a; --auth-bg-2: #1e3a8a; --auth-bg-3: #4c1d95;
            --auth-card-bg: rgba(255,255,255,0.95); --auth-card-border: rgba(255,255,255,0.3);
            --auth-text: #0f172a; --auth-text-muted: #64748b;
            --auth-input-bg: #f8fafc; --auth-input-border: #e2e8f0; --auth-input-focus: #0d6efd;
        }
        [data-bs-theme="dark"] {
            --auth-card-bg: rgba(30,41,59,0.85); --auth-card-border: rgba(255,255,255,0.1);
            --auth-text: #f1f5f9; --auth-text-muted: #94a3b8;
            --auth-input-bg: #0f172a; --auth-input-border: #334155;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; font-family: Vazirmatn, Tahoma, sans-serif; min-height: 100vh;
            background: linear-gradient(135deg, var(--auth-bg-1), var(--auth-bg-2), var(--auth-bg-3));
            background-size: 200% 200%; animation: authGradient 15s ease infinite;
            color: var(--auth-text); overflow-x: hidden; position: relative;
        }
        @keyframes authGradient { 0%,100%{background-position:0% 50%} 50%{background-position:100% 50%} }
        .auth-blob { position: fixed; border-radius: 50%; filter: blur(80px); opacity: .35; pointer-events: none; z-index: 0; }
        .b1 { width:400px; height:400px; background:#0d6efd; top:-100px; right:-100px; animation: float 20s ease-in-out infinite; }
        .b2 { width:350px; height:350px; background:#7c3aed; bottom:-100px; left:-100px; animation: float 25s ease-in-out infinite reverse; }
        .b3 { width:250px; height:250px; background:#0dcaf0; top:40%; left:30%; animation: float 30s ease-in-out infinite; }
        @keyframes float { 0%,100%{transform:translate(0,0) scale(1)} 50%{transform:translate(30px,-30px) scale(1.1)} }
        .auth-dots { position: fixed; inset: 0; background-image: radial-gradient(rgba(255,255,255,.08) 1px, transparent 1px); background-size: 24px 24px; pointer-events: none; z-index: 1; }
        .auth-wrapper { position: relative; z-index: 2; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .auth-container {
            display: grid; grid-template-columns: 1fr 1fr; width: 100%; max-width: 1100px;
            background: var(--auth-card-bg); backdrop-filter: blur(20px);
            border-radius: 24px; overflow: hidden; box-shadow: 0 30px 80px rgba(0,0,0,.3);
            border: 1px solid var(--auth-card-border); animation: authCardIn .5s cubic-bezier(.4,0,.2,1);
        }
        @keyframes authCardIn { from{opacity:0;transform:translateY(20px) scale(.98)} to{opacity:1;transform:translateY(0) scale(1)} }
        .auth-brand {
            background: linear-gradient(135deg, #198754 0%, #0dcaf0 100%);
            padding: 3rem; color: #fff; display: flex; flex-direction: column; justify-content: space-between;
            position: relative; overflow: hidden;
        }
        .auth-brand::before { content:''; position:absolute; top:-50px; right:-50px; width:200px; height:200px; border-radius:50%; background:rgba(255,255,255,.1); }
        .auth-brand::after { content:''; position:absolute; bottom:-80px; left:-80px; width:250px; height:250px; border-radius:50%; background:rgba(255,255,255,.08); }
        .auth-brand-logo { font-size: 1.5rem; font-weight: 800; display: flex; align-items: center; gap: .6rem; position: relative; z-index: 1; }
        .auth-brand-logo i { font-size: 1.8rem; background: rgba(255,255,255,.2); padding: .5rem; border-radius: 12px; }
        .auth-brand-body { position: relative; z-index: 1; }
        .auth-brand-body h2 { font-size: 1.85rem; font-weight: 800; line-height: 1.4; margin-bottom: 1rem; }
        .auth-brand-body p { color: rgba(255,255,255,.9); font-size: .95rem; line-height: 1.8; }
        .auth-brand-footer { position: relative; z-index: 1; font-size: .8rem; color: rgba(255,255,255,.7); }
        .auth-form-side { padding: 3rem; display: flex; flex-direction: column; justify-content: center; }
        .auth-form-header { margin-bottom: 2rem; }
        .auth-form-header h1 { font-size: 1.65rem; font-weight: 800; margin-bottom: .5rem; color: var(--auth-text); }
        .auth-form-header p { color: var(--auth-text-muted); font-size: .9rem; margin: 0; }
        .auth-form-header p code { background: var(--auth-input-bg); padding: 2px 8px; border-radius: 6px; font-size: .85rem; }
        .auth-alert {
            padding: .85rem 1rem; border-radius: 12px; font-size: .88rem; margin-bottom: 1.25rem;
            display: flex; align-items: flex-start; gap: .6rem; animation: alertIn .3s ease;
        }
        @keyframes alertIn { from{opacity:0;transform:translateY(-5px)} to{opacity:1;transform:translateY(0)} }
        .auth-alert-danger { background: rgba(220,53,69,.1); color: #dc3545; border: 1px solid rgba(220,53,69,.2); }
        .auth-alert-success { background: rgba(25,135,84,.1); color: #198754; border: 1px solid rgba(25,135,84,.2); }
        .auth-alert-warning { background: rgba(255,193,7,.1); color: #b8860b; border: 1px solid rgba(255,193,7,.3); }
        .auth-field { margin-bottom: 1.25rem; }
        .auth-field label { display: block; font-weight: 600; font-size: .85rem; margin-bottom: .5rem; color: var(--auth-text); }
        .auth-input-wrap { position: relative; }
        .auth-input-wrap i { position: absolute; right: 1rem; top: 50%; transform: translateY(-50%); color: var(--auth-text-muted); font-size: 1.05rem; pointer-events: none; transition: color .2s; }
        .auth-input-wrap input {
            width: 100%; padding: .85rem 2.85rem .85rem 1rem;
            background: var(--auth-input-bg); border: 1.5px solid var(--auth-input-border);
            border-radius: 12px; font-size: .95rem; color: var(--auth-text); font-family: inherit;
            transition: all .2s; outline: none;
        }
        .auth-input-wrap input:focus { border-color: var(--auth-input-focus); background: var(--auth-card-bg); box-shadow: 0 0 0 4px rgba(13,110,253,.12); }
        .auth-input-wrap input:focus + i, .auth-input-wrap input:not(:placeholder-shown) + i { color: var(--auth-input-focus); }
        .auth-input-wrap .toggle-pass {
            position: absolute; left: .75rem; top: 50%; transform: translateY(-50%);
            background: none; border: none; color: var(--auth-text-muted); cursor: pointer;
            padding: .25rem; pointer-events: auto; font-size: 1.05rem; transition: color .2s;
        }
        .auth-input-wrap .toggle-pass:hover { color: var(--auth-input-focus); }
        .auth-btn {
            width: 100%; padding: .9rem 1.5rem; border: none; border-radius: 12px;
            background: linear-gradient(135deg, #198754 0%, #0dcaf0 100%);
            color: #fff; font-size: 1rem; font-weight: 700; font-family: inherit; cursor: pointer;
            transition: all .25s; box-shadow: 0 4px 15px rgba(25,135,84,.3);
        }
        .auth-btn:hover { transform: translateY(-2px); box-shadow: 0 8px 25px rgba(25,135,84,.45); }
        .auth-divider { display: flex; align-items: center; gap: 1rem; margin: 1.5rem 0; color: var(--auth-text-muted); font-size: .8rem; }
        .auth-divider::before, .auth-divider::after { content: ''; flex: 1; height: 1px; background: var(--auth-input-border); }
        .auth-footer-text { text-align: center; font-size: .9rem; color: var(--auth-text-muted); }
        .auth-footer-text a { color: var(--auth-input-focus); font-weight: 600; text-decoration: none; }
        .auth-footer-text a:hover { text-decoration: underline; }
        .auth-theme-toggle {
            position: fixed; top: 20px; left: 20px; z-index: 10; width: 44px; height: 44px;
            border-radius: 50%; border: 1px solid rgba(255,255,255,.2);
            background: rgba(255,255,255,.1); backdrop-filter: blur(10px); color: #fff;
            cursor: pointer; display: flex; align-items: center; justify-content: center;
            font-size: 1.15rem; transition: all .2s;
        }
        .auth-theme-toggle:hover { background: rgba(255,255,255,.2); transform: scale(1.05); }
        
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
            .auth-container { grid-template-columns: 1fr; max-width: 480px; }
            .auth-brand { padding: 2rem; }
            .auth-brand-body h2 { font-size: 1.4rem; }
            .auth-brand-body p, .auth-brand-footer { display: none; }
            .auth-form-side { padding: 2rem; }
        }
        @media (max-width: 480px) {
            .auth-wrapper { padding: 12px; }
            .auth-brand { padding: 1.5rem; }
            .auth-form-side { padding: 1.5rem; }
        }
    </style>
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
                <i class="bi bi-shield-check"></i>
                <span><?= e($siteName) ?></span>
            </div>
            <div class="auth-brand-body">
                <h2>رمز جدید، شروع تازه</h2>
                <p>یه رمز قوی انتخاب کن و دوباره به حساب کاربری خودت دسترسی پیدا کن.</p>
            </div>
            <div class="auth-brand-footer">
                © <?= jdate('Y') ?> — <?= e($siteName) ?>
            </div>
        </div>

        <div class="auth-form-side">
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

</body>
</html>