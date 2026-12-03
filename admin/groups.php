<?php
require_once __DIR__ . '/../config.php';
requireAdmin();

$current_page = 'admin_groups';
$page_title = 'مدیریت گروه‌ها';
$message = '';
$error = '';

$all_modules = [
    'todos'     => ['label' => 'کارها',         'icon' => 'check2-square',   'color' => 'primary'],
    'notes'     => ['label' => 'یادداشت‌ها',    'icon' => 'journal-text',    'color' => 'warning'],
    'reminders' => ['label' => 'یادآورها',      'icon' => 'bell',            'color' => 'info'],
    'contacts'  => ['label' => 'مخاطبین',       'icon' => 'people',          'color' => 'secondary'],
    'calendar'  => ['label' => 'تقویم',         'icon' => 'calendar3',       'color' => 'purple'],
    'habits'    => ['label' => 'عادت‌ها',       'icon' => 'check-circle',    'color' => 'success'],
    'search'    => ['label' => 'جستجو',         'icon' => 'search',          'color' => 'teal'],
    'backup'    => ['label' => 'پشتیبان‌گیری',  'icon' => 'download',        'color' => 'orange'],
];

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
        try {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM group_permissions WHERE group_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM user_groups WHERE group_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM `groups` WHERE id = ?")->execute([$id]);
            $pdo->commit();
            $message = 'گروه حذف شد.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'خطا در حذف گروه.';
        }
    }

    // ─── افزودن / ویرایش ───
    if ($action === 'add' || $action === 'edit') {
        $name = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $color = $_POST['color'] ?? '#0d6efd';
        $perms = $_POST['modules'] ?? [];

        if (!$name) {
            $error = 'نام گروه الزامی است.';
        } elseif (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $error = 'رنگ معتبر نیست.';
        } elseif (empty($perms)) {
            $error = 'حداقل یک بخش را برای این گروه انتخاب کنید.';
        } else {
            $perms = array_values(array_intersect($perms, array_keys($all_modules)));

            try {
                $pdo->beginTransaction();

                if ($action === 'add') {
                    $pdo->prepare("INSERT INTO `groups` (name, description, color) VALUES (?,?,?)")
                        ->execute([$name, $description, $color]);
                    $id = (int)$pdo->lastInsertId();
                    $message = 'گروه جدید اضافه شد.';
                } else {
                    $pdo->prepare("UPDATE `groups` SET name=?, description=?, color=? WHERE id=?")
                        ->execute([$name, $description, $color, $id]);
                    $pdo->prepare("DELETE FROM group_permissions WHERE group_id = ?")->execute([$id]);
                    $message = 'گروه ویرایش شد.';
                }

                foreach ($perms as $mod) {
                    $pdo->prepare("INSERT INTO group_permissions (group_id, module) VALUES (?,?)")
                        ->execute([$id, $mod]);
                }

                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Group save failed: ' . $e->getMessage());
                $error = 'خطا در ذخیره‌ی گروه.';
            }
        }
    }
}

// ═══════════════════════════════════════════════════════════
// خواندن
// ═══════════════════════════════════════════════════════════
$groups = $pdo->query("
    SELECT g.*, COUNT(DISTINCT ug.user_id) as user_count
    FROM `groups` g
    LEFT JOIN user_groups ug ON g.id = ug.group_id
    GROUP BY g.id
    ORDER BY g.name
")->fetchAll();

// لود permissions برای هر گروه
$groupPerms = [];
if (!empty($groups)) {
    $ids = array_column($groups, 'id');
    $in = implode(',', array_map('intval', $ids));
    $rows = $pdo->query("SELECT group_id, module FROM group_permissions WHERE group_id IN ($in)")->fetchAll();
    foreach ($rows as $r) {
        $groupPerms[$r['group_id']][] = $r['module'];
    }
}

$edit_group = null;
$edit_perms = [];
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM `groups` WHERE id = ?");
    $stmt->execute([(int)$_GET['edit']]);
    $edit_group = $stmt->fetch();
    if ($edit_group) {
        $stmt = $pdo->prepare("SELECT module FROM group_permissions WHERE group_id = ?");
        $stmt->execute([$edit_group['id']]);
        $edit_perms = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}

// آمار
$countAll = count($groups);
$countWithUsers = 0;
$countEmpty = 0;
$totalPerms = 0;
foreach ($groups as $g) {
    if ($g['user_count'] > 0) $countWithUsers++;
    else $countEmpty++;
    $totalPerms += count($groupPerms[$g['id']] ?? []);
}

require_once __DIR__ . '/../includes/header.php';
?>

<!-- ═══════════════════════════════════════════════════════════
     Header
═══════════════════════════════════════════════════════════ -->
<div class="ag-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h4><i class="bi bi-collection me-2"></i> مدیریت گروه‌ها</h4>
            <p>گروه‌بندی کاربران بر اساس دسترسی به ماژول‌ها</p>
        </div>
        <a href="?add=1" class="ag-add-btn">
            <i class="bi bi-plus-lg"></i> گروه جدید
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
        <div class="ag-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon primary mx-auto"><i class="bi bi-collection"></i></div>
                    <div class="stat-number text-primary"><?= $countAll ?></div>
                    <small class="text-muted">کل گروه‌ها</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="ag-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon success mx-auto"><i class="bi bi-people"></i></div>
                    <div class="stat-number text-success"><?= $countWithUsers ?></div>
                    <small class="text-muted">با کاربر</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="ag-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon warning mx-auto"><i class="bi bi-person-dash"></i></div>
                    <div class="stat-number text-warning"><?= $countEmpty ?></div>
                    <small class="text-muted">خالی</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="ag-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon info mx-auto"><i class="bi bi-shield-check"></i></div>
                    <div class="stat-number text-info"><?= $totalPerms ?></div>
                    <small class="text-muted">کل مجوزها</small>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Groups grid
═══════════════════════════════════════════════════════════ -->
<?php if (empty($groups)): ?>

    <?= renderEmptyState(
        'general',
        'هنوز گروهی نساختی',
        'اولین گروه رو بساز تا بتونی دسترسی کاربران رو مدیریت کنی.',
        '?add=1',
        'ساخت اولین گروه',
        'primary'
    ) ?>

<?php else: ?>
    <div class="row g-3">
        <?php foreach ($groups as $g):
            $perms = $groupPerms[$g['id']] ?? [];
            $userCount = (int)$g['user_count'];
            $color = preg_match('/^#[0-9a-fA-F]{6}$/', $g['color']) ? $g['color'] : '#0d6efd';
        ?>
            <div class="col-md-6 col-lg-4">
                <div class="ag-card">
                    <div class="ag-card-header">
                        <div class="ag-card-title-row">
                            <h5 class="ag-card-title">
                                <span class="color-dot" style="background: <?= e($color) ?>"></span>
                                <?= e($g['name']) ?>
                            </h5>
                            <span class="ag-user-badge <?= $userCount === 0 ? 'zero' : '' ?>">
                                <i class="bi bi-person"></i> <?= $userCount ?>
                            </span>
                        </div>
                        <?php if ($g['description']): ?>
                            <p class="ag-card-desc"><?= e($g['description']) ?></p>
                        <?php else: ?>
                            <p class="ag-card-desc text-muted fst-italic">بدون توضیحات</p>
                        <?php endif; ?>
                    </div>

                    <div class="ag-perms-section">
                        <span class="ag-perms-label">
                            <i class="bi bi-shield-check"></i>
                            دسترسی‌ها (<?= count($perms) ?>)
                        </span>

                        <?php if (empty($perms)): ?>
                            <div class="text-muted small mb-3">
                                <i class="bi bi-exclamation-triangle text-warning"></i>
                                هیچ دسترسی انتخاب نشده
                            </div>
                        <?php else: ?>
                            <div class="ag-perms-list">
                                <?php foreach ($perms as $mod):
                                    if (!isset($all_modules[$mod])) continue;
                                    $meta = $all_modules[$mod];
                                ?>
                                    <span class="ag-perm-badge <?= $meta['color'] ?>">
                                        <i class="bi bi-<?= $meta['icon'] ?>"></i>
                                        <?= e($meta['label']) ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="ag-card-footer">
                        <a href="?edit=<?= $g['id'] ?>" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-pencil"></i> ویرایش
                        </a>
                        <form method="POST" class="d-inline"
                              onsubmit="return confirm('گروه «<?= e($g['name']) ?>» حذف شود؟ این عمل برگشت‌پذیر نیست.')">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= $g['id'] ?>">
                            <button class="btn btn-sm btn-outline-danger">
                                <i class="bi bi-trash"></i> حذف
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Modal
═══════════════════════════════════════════════════════════ -->
<div class="modal fade" id="groupModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="<?= $edit_group ? 'edit' : 'add' ?>">
                <input type="hidden" name="id" value="<?= $edit_group['id'] ?? 0 ?>">

                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="bi bi-collection me-1"></i>
                        <?= $edit_group ? 'ویرایش گروه' : 'گروه جدید' ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-8">
                            <label class="form-label">نام گروه *</label>
                            <input type="text" name="name" class="form-control" required
                                   value="<?= e($edit_group['name'] ?? '') ?>"
                                   placeholder="مثلاً: کاربران عادی" autofocus>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">رنگ</label>
                            <input type="color" name="color" class="form-control form-control-color w-100"
                                   value="<?= e($edit_group['color'] ?? '#0d6efd') ?>">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">توضیحات</label>
                        <textarea name="description" class="form-control" rows="2"
                                  placeholder="توضیح کوتاه..."><?= e($edit_group['description'] ?? '') ?></textarea>
                    </div>

                    <div class="mb-2">
                        <label class="form-label d-flex justify-content-between align-items-center">
                            <span>دسترسی‌ها *</span>
                            <small class="text-muted">
                                <span id="permCount"><?= count($edit_perms) ?></span> انتخاب شده
                            </small>
                        </label>

                        <div class="ag-perm-selector" id="permSelector">
                            <?php foreach ($all_modules as $key => $meta): ?>
                                <label class="ag-perm-option">
                                    <input type="checkbox" name="modules[]" value="<?= $key ?>"
                                           <?= in_array($key, $edit_perms) ? 'checked' : '' ?>>
                                    <div class="ag-perm-option-inner">
                                        <i class="bi bi-<?= $meta['icon'] ?>"></i>
                                        <?= e($meta['label']) ?>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <small class="text-muted d-block mt-2">
                            <i class="bi bi-info-circle"></i>
                            حداقل یک بخش را انتخاب کنید. کاربران این گروه فقط به بخش‌های انتخابی دسترسی خواهند داشت.
                        </small>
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

<?php if ($edit_group): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    new bootstrap.Modal(document.getElementById('groupModal')).show();
});
</script>
<?php elseif (isset($_GET['add'])): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    new bootstrap.Modal(document.getElementById('groupModal')).show();
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>