<?php
require_once 'config.php';
requireLogin();
requireModule('settings');

$current_page = 'settings';
$page_title = 'تنظیمات';
$message = '';
$error = '';

// شهرهای آماده (فقط برای ادمین)
$cities = [
    'تهران'    => ['35.69', '51.39'],
    'مشهد'     => ['36.30', '59.60'],
    'اصفهان'   => ['32.65', '51.68'],
    'شیراز'    => ['29.61', '52.53'],
    'تبریز'    => ['38.08', '46.29'],
    'کرج'      => ['35.84', '50.94'],
    'اهواز'    => ['31.32', '48.69'],
    'قم'       => ['34.64', '50.88'],
    'رشت'      => ['37.28', '49.59'],
    'کرمان'    => ['30.28', '57.08'],
    'یزد'      => ['31.90', '54.37'],
    'ارومیه'   => ['37.55', '45.07'],
    'زاهدان'   => ['29.50', '60.86'],
    'همدان'    => ['34.80', '48.51'],
    'کرمانشاه' => ['34.31', '47.06'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $action = $_POST['action'] ?? '';

    // ─── تنظیمات عمومی (فقط ادمین) ───
    if ($action === 'general') {
        if (!isAdmin()) {
            http_response_code(403);
            exit('دسترسی ندارید.');
        }

        $site_name = trim($_POST['site_name'] ?? '');
        $weather_city = $_POST['weather_city'] ?? 'تهران';

        if ($site_name) {
            setSetting('site_name', $site_name);
            $_SESSION['site_name'] = $site_name;
        }

        if (isset($cities[$weather_city])) {
            setSetting('weather_city', $weather_city);
            setSetting('weather_lat', $cities[$weather_city][0]);
            setSetting('weather_lon', $cities[$weather_city][1]);
        }

        $message = 'تنظیمات ذخیره شد.';
    }

    // ─── تغییر رمز (همه‌ی کاربران) ───
    if ($action === 'password') {
        $current_pass = $_POST['current_password'] ?? '';
        $new_pass = $_POST['new_password'] ?? '';
        $confirm_pass = $_POST['confirm_password'] ?? '';

        if (!$current_pass || !$new_pass || !$confirm_pass) {
            $error = 'لطفاً همه فیلدهای رمز را پر کنید.';
        } elseif ($new_pass !== $confirm_pass) {
            $error = 'رمز جدید و تکرار آن یکسان نیستند.';
        } elseif (strlen($new_pass) < 8) {
            $error = 'رمز عبور باید حداقل ۸ کاراکتر باشد.';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ? FOR UPDATE");
                $stmt->execute([currentUserId()]);
                $user = $stmt->fetch();

                if (!$user || !password_verify($current_pass, $user['password'])) {
                    $pdo->rollBack();
                    $error = 'رمز عبور فعلی اشتباه است.';
                } else {
                    $hash = password_hash($new_pass, PASSWORD_DEFAULT);
                    $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")
                        ->execute([$hash, currentUserId()]);

                    // Revoke outstanding recovery links in the same transaction.
                    // لینک‌های بازیابی قبلی باید هم‌زمان با تغییر رمز باطل شوند.
                    $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?")
                        ->execute([currentUserId()]);

                    $pdo->commit();
                    $message = 'رمز عبور با موفقیت تغییر کرد.';
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Self-service password change failed: ' . $exception->getMessage());
                $error = 'تغییر رمز عبور انجام نشد. دوباره تلاش کنید.';
            }
        }
    }
}

$site_name = getSetting('site_name', SITE_NAME);
$weather_city = getSetting('weather_city', 'تهران');

require_once 'includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0"><i class="bi bi-gear"></i> تنظیمات</h4>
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

    <?php if (isAdmin()): ?>
    <!-- تنظیمات عمومی — فقط ادمین -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                تنظیمات عمومی
                <span class="badge bg-danger ms-2">فقط ادمین</span>
            </div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="general">
                    <div class="mb-3">
                        <label class="form-label">نام سایت</label>
                        <input type="text" name="site_name" class="form-control"
                               value="<?= e($site_name) ?>" required>
                        <small class="text-muted">این نام در منو و عنوان صفحات نمایش داده می‌شود.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">شهر برای نمایش آب‌وهوا</label>
                        <select name="weather_city" class="form-select">
                            <?php foreach ($cities as $name => $coords): ?>
                                <option value="<?= e($name) ?>" <?= $weather_city === $name ? 'selected' : '' ?>>
                                    <?= e($name) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary">ذخیره تنظیمات</button>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- تغییر رمز -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">تغییر رمز عبور</div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="password">
                    <div class="mb-3">
                        <label class="form-label">رمز عبور فعلی</label>
                        <input type="password" name="current_password" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">رمز عبور جدید</label>
                        <input type="password" name="new_password" class="form-control" required minlength="8">
                        <small class="text-muted">حداقل ۸ کاراکتر</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">تکرار رمز جدید</label>
                        <input type="password" name="confirm_password" class="form-control" required minlength="8">
                    </div>
                    <button type="submit" class="btn btn-primary">تغییر رمز</button>
                </form>
            </div>
        </div>
    </div>

    <!-- اطلاعات حساب -->
    <div class="col-12">
        <div class="card">
            <div class="card-header">اطلاعات حساب</div>
            <div class="card-body">
                <p class="mb-1"><strong>نام کاربری:</strong> <?= e($_SESSION['username']) ?></p>
                <p class="mb-1"><strong>نقش:</strong> <?= isAdmin() ? 'ادمین' : 'کاربر' ?></p>
                <p class="mb-1"><strong>تاریخ امروز:</strong> <?= jdate('l j F Y') ?></p>
                <p class="mb-0 text-muted small">نسخه داشبورد شخصی</p>
            </div>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>