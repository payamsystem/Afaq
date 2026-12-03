<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();
requireModule('reminders');

$current_page = 'reminders';
$page_title = 'یادآورها';
$uid = (int) currentUserId();
$message = (string)($_SESSION['flash_message'] ?? '');
$error = (string)($_SESSION['flash_error'] ?? '');
unset($_SESSION['flash_message'], $_SESSION['flash_error']);

/** تبدیل تاریخ و ساعت شمسی با اعتبارسنجی کامل */

function reminderParseDateTime(string $value): ?string
{
    $value = trim($value);

    // تبدیل ارقام فارسی و عربی به انگلیسی
    $value = strtr($value, [
        '۰'=>'0', '۱'=>'1', '۲'=>'2', '۳'=>'3', '۴'=>'4',
        '۵'=>'5', '۶'=>'6', '۷'=>'7', '۸'=>'8', '۹'=>'9',
        '٠'=>'0', '١'=>'1', '٢'=>'2', '٣'=>'3', '٤'=>'4',
        '٥'=>'5', '٦'=>'6', '٧'=>'7', '٨'=>'8', '٩'=>'9',
    ]);

    if (!preg_match(
        '~^(\d{4})/(\d{1,2})/(\d{1,2})(?:\s+([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?)?$~',
        $value,
        $m
    )) {
        return null;
    }

    $jy = (int)$m[1];
    $jm = (int)$m[2];
    $jd = (int)$m[3];

    $hour = isset($m[4]) && $m[4] !== '' ? (int)$m[4] : 0;
    $minute = isset($m[5]) && $m[5] !== '' ? (int)$m[5] : 0;
    $second = isset($m[6]) && $m[6] !== '' ? (int)$m[6] : 0;

    if ($jy < 1300 || $jy > 1600 ||
        $jm < 1 || $jm > 12 ||
        $jd < 1 || $jd > 31) {
        return null;
    }

    [$gy, $gm, $gd] = jalali_to_gregorian($jy, $jm, $jd);

    $gy = (int)$gy;
    $gm = (int)$gm;
    $gd = (int)$gd;

    if (!checkdate($gm, $gd, $gy)) {
        return null;
    }

    [$checkY, $checkM, $checkD] = gregorian_to_jalali($gy, $gm, $gd);

    if ((int)$checkY !== $jy ||
        (int)$checkM !== $jm ||
        (int)$checkD !== $jd) {
        return null;
    }

    return sprintf(
        '%04d-%02d-%02d %02d:%02d:%02d',
        $gy, $gm, $gd, $hour, $minute, $second
    );
}


function reminderPostText(string $key, int $maxLength): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value) && !is_numeric($value)) return '';
    $value = trim((string)$value);
    return function_exists('mb_substr')
        ? mb_substr($value, 0, $maxLength, 'UTF-8')
        : substr($value, 0, $maxLength);
}

// عملیات POST با الگوی Post/Redirect/Get
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = is_string($_POST['action']) ? $_POST['action'] : '';
    $id = (int)($_POST['id'] ?? 0);
    $redirectFilter = (string)($_GET['filter'] ?? 'active');
    if (!in_array($redirectFilter, ['active', 'done', 'all', 'trash'], true)) $redirectFilter = 'active';

    try {
        if (!verifyCsrf()) {
            throw new RuntimeException('نشست شما منقضی شده است. صفحه را تازه‌سازی کنید.');
        }

        if ($action === 'add' || $action === 'edit') {
            $title = reminderPostText('title', 255);
            $description = reminderPostText('description', 10000);
            $remindAt = reminderParseDateTime(reminderPostText('remind_at', 40));

            if ($title === '') throw new InvalidArgumentException('عنوان یادآور را وارد کنید.');
            if ($remindAt === null) throw new InvalidArgumentException('تاریخ و ساعت یادآوری معتبر نیست.');

            if ($action === 'add') {
                $stmt = $pdo->prepare("INSERT INTO items (user_id, item_type, title, content, remind_at) VALUES (?, 'task', ?, ?, ?)");
                $stmt->execute([$uid, $title, $description, $remindAt]);
                $_SESSION['flash_message'] = 'یادآور با موفقیت اضافه شد.';
            } else {
                if ($id <= 0) throw new InvalidArgumentException('شناسه یادآور معتبر نیست.');
                $stmt = $pdo->prepare("UPDATE items SET title=?, content=?, remind_at=? WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL");
                $stmt->execute([$title, $description, $remindAt, $id, $uid]);
                if ($stmt->rowCount() === 0) {
                    $check = $pdo->prepare("SELECT id FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL");
                    $check->execute([$id, $uid]);
                    if (!$check->fetchColumn()) throw new RuntimeException('یادآور فعال پیدا نشد.');
                }
                $_SESSION['flash_message'] = 'یادآور با موفقیت ویرایش شد.';
            }
        } elseif ($action === 'toggle') {
            if ($id <= 0) throw new InvalidArgumentException('شناسه یادآور معتبر نیست.');
            $stmt = $pdo->prepare("UPDATE items SET is_done = IF(is_done = 1, 0, 1) WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL");
            $stmt->execute([$id, $uid]);
            if (!$stmt->rowCount()) throw new RuntimeException('یادآور فعال پیدا نشد.');
            $_SESSION['flash_message'] = 'وضعیت یادآور تغییر کرد.';
        } elseif ($action === 'delete') {
            if ($id <= 0) throw new InvalidArgumentException('شناسه یادآور معتبر نیست.');
            $stmt = $pdo->prepare("UPDATE items SET deleted_at=NOW() WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL");
            $stmt->execute([$id, $uid]);
            if (!$stmt->rowCount()) throw new RuntimeException('یادآور فعال پیدا نشد.');
            $_SESSION['flash_message'] = 'یادآور به سطل زباله منتقل شد.';
        } elseif ($action === 'restore') {
            if ($id <= 0) throw new InvalidArgumentException('شناسه یادآور معتبر نیست.');
            $stmt = $pdo->prepare("UPDATE items SET deleted_at=NULL WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NOT NULL");
            $stmt->execute([$id, $uid]);
            if (!$stmt->rowCount()) throw new RuntimeException('یادآور حذف‌شده پیدا نشد.');
            $_SESSION['flash_message'] = 'یادآور بازیابی شد.';
        } elseif ($action === 'permanent_delete') {
            if ($id <= 0) throw new InvalidArgumentException('شناسه یادآور معتبر نیست.');
            $stmt = $pdo->prepare("DELETE FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NOT NULL");
            $stmt->execute([$id, $uid]);
            if (!$stmt->rowCount()) throw new RuntimeException('یادآور حذف‌شده پیدا نشد.');
            $_SESSION['flash_message'] = 'یادآور برای همیشه حذف شد.';
        } else {
            throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'عملیات انجام نشد. لطفاً دوباره تلاش کنید.';
        if (!($e instanceof InvalidArgumentException) && !($e instanceof RuntimeException)) {
            error_log('Reminders module error: ' . $e->getMessage());
        }
    }

    header('Location: reminders.php?filter=' . rawurlencode($redirectFilter));
    exit;
}

// ═══════════════════════════════════════════════════════════
// Filter and data
// ═══════════════════════════════════════════════════════════
$filter = (string) ($_GET['filter'] ?? 'active');
if (!in_array($filter, ['active', 'done', 'all', 'trash'], true)) $filter = 'active';

$where = ["user_id = ?", "item_type='task'", "remind_at IS NOT NULL"];
$params = [$uid];
if ($filter === 'trash') {
    $where[] = 'deleted_at IS NOT NULL';
} else {
    $where[] = 'deleted_at IS NULL';
    if ($filter === 'active') $where[] = 'is_done = 0';
    elseif ($filter === 'done') $where[] = 'is_done = 1';
}
$sql = 'SELECT * FROM items WHERE ' . implode(' AND ', $where) . ' ORDER BY is_done ASC, remind_at ASC, id DESC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$reminders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("SELECT
    SUM(CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END) AS total_all,
    SUM(CASE WHEN deleted_at IS NULL AND is_done=0 THEN 1 ELSE 0 END) AS total_active,
    SUM(CASE WHEN deleted_at IS NULL AND is_done=1 THEN 1 ELSE 0 END) AS total_done,
    SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END) AS total_trash
    FROM items WHERE user_id=? AND item_type='task' AND remind_at IS NOT NULL");
$stmt->execute([$uid]);
$stats = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
$countAll = (int)($stats['total_all'] ?? 0);
$countActive = (int)($stats['total_active'] ?? 0);
$countDone = (int)($stats['total_done'] ?? 0);
$countTrash = (int)($stats['total_trash'] ?? 0);

$stmt = $pdo->prepare("SELECT COUNT(*) FROM items WHERE user_id=? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL AND is_done=0 AND remind_at>=NOW() AND remind_at<=DATE_ADD(NOW(), INTERVAL 24 HOUR)");
$stmt->execute([$uid]);
$countSoon = (int)$stmt->fetchColumn();

$edit_rem = null;
if (isset($_GET['edit']) && ctype_digit((string)$_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([(int)$_GET['edit'], $uid]);
    $edit_rem = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($edit_rem) {
        $ts = strtotime($edit_rem['remind_at']);
        $p = explode('-', date('Y-m-d', $ts));
        [$jy, $jm, $jd] = gregorian_to_jalali((int)$p[0], (int)$p[1], (int)$p[2]);
        $edit_rem['remind_at_jalali'] = sprintf('%04d/%02d/%02d %s', $jy, $jm, $jd, date('H:i', $ts));
    }
}

require_once 'includes/header.php';
?>

<!-- ═══════════════════════════════════════════════════════════
     Header
═══════════════════════════════════════════════════════════ -->
<div class="rm-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h4><i class="bi bi-bell me-2"></i> یادآورها</h4>
            <p>یادت باشه چی کار داری — هیچ‌وقت چیزی رو فراموش نکن</p>
        </div>
        <button class="rm-add-btn" data-bs-toggle="modal" data-bs-target="#remModal">
            <i class="bi bi-plus-lg"></i> یادآور جدید
        </button>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        <?= e($message) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <?= e($error) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Stat cards
═══════════════════════════════════════════════════════════ -->
<div class="row g-2 mb-4">
    <div class="col-6 col-md-3">
        <a href="?filter=all" class="rm-stat">
            <div class="card h-100 <?= $filter === 'all' ? 'active' : '' ?>">
                <div class="card-body text-center py-3">
                    <div class="stat-icon warning mx-auto"><i class="bi bi-bell"></i></div>
                    <div class="stat-number text-warning"><?= $countAll ?></div>
                    <small class="text-muted">کل یادآورها</small>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="?filter=active" class="rm-stat">
            <div class="card h-100 <?= $filter === 'active' ? 'active' : '' ?>">
                <div class="card-body text-center py-3">
                    <div class="stat-icon primary mx-auto"><i class="bi bi-clock-history"></i></div>
                    <div class="stat-number text-primary"><?= $countActive ?></div>
                    <small class="text-muted">فعال</small>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="?filter=done" class="rm-stat">
            <div class="card h-100 <?= $filter === 'done' ? 'active' : '' ?>">
                <div class="card-body text-center py-3">
                    <div class="stat-icon success mx-auto"><i class="bi bi-check-circle"></i></div>
                    <div class="stat-number text-success"><?= $countDone ?></div>
                    <small class="text-muted">انجام‌شده</small>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <div class="rm-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon danger mx-auto"><i class="bi bi-alarm"></i></div>
                    <div class="stat-number text-danger"><?= $countSoon ?></div>
                    <small class="text-muted">تا ۲۴ ساعت آینده</small>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Filter
═══════════════════════════════════════════════════════════ -->
<div class="rm-filter">
    <a href="?filter=active" class="rm-chip <?= $filter === 'active' ? 'active' : '' ?>">
        <i class="bi bi-clock-history"></i> فعال
        <span class="count"><?= $countActive ?></span>
    </a>
    <a href="?filter=done" class="rm-chip <?= $filter === 'done' ? 'active' : '' ?>">
        <i class="bi bi-check2-all"></i> انجام‌شده
        <span class="count"><?= $countDone ?></span>
    </a>
    <a href="?filter=all" class="rm-chip <?= $filter === 'all' ? 'active' : '' ?>">
        <i class="bi bi-list-ul"></i> همه
        <span class="count"><?= $countAll ?></span>
    </a>
    <a href="?filter=trash" class="rm-chip <?= $filter === 'trash' ? 'active' : '' ?>">
        <i class="bi bi-trash"></i> سطل زباله
        <span class="count"><?= $countTrash ?></span>
    </a>
</div>

<!-- ═══════════════════════════════════════════════════════════
     List
═══════════════════════════════════════════════════════════ -->
<?php if (empty($reminders)): ?>

    <?php if ($filter === 'trash'): ?>
        <?= renderEmptyState('reminders', 'سطل زباله خالی است', 'یادآورهای حذف‌شده اینجا نمایش داده می‌شوند.', '', '', 'secondary') ?>
    <?php elseif ($filter === 'done'): ?>
        <?= renderEmptyState(
            'reminders',
            'هنوز یادآوری انجام نکردی',
            'یادآورهای انجام‌شده اینجا نمایش داده می‌شن.',
            '', '', 'secondary'
        ) ?>
    <?php elseif ($filter === 'active'): ?>
        <?= renderEmptyState(
            'reminders',
            'یادآور فعالی نداری',
            'اولین یادآورت رو بساز تا چیزی رو فراموش نکنی.',
            '', '', 'warning'
        ) ?>
        <div class="text-center" style="margin-top: -1rem; margin-bottom: 2rem;">
            <button class="empty-btn accent-warning" data-bs-toggle="modal" data-bs-target="#remModal">
                <i class="bi bi-plus-lg"></i> یادآور جدید
            </button>
        </div>
    <?php else: ?>
        <?= renderEmptyState(
            'reminders',
            'هنوز یادآوری نساختی',
            'اولین یادآورت رو بساز تا چیزی رو فراموش نکنی.',
            '', '', 'warning'
        ) ?>
        <div class="text-center" style="margin-top: -1rem; margin-bottom: 2rem;">
            <button class="empty-btn accent-warning" data-bs-toggle="modal" data-bs-target="#remModal">
                <i class="bi bi-plus-lg"></i> یادآور جدید
            </button>
        </div>
    <?php endif; ?>

<?php else: ?>
    <?php foreach ($reminders as $rem):
        $isDone = (bool)$rem['is_done'];
        $ts = strtotime($rem['remind_at']);
        $now = time();
        $isPast = !$isDone && $ts < $now;
        $isSoon = !$isDone && $ts >= $now && $ts <= $now + 86400;

        $cardClass = 'rm-card';
        if ($isDone) $cardClass .= ' is-done';
        if ($isSoon) $cardClass .= ' is-soon';

        $timeClass = 'rm-time';
        if ($isPast) $timeClass .= ' is-past';
        elseif ($isSoon) $timeClass .= ' is-soon';

        // برچسب زمان هوشمند
        if ($isPast) {
            $timeLabel = 'گذشته — ' . formatDate($rem['remind_at'], true);
        } elseif ($isSoon) {
            $diff = $ts - $now;
            if ($diff < 3600) {
                $mins = max(1, floor($diff / 60));
                $timeLabel = 'تا ' . $mins . ' دقیقه‌ی دیگه';
            } else {
                $hours = floor($diff / 3600);
                $timeLabel = 'تا ' . $hours . ' ساعت دیگه';
            }
        } else {
            $timeLabel = formatDate($rem['remind_at'], true);
        }
    ?>
        <div class="<?= $cardClass ?>">
            <?php if ($filter !== 'trash'): ?>
                <form method="POST" class="d-inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="id" value="<?= (int)$rem['id'] ?>">
                    <button type="submit" class="rm-check <?= $isDone ? 'checked' : '' ?>"
                            title="<?= $isDone ? 'بازگشت به انجام‌نشده' : 'علامت به‌عنوان انجام‌شده' ?>">
                        <i class="bi bi-<?= $isDone ? 'check-lg' : 'circle' ?>"></i>
                    </button>
                </form>
            <?php else: ?>
                <span class="rm-check checked" title="حذف‌شده"><i class="bi bi-trash"></i></span>
            <?php endif; ?>

            <div class="rm-body">
                <div class="rm-title"><?= e($rem['title']) ?></div>
                <?php if ($rem['content']): ?>
                    <div class="rm-desc"><?= e($rem['content']) ?></div>
                <?php endif; ?>
                <div class="<?= $timeClass ?>">
                    <i class="bi bi-<?= $isPast ? 'exclamation-triangle' : ($isSoon ? 'alarm' : 'clock') ?>"></i>
                    <?= e($timeLabel) ?>
                </div>
            </div>

            <div class="rm-actions">
                <?php if ($filter === 'trash'): ?>
                    <form method="POST" class="d-inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="restore">
                        <input type="hidden" name="id" value="<?= (int)$rem['id'] ?>">
                        <button class="btn btn-sm btn-outline-success" title="بازیابی"><i class="bi bi-arrow-counterclockwise"></i></button>
                    </form>
                    <form method="POST" class="d-inline" onsubmit="return confirm('این یادآور برای همیشه حذف شود؟ این کار قابل بازگشت نیست.')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="permanent_delete">
                        <input type="hidden" name="id" value="<?= (int)$rem['id'] ?>">
                        <button class="btn btn-sm btn-outline-danger" title="حذف دائمی"><i class="bi bi-trash3"></i></button>
                    </form>
                <?php else: ?>
                    <a href="?edit=<?= (int)$rem['id'] ?>" class="btn btn-sm btn-outline-primary" title="ویرایش"><i class="bi bi-pencil"></i></a>
                    <form method="POST" class="d-inline" onsubmit="return confirm('یادآور به سطل زباله منتقل شود؟')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int)$rem['id'] ?>">
                        <button class="btn btn-sm btn-outline-danger" title="انتقال به زباله‌دان"><i class="bi bi-trash"></i></button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Modal
═══════════════════════════════════════════════════════════ -->
<div class="modal fade" id="remModal" tabindex="-1" data-bs-focus="false">
        <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="<?= $edit_rem ? 'edit' : 'add' ?>">
                <?php if ($edit_rem): ?>
                    <input type="hidden" name="id" value="<?= $edit_rem['id'] ?>">
                <?php endif; ?>

                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="bi bi-<?= $edit_rem ? 'pencil' : 'bell' ?> me-1"></i>
                        <?= $edit_rem ? 'ویرایش یادآور' : 'یادآور جدید' ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">عنوان *</label>
                        <input type="text" name="title" class="form-control form-control-lg" required
                               value="<?= e($edit_rem['title'] ?? '') ?>"
                               placeholder="مثلاً: تماس با دکتر" autofocus>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">توضیحات</label>
                        <textarea name="description" class="form-control" rows="2"
                                  placeholder="جزئیات بیشتر..."><?= e($edit_rem['content'] ?? '') ?></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">زمان یادآوری *</label>
                        <input type="text" name="remind_at" class="form-control jalali-datepicker-time"
                               placeholder="1403/08/15 14:30" required autocomplete="off"
                               value="<?= e($edit_rem['remind_at_jalali'] ?? '') ?>">
                        <small class="text-muted">
                            <i class="bi bi-info-circle"></i>
                            فرمت: سال/ماه/روز ساعت:دقیقه
                        </small>
                    </div>

                    <div class="alert alert-info py-2 small mb-0">
                        <i class="bi bi-lightbulb"></i>
                        یادآورهای نزدیک (تا ۲۴ ساعت) با رنگ نارنجی و انیمیشن نمایش داده می‌شن.
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-warning">
                        <i class="bi bi-check2"></i> ذخیره
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($edit_rem): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    new bootstrap.Modal(document.getElementById('remModal')).show();
});
</script>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>