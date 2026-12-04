<?php
require_once 'config.php';
requireLogin();

$current_page = 'profile';
$page_title = 'پروفایل';
$message = '';
$error = '';
$uid = currentUserId();

// ═══════════════════════════════════════════════════════════
// پردازش POST
// ═══════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $action = $_POST['action'] ?? '';

    // ─── اطلاعات پروفایل ───
    if ($action === 'profile') {
        $full_name = trim($_POST['full_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $gender = $_POST['gender'] ?? null;
        $country = trim($_POST['country'] ?? '');
        $language = $_POST['language'] ?? 'fa';

        if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'ایمیل معتبر نیست.';
        } else {
            if ($email) {
                $check = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
                $check->execute([$email, $uid]);
                if ($check->fetch()) {
                    $error = 'این ایمیل قبلاً استفاده شده است.';
                }
            }

            if (!$error) {
                $pdo->prepare("UPDATE users SET full_name=?, email=?, gender=?, country=?, language=? WHERE id=?")
                    ->execute([$full_name, $email, $gender ?: null, $country, $language, $uid]);
                $message = 'اطلاعات پروفایل ذخیره شد.';
            }
        }
    }

    // ─── تغییر رمز ───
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
                $stmt->execute([$uid]);
                $user = $stmt->fetch();

                if (!$user || !password_verify($current_pass, $user['password'])) {
                    $pdo->rollBack();
                    $error = 'رمز عبور فعلی اشتباه است.';
                } else {
                    $hash = password_hash($new_pass, PASSWORD_DEFAULT);
                    $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")
                        ->execute([$hash, $uid]);

                    // Password changes revoke all persistent login tokens.
                    RememberMe::revokeAll($uid);

                    // Revoke outstanding recovery links in the same transaction.
                    // لینک‌های بازیابی قبلی باید هم‌زمان با تغییر رمز باطل شوند.
                    $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?")
                        ->execute([$uid]);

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

// ═══════════════════════════════════════════════════════════
// خواندن اطلاعات کاربر
// ═══════════════════════════════════════════════════════════
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$uid]);
$user = $stmt->fetch();

// ─── آمار ───
$stmt = $pdo->prepare("SELECT COUNT(*) FROM items WHERE user_id = ? AND deleted_at IS NULL");
$stmt->execute([$uid]);
$countItems = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM contacts WHERE user_id = ?");
$stmt->execute([$uid]);
$countContacts = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM items WHERE user_id = ? AND item_type='habit' AND deleted_at IS NULL");
$stmt->execute([$uid]);
$countHabits = (int)$stmt->fetchColumn();

$memberSince = formatDate($user['created_at']);

// ─── Avatar ───
function avatarColor(string $name): string {
    $colors = ['primary', 'success', 'warning', 'info', 'danger', 'secondary', 'purple', 'pink', 'teal', 'orange'];
    return $colors[abs(crc32($name)) % count($colors)];
}

$displayName = $user['full_name'] ?: $user['username'];
$initial = mb_strtoupper(mb_substr($displayName, 0, 1));
$avatarCol = avatarColor($displayName);

$genderLabel = match($user['gender'] ?? '') {
    'male'   => 'مرد',
    'female' => 'زن',
    'other'  => 'سایر',
    default  => '—',
};

require_once 'includes/header.php';
?>

<!-- ═══════════════════════════════════════════════════════════
     Header
═══════════════════════════════════════════════════════════ -->
<div class="pf-header">
    <div class="pf-header-body">
        <div class="pf-header-avatar"><?= e($initial) ?></div>
        <div class="pf-header-info">
            <h4 class="pf-header-name"><?= e($displayName) ?></h4>
            <div class="pf-header-username">
                <i class="bi bi-at"></i> <?= e($user['username']) ?>
                <?php if ($user['role'] === 'admin'): ?>
                    <span class="badge bg-warning text-dark">
                        <i class="bi bi-shield-check"></i> ادمین
                    </span>
                <?php endif; ?>
                <?php if ($user['is_active']): ?>
                    <span class="badge bg-success">
                        <i class="bi bi-check-circle"></i> فعال
                    </span>
                <?php else: ?>
                    <span class="badge bg-secondary">
                        <i class="bi bi-pause-circle"></i> غیرفعال
                    </span>
                <?php endif; ?>
            </div>
            <div class="pf-header-meta">
                <?php if ($user['email']): ?>
                    <span><i class="bi bi-envelope"></i> <?= e($user['email']) ?></span>
                <?php endif; ?>
                <span><i class="bi bi-calendar-check"></i> عضو از <?= e($memberSince) ?></span>
            </div>
        </div>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success alert-dismissible fade show">
        <i class="bi bi-check-circle-fill me-2"></i>
        <?= e($message) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show">
        <i class="bi bi-exclamation-triangle-fill me-2"></i>
        <?= e($error) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Stat cards
═══════════════════════════════════════════════════════════ -->
<div class="row g-2 mb-4">
    <div class="col-6 col-md-3">
        <div class="pf-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon primary mx-auto"><i class="bi bi-collection"></i></div>
                    <div class="stat-number text-primary"><?= $countItems ?></div>
                    <small class="text-muted">آیتم‌ها</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="pf-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon success mx-auto"><i class="bi bi-people"></i></div>
                    <div class="stat-number text-success"><?= $countContacts ?></div>
                    <small class="text-muted">مخاطبین</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="pf-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon warning mx-auto"><i class="bi bi-fire"></i></div>
                    <div class="stat-number text-warning"><?= $countHabits ?></div>
                    <small class="text-muted">عادت‌ها</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="pf-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon info mx-auto"><i class="bi bi-shield-check"></i></div>
                    <div class="stat-number text-info">
                        <?= $user['role'] === 'admin' ? 'ادمین' : 'کاربر' ?>
                    </div>
                    <small class="text-muted">نقش</small>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Main grid
═══════════════════════════════════════════════════════════ -->
<div class="row g-4">

    <!-- ─── اطلاعات شخصی ─── -->
    <div class="col-lg-7">
        <div class="pf-card">
            <div class="pf-card-header">
                <div class="pf-card-header-icon primary">
                    <i class="bi bi-person-gear"></i>
                </div>
                <h6>اطلاعات شخصی</h6>
            </div>
            <div class="pf-card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="profile">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="pf-field">
                                <label>نام کاربری</label>
                                <input type="text" class="form-control" value="<?= e($user['username'] ?? '') ?>" disabled>
                                <small class="text-muted">قابل تغییر نیست</small>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="pf-field">
                                <label>نام کامل</label>
                                <input type="text" name="full_name" class="form-control"
                                       value="<?= e($user['full_name'] ?? '') ?>"
                                       placeholder="نام و نام خانوادگی">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="pf-field">
                                <label>ایمیل</label>
                                <input type="email" name="email" class="form-control" dir="ltr"
                                       value="<?= e($user['email'] ?? '') ?>"
                                       placeholder="you@example.com">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="pf-field">
                                <label>جنسیت</label>
                                <select name="gender" class="form-select">
                                    <option value="">—</option>
                                    <option value="male"   <?= ($user['gender'] ?? '') === 'male'   ? 'selected' : '' ?>>مرد</option>
                                    <option value="female" <?= ($user['gender'] ?? '') === 'female' ? 'selected' : '' ?>>زن</option>
                                    <option value="other"  <?= ($user['gender'] ?? '') === 'other'  ? 'selected' : '' ?>>سایر</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="pf-field">
                                <label>کشور</label>
                                <input type="text" name="country" class="form-control"
                                       value="<?= e($user['country'] ?? '') ?>"
                                       placeholder="مثلاً: ایران">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="pf-field">
                                <label>زبان</label>
                                <select name="language" class="form-select">
                                    <option value="fa" <?= ($user['language'] ?? 'fa') === 'fa' ? 'selected' : '' ?>>فارسی</option>
                                    <option value="en" <?= ($user['language'] ?? '') === 'en' ? 'selected' : '' ?>>English</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex justify-content-end mt-3">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check2"></i> ذخیره اطلاعات
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ─── تغییر رمز + اطلاعات ─── -->
    <div class="col-lg-5">

        <!-- تغییر رمز -->
        <div class="pf-card mb-4">
            <div class="pf-card-header">
                <div class="pf-card-header-icon danger">
                    <i class="bi bi-shield-lock"></i>
                </div>
                <h6>تغییر رمز عبور</h6>
            </div>
            <div class="pf-card-body">
                <form method="POST" id="passwordForm">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="password">

                    <div class="pf-field">
                        <label>رمز فعلی *</label>
                        <input type="password" name="current_password" class="form-control"
                               required autocomplete="current-password">
                    </div>

                    <div class="pf-field">
                        <label>رمز جدید *</label>
                        <input type="password" name="new_password" id="newPassword" class="form-control"
                               required minlength="8" autocomplete="new-password">
                        <small class="text-muted">حداقل ۸ کاراکتر</small>

                        <div class="pf-strength">
                            <div class="pf-strength-seg" data-seg="1"></div>
                            <div class="pf-strength-seg" data-seg="2"></div>
                            <div class="pf-strength-seg" data-seg="3"></div>
                            <div class="pf-strength-seg" data-seg="4"></div>
                        </div>
                        <div class="pf-strength-text" id="strengthText"></div>
                    </div>

                    <div class="pf-field">
                        <label>تکرار رمز جدید *</label>
                        <input type="password" name="confirm_password" id="confirmPassword" class="form-control"
                               required minlength="8" autocomplete="new-password">
                        <small class="text-danger d-none" id="matchError">رمزها یکسان نیستند</small>
                    </div>

                    <button type="submit" class="btn btn-danger w-100">
                        <i class="bi bi-shield-check"></i> تغییر رمز
                    </button>
                </form>
            </div>
        </div>

        <!-- اطلاعات حساب -->
        <div class="pf-card">
            <div class="pf-card-header">
                <div class="pf-card-header-icon primary">
                    <i class="bi bi-info-circle"></i>
                </div>
                <h6>اطلاعات حساب</h6>
            </div>
            <div class="pf-card-body">
                <div class="pf-info-row">
                    <span class="label"><i class="bi bi-person"></i> نام کاربری</span>
                    <span class="value"><?= e($user['username']) ?></span>
                </div>
                <div class="pf-info-row">
                    <span class="label"><i class="bi bi-shield"></i> نقش</span>
                    <span class="value"><?= $user['role'] === 'admin' ? 'ادمین' : 'کاربر' ?></span>
                </div>
                <div class="pf-info-row">
                    <span class="label"><i class="bi bi-gender-ambiguous"></i> جنسیت</span>
                    <span class="value"><?= e($genderLabel) ?></span>
                </div>
                <div class="pf-info-row">
                    <span class="label"><i class="bi bi-calendar"></i> تاریخ عضویت</span>
                    <span class="value"><?= e($memberSince) ?></span>
                </div>
                <div class="pf-info-row">
                    <span class="label"><i class="bi bi-clock-history"></i> آخرین به‌روزرسانی</span>
                    <span class="value"><?= formatDate($user['updated_at']) ?></span>
                </div>
            </div>
        </div>

    </div>

</div>

<?php require_once 'includes/footer.php'; ?>