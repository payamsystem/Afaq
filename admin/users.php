<?php
require_once __DIR__ . '/../config.php';
requireAdmin();

$current_page = 'admin_users';
$page_title = 'مدیریت کاربران';
$message = '';
$error = '';

// ═══════════════════════════════════════════════════════════
// POST
// ═══════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    // ─── حذف ───
    if ($action === 'delete') {
        if ($id === currentUserId()) {
            $error = 'نمی‌توانید خودتان را حذف کنید.';
        } else {
            $stmt = $pdo->prepare("SELECT role, username FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $target = $stmt->fetch();

            if (!$target) {
                $error = 'کاربر یافت نشد.';
            } elseif ($target['role'] === 'admin') {
                $error = 'کاربران ادمین را نمی‌توان حذف کرد.';
            } else {
                try {
                    $pdo->beginTransaction();

                    $attStmt = $pdo->prepare("SELECT attachment FROM items WHERE user_id = ? AND attachment IS NOT NULL");
                    $attStmt->execute([$id]);
                    $attachments = $attStmt->fetchAll(PDO::FETCH_COLUMN);

                    $pdo->prepare("DELETE FROM items WHERE user_id = ?")->execute([$id]);
                    $pdo->prepare("DELETE FROM contacts WHERE user_id = ?")->execute([$id]);
                    $pdo->prepare("DELETE FROM categories WHERE user_id = ?")->execute([$id]);
                    RememberMe::revokeAll((int) $id);
                    $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?")->execute([$id]);
                    $pdo->prepare("DELETE FROM user_groups WHERE user_id = ?")->execute([$id]);
                    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);

                    $pdo->commit();

                    foreach ($attachments as $f) {
                        if ($f && file_exists(UPLOAD_DIR . $f)) @unlink(UPLOAD_DIR . $f);
                    }

                    $message = 'کاربر و همه‌ی داده‌هایش حذف شد.';
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('Delete user failed: ' . $e->getMessage());
                    $error = 'خطا در حذف کاربر.';
                }
            }
        }
    }

    // ─── toggle ───
    if ($action === 'toggle') {
        if ($id === currentUserId()) {
            $error = 'نمی‌توانید وضعیت خودتان را تغییر دهید.';
        } else {
            $stmt = $pdo->prepare("SELECT role, is_active FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $target = $stmt->fetch();

            if (!$target) {
                $error = 'کاربر یافت نشد.';
            } elseif ($target['role'] === 'admin' && $target['is_active']) {
                $c = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1 AND id != ?");
                $c->execute([$id]);
                if ((int)$c->fetchColumn() === 0) {
                    $error = 'نمی‌توانید آخرین ادمین فعال را غیرفعال کنید.';
                } else {
                    $pdo->prepare("UPDATE users SET is_active = 0 WHERE id = ?")->execute([$id]);
                    RememberMe::revokeAll((int) $id);
                    $message = 'کاربر غیرفعال شد.';
                }
            } else {
                $pdo->prepare("UPDATE users SET is_active = NOT is_active WHERE id = ?")->execute([$id]);
                $status = $pdo->prepare("SELECT is_active FROM users WHERE id = ?");
                $status->execute([$id]);
                if ((int) $status->fetchColumn() === 0) {
                    RememberMe::revokeAll((int) $id);
                }
                $message = 'وضعیت کاربر تغییر کرد.';
            }
        }
    }

    // ─── افزودن / ویرایش ───
    if ($action === 'add' || $action === 'edit') {
        $username = trim($_POST['username'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $full_name = trim($_POST['full_name'] ?? '');
        $role = $_POST['role'] ?? 'user';
        $is_active = isset($_POST['is_active']) ? 1 : 0;
        $gender = $_POST['gender'] ?? null;
        $country = trim($_POST['country'] ?? '');
        $language = $_POST['language'] ?? 'fa';
        $password = $_POST['password'] ?? '';
        $group_ids = $_POST['groups'] ?? [];

        $valid_groups = $pdo->query("SELECT id FROM `groups`")->fetchAll(PDO::FETCH_COLUMN);
        $group_ids = array_values(array_intersect(
            array_map('intval', $group_ids),
            array_map('intval', $valid_groups)
        ));

        if (!$username) {
            $error = 'نام کاربری الزامی است.';
        } elseif ($action === 'edit' && $id === currentUserId() && $role !== 'admin') {
            $error = 'نمی‌توانید نقش خودتان را تغییر دهید.';
        } elseif ($action === 'edit' && $id === currentUserId() && !$is_active) {
            $error = 'نمی‌توانید خودتان را غیرفعال کنید.';
        } elseif ($action === 'add' && strlen($password) < 8) {
            $error = 'رمز عبور باید حداقل ۸ کاراکتر باشد.';
        } elseif ($action === 'edit' && $password !== '' && strlen($password) < 8) {
            $error = 'رمز عبور باید حداقل ۸ کاراکتر باشد.';
        } else {
            $sql = "SELECT id FROM users WHERE (username = ? OR (email = ? AND email != ''))";
            $params = [$username, $email];
            if ($action === 'edit' && $id) {
                $sql .= " AND id != ?";
                $params[] = $id;
            }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if ($stmt->fetch()) {
                $error = 'نام کاربری یا ایمیل تکراری است.';
            } else {
                try {
                    $pdo->beginTransaction();

                    if ($action === 'add') {
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $pdo->prepare("
                            INSERT INTO users (username, email, full_name, password, role, is_active, gender, country, language)
                            VALUES (?,?,?,?,?,?,?,?,?)
                        ")->execute([$username, $email, $full_name, $hash, $role, $is_active, $gender ?: null, $country, $language]);
                        $newId = (int)$pdo->lastInsertId();
                        foreach ($group_ids as $gid) {
                            $pdo->prepare("INSERT IGNORE INTO user_groups (user_id, group_id) VALUES (?,?)")
                                ->execute([$newId, $gid]);
                        }
                        $message = 'کاربر جدید اضافه شد.';
                    } else {
                        if ($id === currentUserId()) {
                            $role = 'admin';
                            $is_active = 1;
                        }

                        $sql = "UPDATE users SET username=?, email=?, full_name=?, role=?, is_active=?, gender=?, country=?, language=?";
                        $params = [$username, $email, $full_name, $role, $is_active, $gender ?: null, $country, $language];

                        if ($password !== '') {
                            $sql .= ", password=?";
                            $params[] = password_hash($password, PASSWORD_DEFAULT);
                        }
                        $sql .= " WHERE id=?";
                        $params[] = $id;

                        $pdo->prepare($sql)->execute($params);

                        // Disabled accounts must not retain persistent login access.
                        if (!$is_active) {
                            RememberMe::revokeAll((int) $id);
                        }

                        // A password change invalidates recovery links and remembered sessions.
                        if ($password !== '') {
                            RememberMe::revokeAll((int) $id);
                            $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?")->execute([$id]);
                        }

                        $pdo->prepare("DELETE FROM user_groups WHERE user_id = ?")->execute([$id]);
                        foreach ($group_ids as $gid) {
                            $pdo->prepare("INSERT INTO user_groups (user_id, group_id) VALUES (?,?)")
                                ->execute([$id, $gid]);
                        }
                        $message = 'کاربر ویرایش شد.';
                    }

                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('User save failed: ' . $e->getMessage());
                    $error = 'خطا در ذخیره‌ی کاربر.';
                }
            }
        }
    }
}

// ═══════════════════════════════════════════════════════════
// خواندن
// ═══════════════════════════════════════════════════════════
$filter = $_GET['filter'] ?? 'all';
$search = trim($_GET['q'] ?? '');

$sql = "
    SELECT u.*, GROUP_CONCAT(g.name SEPARATOR '، ') as group_names
    FROM users u
    LEFT JOIN user_groups ug ON u.id = ug.user_id
    LEFT JOIN `groups` g ON ug.group_id = g.id
    WHERE 1=1
";
$params = [];

if ($filter === 'active') {
    $sql .= " AND u.is_active = 1";
} elseif ($filter === 'inactive') {
    $sql .= " AND u.is_active = 0";
} elseif ($filter === 'admin') {
    $sql .= " AND u.role = 'admin'";
}

if ($search) {
    $sql .= " AND (u.username LIKE ? OR u.email LIKE ? OR u.full_name LIKE ?)";
    $like = "%$search%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$sql .= " GROUP BY u.id ORDER BY u.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll();

// آمار
$countAll = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
$countActive = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE is_active=1")->fetchColumn();
$countAdmin = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
$countInactive = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE is_active=0")->fetchColumn();

$all_groups = $pdo->query("SELECT * FROM `groups` ORDER BY name")->fetchAll();

$edit_user = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([(int)$_GET['edit']]);
    $edit_user = $stmt->fetch();
    if ($edit_user) {
        $stmt = $pdo->prepare("SELECT group_id FROM user_groups WHERE user_id = ?");
        $stmt->execute([$edit_user['id']]);
        $edit_user['group_ids'] = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}

function avatarColor(string $name): string {
    $colors = ['primary', 'success', 'warning', 'info', 'danger', 'secondary', 'purple', 'pink', 'teal', 'orange'];
    return $colors[abs(crc32($name)) % count($colors)];
}
function userInitial(string $name): string {
    $name = trim($name);
    return $name === '' ? '?' : mb_strtoupper(mb_substr($name, 0, 1));
}

require_once __DIR__ . '/../includes/header.php';
?>

<!-- ═══════════════════════════════════════════════════════════
     Header
═══════════════════════════════════════════════════════════ -->
<div class="au-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h4><i class="bi bi-people-fill me-2"></i> مدیریت کاربران</h4>
            <p>مدیریت، ویرایش و کنترل دسترسی کاربران</p>
        </div>
        <a href="?add=1" class="au-add-btn">
            <i class="bi bi-plus-lg"></i> کاربر جدید
        </a>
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
        <a href="?filter=all" class="au-stat">
            <div class="card h-100 <?= $filter === 'all' ? 'active' : '' ?>">
                <div class="card-body text-center py-3">
                    <div class="stat-icon primary mx-auto"><i class="bi bi-people-fill"></i></div>
                    <div class="stat-number text-primary"><?= $countAll ?></div>
                    <small class="text-muted">کل کاربران</small>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="?filter=active" class="au-stat">
            <div class="card h-100 <?= $filter === 'active' ? 'active' : '' ?>">
                <div class="card-body text-center py-3">
                    <div class="stat-icon success mx-auto"><i class="bi bi-person-check"></i></div>
                    <div class="stat-number text-success"><?= $countActive ?></div>
                    <small class="text-muted">فعال</small>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="?filter=admin" class="au-stat">
            <div class="card h-100 <?= $filter === 'admin' ? 'active' : '' ?>">
                <div class="card-body text-center py-3">
                    <div class="stat-icon danger mx-auto"><i class="bi bi-shield-check"></i></div>
                    <div class="stat-number text-danger"><?= $countAdmin ?></div>
                    <small class="text-muted">ادمین‌ها</small>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="?filter=inactive" class="au-stat">
            <div class="card h-100 <?= $filter === 'inactive' ? 'active' : '' ?>">
                <div class="card-body text-center py-3">
                    <div class="stat-icon warning mx-auto"><i class="bi bi-person-dash"></i></div>
                    <div class="stat-number text-warning"><?= $countInactive ?></div>
                    <small class="text-muted">غیرفعال</small>
                </div>
            </div>
        </a>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Filter + Search
═══════════════════════════════════════════════════════════ -->
<div class="au-filter">
    <a href="?filter=all" class="au-chip <?= $filter === 'all' ? 'active' : '' ?>">
        <i class="bi bi-people"></i> همه
        <span class="count"><?= $countAll ?></span>
    </a>
    <a href="?filter=active" class="au-chip <?= $filter === 'active' ? 'active' : '' ?>">
        <i class="bi bi-person-check"></i> فعال
        <span class="count"><?= $countActive ?></span>
    </a>
    <a href="?filter=inactive" class="au-chip <?= $filter === 'inactive' ? 'active' : '' ?>">
        <i class="bi bi-person-dash"></i> غیرفعال
        <span class="count"><?= $countInactive ?></span>
    </a>
    <a href="?filter=admin" class="au-chip <?= $filter === 'admin' ? 'active' : '' ?>">
        <i class="bi bi-shield-check"></i> ادمین
        <span class="count"><?= $countAdmin ?></span>
    </a>

    <form class="d-flex ms-auto gap-2" method="GET">
        <input type="hidden" name="filter" value="<?= e($filter) ?>">
        <input type="text" name="q" class="form-control form-control-sm" style="min-width: 200px;"
               placeholder="جستجو در نام کاربری، ایمیل، نام..." value="<?= e($search) ?>">
        <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-search"></i></button>
    </form>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Users list
═══════════════════════════════════════════════════════════ -->
<?php if (empty($users)): ?>

    <?php if ($search): ?>
        <?= renderEmptyState(
            'search',
            'کاربری پیدا نشد',
            'با عبارت دیگه‌ای امتحان کن یا فیلتر رو پاک کن.',
            'users.php',
            'پاک کردن جستجو',
            'info'
        ) ?>
    <?php else: ?>
        <?= renderEmptyState(
            'general',
            'هیچ کاربری وجود ندارد',
            'اولین کاربر رو اضافه کن تا شروع کنیم.',
            '?add=1',
            'کاربر جدید',
            'primary'
        ) ?>
    <?php endif; ?>

<?php else: ?>
    <?php foreach ($users as $u):
        $isSelf = ($u['id'] == currentUserId());
        $displayName = $u['full_name'] ?: $u['username'];
        $avColor = avatarColor($displayName);
    ?>
        <div class="au-row <?= $isSelf ? 'is-self' : '' ?>">
            <div class="au-avatar <?= $avColor ?>">
                <?= e(userInitial($displayName)) ?>
            </div>

            <div class="au-body">
                <div class="au-name">
                    <?= e($displayName) ?>
                    <?php if ($isSelf): ?>
                        <span class="badge bg-primary">شما</span>
                    <?php endif; ?>
                    <?php if ($u['role'] === 'admin'): ?>
                        <span class="badge bg-danger"><i class="bi bi-shield-fill"></i> ادمین</span>
                    <?php endif; ?>
                    <?php if ($u['is_active']): ?>
                        <span class="badge bg-success">فعال</span>
                    <?php else: ?>
                        <span class="badge bg-warning text-dark">غیرفعال</span>
                    <?php endif; ?>
                </div>
                <div class="au-username">
                    <i class="bi bi-at"></i><?= e($u['username']) ?>
                    <?php if ($u['email']): ?> · <?= e($u['email']) ?><?php endif; ?>
                </div>
                <div class="au-meta">
                    <?php if ($u['group_names']): ?>
                        <span><i class="bi bi-people"></i> <?= e($u['group_names']) ?></span>
                    <?php endif; ?>
                    <span><i class="bi bi-calendar"></i> <?= formatDate($u['created_at']) ?></span>
                </div>
            </div>

            <div class="au-actions">
                <a href="?edit=<?= $u['id'] ?>" class="btn btn-sm btn-outline-primary" title="ویرایش">
                    <i class="bi bi-pencil"></i>
                </a>

                <?php if (!$isSelf): ?>
                    <form method="POST" class="d-inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="toggle">
                        <input type="hidden" name="id" value="<?= $u['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-<?= $u['is_active'] ? 'warning' : 'success' ?>"
                                title="<?= $u['is_active'] ? 'غیرفعال' : 'فعال' ?>">
                            <i class="bi bi-<?= $u['is_active'] ? 'pause' : 'play' ?>"></i>
                        </button>
                    </form>

                    <?php if ($u['role'] !== 'admin'): ?>
                        <form method="POST" class="d-inline"
                              onsubmit="return confirm('کاربر و همه‌ی داده‌هایش حذف شوند؟ این عمل برگشت‌پذیر نیست.')">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= $u['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف">
                                <i class="bi bi-trash"></i>
                            </button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Modal
═══════════════════════════════════════════════════════════ -->
<div class="modal fade" id="userModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="<?= $edit_user ? 'edit' : 'add' ?>">
                <input type="hidden" name="id" value="<?= $edit_user['id'] ?? 0 ?>">

                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="bi bi-person-<?= $edit_user ? 'gear' : 'plus' ?> me-1"></i>
                        <?= $edit_user ? 'ویرایش کاربر' : 'کاربر جدید' ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">نام کاربری *</label>
                            <input type="text" name="username" class="form-control" required
                                   value="<?= e($edit_user['username'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">ایمیل</label>
                            <input type="email" name="email" class="form-control" dir="ltr"
                                   value="<?= e($edit_user['email'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">نام کامل</label>
                            <input type="text" name="full_name" class="form-control"
                                   value="<?= e($edit_user['full_name'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">
                                رمز عبور <?= $edit_user ? '(خالی = بدون تغییر)' : '*' ?>
                            </label>
                            <input type="password" name="password" class="form-control"
                                   <?= $edit_user ? '' : 'required' ?> minlength="8"
                                   placeholder="<?= $edit_user ? 'خالی = بدون تغییر' : 'حداقل ۸ کاراکتر' ?>">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">نقش</label>
                            <select name="role" class="form-select"
                                    <?= ($edit_user && $edit_user['id'] == currentUserId()) ? 'disabled' : '' ?>>
                                <option value="user" <?= ($edit_user['role'] ?? '') === 'user' ? 'selected' : '' ?>>کاربر</option>
                                <option value="admin" <?= ($edit_user['role'] ?? '') === 'admin' ? 'selected' : '' ?>>ادمین</option>
                            </select>
                            <?php if ($edit_user && $edit_user['id'] == currentUserId()): ?>
                                <input type="hidden" name="role" value="admin">
                                <small class="text-muted">نمی‌توانید نقش خودتان را تغییر دهید</small>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">جنسیت</label>
                            <select name="gender" class="form-select">
                                <option value="">—</option>
                                <option value="male" <?= ($edit_user['gender'] ?? '') === 'male' ? 'selected' : '' ?>>مرد</option>
                                <option value="female" <?= ($edit_user['gender'] ?? '') === 'female' ? 'selected' : '' ?>>زن</option>
                                <option value="other" <?= ($edit_user['gender'] ?? '') === 'other' ? 'selected' : '' ?>>سایر</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">زبان</label>
                            <select name="language" class="form-select">
                                <option value="fa" <?= ($edit_user['language'] ?? 'fa') === 'fa' ? 'selected' : '' ?>>فارسی</option>
                                <option value="en" <?= ($edit_user['language'] ?? '') === 'en' ? 'selected' : '' ?>>English</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">کشور</label>
                            <input type="text" name="country" class="form-control"
                                   value="<?= e($edit_user['country'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">وضعیت</label>
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" name="is_active" id="is_active"
                                       <?= ($edit_user['is_active'] ?? 1) ? 'checked' : '' ?>
                                       <?= ($edit_user && $edit_user['id'] == currentUserId()) ? 'disabled' : '' ?>>
                                <label class="form-check-label" for="is_active">
                                    <?= $edit_user ? 'فعال' : 'فعال کردن پس از ساخت' ?>
                                </label>
                                <?php if ($edit_user && $edit_user['id'] == currentUserId()): ?>
                                    <input type="hidden" name="is_active" value="1">
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label">گروه‌ها</label>
                            <div class="d-flex flex-wrap gap-3 p-3" style="background:var(--ds-bg); border-radius:10px; min-height:50px;">
                                <?php if (empty($all_groups)): ?>
                                    <small class="text-muted">هنوز گروهی ساخته نشده. <a href="groups.php">ساخت گروه</a></small>
                                <?php else: ?>
                                    <?php foreach ($all_groups as $g): ?>
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" name="groups[]"
                                                   value="<?= $g['id'] ?>" id="g<?= $g['id'] ?>"
                                                   <?= in_array($g['id'], $edit_user['group_ids'] ?? []) ? 'checked' : '' ?>>
                                            <label class="form-check-label" for="g<?= $g['id'] ?>">
                                                <span style="display:inline-block; width:10px; height:10px; border-radius:3px; background:<?= e($g['color']) ?>; margin-left:5px;"></span>
                                                <?= e($g['name']) ?>
                                            </label>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check2"></i> ذخیره
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($edit_user): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    new bootstrap.Modal(document.getElementById('userModal')).show();
});
</script>
<?php elseif (isset($_GET['add'])): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    new bootstrap.Modal(document.getElementById('userModal')).show();
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>