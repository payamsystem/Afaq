<?php
require_once __DIR__ . '/../config.php';
requireAdmin();

$current_page = 'admin_settings';
$page_title = 'تنظیمات سیستم';
$message = '';
$error = '';

// ═══════════════════════════════════════════════════════════
// پردازش POST
// ═══════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $section = $_POST['section'] ?? 'general';

    // ─── تنظیمات عمومی ───
    if ($section === 'general') {
        $site_name = trim($_POST['site_name'] ?? '');
        $admin_email = trim($_POST['admin_email'] ?? '');
        $allow_registration = isset($_POST['allow_registration']) ? '1' : '0';
        $default_language = $_POST['default_language'] ?? 'fa';

        // اعتبارسنجی
        if ($admin_email && !filter_var($admin_email, FILTER_VALIDATE_EMAIL)) {
            $error = 'ایمیل مدیر معتبر نیست.';
        }

        // چک زبان موجود
        $langCheck = $pdo->prepare("SELECT code FROM languages WHERE code = ? AND is_active = 1");
        $langCheck->execute([$default_language]);
        if (!$langCheck->fetchColumn()) {
            $error = 'زبان پیش‌فرض معتبر نیست.';
        }

        if (!$error) {
            if ($site_name) {
                setSetting('site_name', $site_name);
                $_SESSION['site_name'] = $site_name;
            }
            setSetting('admin_email', $admin_email);
            setSetting('allow_registration', $allow_registration);
            setSetting('default_language', $default_language);
            $message = 'تنظیمات عمومی ذخیره شد.';
        }
    }

    // ─── SMTP ───
    if ($section === 'smtp') {
        setSetting('smtp_enabled', isset($_POST['smtp_enabled']) ? '1' : '0');
        setSetting('smtp_host', trim($_POST['smtp_host'] ?? ''));
        setSetting('smtp_port', (string)(int)($_POST['smtp_port'] ?? 587));
        setSetting('smtp_user', trim($_POST['smtp_user'] ?? ''));

        $secure = $_POST['smtp_secure'] ?? 'tls';
        if (!in_array($secure, ['tls', 'ssl', ''], true)) {
            $secure = 'tls';
        }
        setSetting('smtp_secure', $secure);

        setSetting('smtp_from_email', trim($_POST['smtp_from_email'] ?? ''));
        setSetting('smtp_from_name', trim($_POST['smtp_from_name'] ?? ''));

        // رمز جدید (اگه پر شده باشه)
        if (!empty($_POST['smtp_pass'])) {
            setSetting('smtp_pass', $_POST['smtp_pass']);
        }

        // پاک کردن رمز
        if (isset($_POST['clear_smtp_pass'])) {
            setSetting('smtp_pass', '');
        }

        $message = 'تنظیمات SMTP ذخیره شد.';
    }

    // ─── تست ایمیل ───
    if ($section === 'test_mail') {
        require_once __DIR__ . '/../includes/mailer.php';
        $test_to = trim($_POST['test_email'] ?? '');

        if (!$test_to || !filter_var($test_to, FILTER_VALIDATE_EMAIL)) {
            $error = 'ایمیل تست معتبر نیست.';
        } else {
            $ok = sendMail(
                $test_to,
                'تست ایمیل - ' . siteName(),
                '<p>این یک ایمیل تست است. اگر آن را دریافت کردید، تنظیمات SMTP درست کار می‌کند.</p>'
            );
            if ($ok) {
                $message = 'ایمیل تست با موفقیت ارسال شد.';
            } else {
                $error = 'ارسال ایمیل ناموفق بود. تنظیمات SMTP را بررسی کنید.';
            }
        }
    }
}

// ═══════════════════════════════════════════════════════════
// خواندن تنظیمات فعلی
// ═══════════════════════════════════════════════════════════
$site_name          = getSetting('site_name', SITE_NAME);
$admin_email        = getSetting('admin_email', '');
$allow_registration = getSetting('allow_registration', '1');
$default_language   = getSetting('default_language', 'fa');

$smtp_enabled     = getSetting('smtp_enabled', '0');
$smtp_host        = getSetting('smtp_host', '');
$smtp_port        = getSetting('smtp_port', '587');
$smtp_user        = getSetting('smtp_user', '');
$smtp_secure      = getSetting('smtp_secure', 'tls');
$smtp_from_email  = getSetting('smtp_from_email', '');
$smtp_from_name   = getSetting('smtp_from_name', siteName());
$smtp_has_pass    = getSetting('smtp_pass', '') !== '';

// زبان‌های فعال (برای dropdown)
$active_langs = $pdo->query("
    SELECT code, native_name
    FROM languages
    WHERE is_active = 1
    ORDER BY is_default DESC, name
")->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0"><i class="bi bi-sliders"></i> تنظیمات سیستم</h4>
</div>

<?php if ($message): ?>
    <div class="alert alert-success alert-dismissible fade show">
        <?= e($message) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show">
        <?= e($error) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<div class="row g-4">

    <!-- ═══════════════════════════════════════════════════
         تنظیمات عمومی
    ═══════════════════════════════════════════════════ -->
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">تنظیمات عمومی</div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="section" value="general">

                    <div class="mb-3">
                        <label class="form-label">نام سایت</label>
                        <input type="text" name="site_name" class="form-control"
                               value="<?= e($site_name) ?>" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">ایمیل مدیر</label>
                        <input type="email" name="admin_email" class="form-control"
                               value="<?= e($admin_email) ?>"
                               placeholder="admin@example.com">
                        <small class="text-muted">ایمیل اطلاع‌رسانی ثبت‌نام کاربران جدید</small>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">زبان پیش‌فرض</label>
                        <select name="default_language" class="form-select">
                            <?php foreach ($active_langs as $l): ?>
                                <option value="<?= e($l['code']) ?>"
                                    <?= $default_language === $l['code'] ? 'selected' : '' ?>>
                                    <?= e($l['native_name']) ?> (<?= e($l['code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (empty($active_langs)): ?>
                            <small class="text-danger">هیچ زبان فعالی وجود ندارد!</small>
                        <?php endif; ?>
                    </div>

                    <div class="mb-4">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="allow_registration"
                                   id="allow_reg" <?= $allow_registration === '1' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="allow_reg">
                                اجازه ثبت‌نام کاربران جدید
                            </label>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary">ذخیره</button>
                </form>
            </div>
        </div>
    </div>

    <!-- ═══════════════════════════════════════════════════
         تنظیمات SMTP
    ═══════════════════════════════════════════════════ -->
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">تنظیمات ایمیل (SMTP)</div>
            <div class="card-body">

                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="section" value="smtp">

                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="smtp_enabled"
                                   id="smtp_enabled" <?= $smtp_enabled === '1' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="smtp_enabled">فعال کردن SMTP</label>
                        </div>
                        <div class="form-text">اگر غیرفعال باشد از تابع mail() سرور استفاده می‌شود.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">SMTP Host</label>
                        <input type="text" name="smtp_host" class="form-control"
                               placeholder="smtp.gmail.com"
                               value="<?= e($smtp_host) ?>">
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label">پورت</label>
                            <input type="number" name="smtp_port" class="form-control"
                                   value="<?= e($smtp_port) ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label">امنیت</label>
                            <select name="smtp_secure" class="form-select">
                                <option value="tls" <?= $smtp_secure === 'tls' ? 'selected' : '' ?>>TLS</option>
                                <option value="ssl" <?= $smtp_secure === 'ssl' ? 'selected' : '' ?>>SSL</option>
                                <option value=""    <?= $smtp_secure === ''    ? 'selected' : '' ?>>بدون</option>
                            </select>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">نام کاربری SMTP</label>
                        <input type="text" name="smtp_user" class="form-control"
                               value="<?= e($smtp_user) ?>" autocomplete="off">
                    </div>

                    <div class="mb-3">
                        <label class="form-label">رمز عبور SMTP</label>
                        <input type="password" name="smtp_pass" class="form-control"
                               placeholder="<?= $smtp_has_pass ? 'تنظیم شده — خالی = بدون تغییر' : 'تنظیم نشده' ?>"
                               autocomplete="new-password">
                        <?php if ($smtp_has_pass): ?>
                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" name="clear_smtp_pass"
                                       id="clear_pass" value="1">
                                <label class="form-check-label text-danger" for="clear_pass">
                                    پاک کردن رمز فعلی
                                </label>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">ایمیل فرستنده</label>
                        <input type="email" name="smtp_from_email" class="form-control"
                               value="<?= e($smtp_from_email) ?>">
                    </div>

                    <div class="mb-3">
                        <label class="form-label">نام فرستنده</label>
                        <input type="text" name="smtp_from_name" class="form-control"
                               value="<?= e($smtp_from_name) ?>">
                    </div>

                    <button type="submit" class="btn btn-primary">ذخیره SMTP</button>
                </form>

                <hr>

                <!-- تست ایمیل -->
                <form method="POST" class="mt-3">
                    <?= csrfField() ?>
                    <input type="hidden" name="section" value="test_mail">

                    <label class="form-label">ارسال ایمیل تست</label>
                    <div class="input-group">
                        <input type="email" name="test_email" class="form-control"
                               placeholder="ایمیل شما"
                               value="<?= e($admin_email) ?>">
                        <button type="submit" class="btn btn-outline-secondary">ارسال تست</button>
                    </div>
                    <small class="text-muted d-block mt-2">
                        پیام خطا (اگه ارسال نشد) در error_log سرور ذخیره می‌شود.
                    </small>
                </form>

            </div>
        </div>
    </div>

</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>