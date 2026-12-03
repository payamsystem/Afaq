<?php
require_once 'config.php';
requireLogin();
requireModule('habits');

$current_page = 'habits';
$page_title = 'عادت‌ها';
$message = '';
$uid = currentUserId();
$today = date('Y-m-d');

// ═══════════════════════════════════════════════════════════
// POST
// ═══════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $action = $_POST['action'];

    // ─── افزودن عادت ───
    if ($action === 'add') {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $color = $_POST['color'] ?? '#198754';
        $target = (int)($_POST['target_days'] ?? 30);

        if ($title) {
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#198754';
            if ($target < 1) $target = 30;

            $pdo->prepare("
                INSERT INTO items (user_id, item_type, title, content, color, target_days)
                VALUES (?, 'habit', ?, ?, ?, ?)
            ")->execute([$uid, $title, $description, $color, $target]);
            $message = 'عادت جدید اضافه شد.';
        }
    }

    // ─── toggle امروز ───
    if ($action === 'toggle' && isset($_POST['habit_id'])) {
        $habit_id = (int)$_POST['habit_id'];

$check = $pdo->prepare("
    SELECT id
    FROM items
    WHERE id = ?
      AND user_id = ?
      AND item_type = 'habit'
      AND deleted_at IS NULL
");        $check->execute([$habit_id, $uid]);

        if ($check->fetch()) {
            $exists = $pdo->prepare("SELECT id FROM item_logs WHERE item_id = ? AND log_date = ?");
            $exists->execute([$habit_id, $today]);

            if ($exists->fetch()) {
                $pdo->prepare("DELETE FROM item_logs WHERE item_id = ? AND log_date = ?")
                    ->execute([$habit_id, $today]);
            } else {
                $pdo->prepare("INSERT INTO item_logs (item_id, log_date) VALUES (?, ?)")
                    ->execute([$habit_id, $today]);
            }
        }
    }

    // ─── حذف ───
  // ─── انتقال عادت به سطل زباله ───
if ($action === 'delete' && isset($_POST['id'])) {
    $habitId = (int) $_POST['id'];

    if ($habitId <= 0) {
        $message = 'شناسه عادت معتبر نیست.';
    } else {
        $stmt = $pdo->prepare("
            UPDATE items
            SET deleted_at = NOW()
            WHERE id = ?
              AND user_id = ?
              AND item_type = 'habit'
              AND deleted_at IS NULL
        ");

        $stmt->execute([$habitId, $uid]);

        $message = $stmt->rowCount() > 0
            ? 'عادت به سطل زباله منتقل شد.'
            : 'عادت پیدا نشد یا قبلاً حذف شده است.';
    }
}
}

// ═══════════════════════════════════════════════════════════
// خواندن عادت‌ها
// ═══════════════════════════════════════════════════════════
$stmt = $pdo->prepare("
    SELECT
        h.*,
        COALESCE(l.total_done, 0) AS total_done,
        COALESCE(l.done_today, 0) AS done_today,
        l.last_date
    FROM items h
    LEFT JOIN (
        SELECT
            item_id,
            COUNT(*) AS total_done,
            SUM(CASE WHEN log_date = ? THEN 1 ELSE 0 END) AS done_today,
            MAX(log_date) AS last_date
        FROM item_logs
        GROUP BY item_id
    ) l ON l.item_id = h.id
    WHERE h.user_id = ?
      AND h.item_type = 'habit'
      AND h.deleted_at IS NULL
    ORDER BY h.created_at DESC
");
$stmt->execute([$today, $uid]);
$habits = $stmt->fetchAll();

// ─── محاسبه‌ی streak ───
foreach ($habits as &$h) {
    $stmt = $pdo->prepare("
        SELECT log_date FROM item_logs
        WHERE item_id = ?
        ORDER BY log_date DESC
    ");
    $stmt->execute([$h['id']]);
    $logDates = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $streak = 0;
    $bestStreak = 0;
    $tempStreak = 0;
    $prevDate = null;

    foreach ($logDates as $dateStr) {
        $date = new DateTime($dateStr);
        if ($prevDate === null) {
            $daysSinceLast = (int)floor((strtotime($today) - strtotime($dateStr)) / 86400);
            $tempStreak = 1;
        } else {
            $diff = (int)floor((strtotime($prevDate) - strtotime($dateStr)) / 86400);
            if ($diff === 1) {
                $tempStreak++;
            } else {
                if ($tempStreak > $bestStreak) $bestStreak = $tempStreak;
                $tempStreak = 1;
            }
        }
        $prevDate = $dateStr;
    }
    if ($tempStreak > $bestStreak) $bestStreak = $tempStreak;

    $streak = 0;
    if (!empty($logDates)) {
        $lastDate = $logDates[0];
        $daysSinceLast = (int)floor((strtotime($today) - strtotime($lastDate)) / 86400);
        if ($daysSinceLast <= 1) {
            $streak = 1;
            $prev = $lastDate;
            for ($i = 1; $i < count($logDates); $i++) {
                $diff = (int)floor((strtotime($prev) - strtotime($logDates[$i])) / 86400);
                if ($diff === 1) {
                    $streak++;
                    $prev = $logDates[$i];
                } else {
                    break;
                }
            }
        }
    }

    $h['streak'] = $streak;
    $h['best_streak'] = $bestStreak;
}
unset($h);

// ─── آمار کلی ───
$totalHabits = count($habits);
$doneToday = 0;
$bestStreakOverall = 0;
$totalDays = 0;
foreach ($habits as $h) {
    if ($h['done_today']) $doneToday++;
    if ($h['best_streak'] > $bestStreakOverall) $bestStreakOverall = $h['best_streak'];
    $totalDays += $h['total_done'];
}
$avgProgress = $totalHabits > 0 ? round(($doneToday / $totalHabits) * 100) : 0;

require_once 'includes/header.php';
?>

<!-- ═══════════════════════════════════════════════════════════
     Header
═══════════════════════════════════════════════════════════ -->
<div class="hb-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h4><i class="bi bi-check-circle me-2"></i> عادت‌ها</h4>
            <p>پیگیری روزانه، ساختن عادت‌های ماندگار</p>
        </div>
        <button class="hb-add-btn" data-bs-toggle="modal" data-bs-target="#habitModal">
            <i class="bi bi-plus-lg"></i> عادت جدید
        </button>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success alert-dismissible fade show">
        <?= e($message) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Stat cards
═══════════════════════════════════════════════════════════ -->
<?php if ($totalHabits > 0): ?>
<div class="row g-2 mb-4">
    <div class="col-6 col-md-3">
        <div class="hb-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon primary mx-auto"><i class="bi bi-list-check"></i></div>
                    <div class="stat-number text-primary"><?= $totalHabits ?></div>
                    <small class="text-muted">کل عادت‌ها</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="hb-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon success mx-auto"><i class="bi bi-check2-circle"></i></div>
                    <div class="stat-number text-success"><?= $doneToday ?>/<?= $totalHabits ?></div>
                    <small class="text-muted">امروز</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="hb-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon warning mx-auto"><i class="bi bi-fire"></i></div>
                    <div class="stat-number text-warning"><?= $bestStreakOverall ?></div>
                    <small class="text-muted">بهترین streak</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="hb-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon info mx-auto"><i class="bi bi-calendar-check"></i></div>
                    <div class="stat-number text-info"><?= $totalDays ?></div>
                    <small class="text-muted">کل روزها</small>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Habits grid
═══════════════════════════════════════════════════════════ -->
<?php if (empty($habits)): ?>

    <?= renderEmptyState(
        'habits',
        'هنوز عادتی نساختی',
        'اولین عادتت رو بساز و قدم به قدم پیش برو.',
        '', '', 'success'
    ) ?>
    <div class="text-center" style="margin-top: -1rem; margin-bottom: 2rem;">
        <button class="empty-btn accent-success" data-bs-toggle="modal" data-bs-target="#habitModal">
            <i class="bi bi-plus-lg"></i> ساخت اولین عادت
        </button>
    </div>

<?php else: ?>
    <div class="row g-3">
        <?php foreach ($habits as $h):
            $percent = $h['target_days'] > 0
                ? min(100, round(($h['total_done'] / $h['target_days']) * 100))
                : 0;
            $isDoneToday = (bool)$h['done_today'];
            $streak = (int)$h['streak'];
            $bestStreak = (int)$h['best_streak'];
            $color = preg_match('/^#[0-9a-fA-F]{6}$/', $h['color']) ? $h['color'] : '#198754';
        ?>
            <div class="col-md-6 col-lg-4">
                <div class="hb-card <?= $isDoneToday ? 'done-today' : '' ?>" style="--habit-color: <?= e($color) ?>">
                    <div class="hb-card-header">
                        <h5 class="hb-card-title" style="color: <?= e($color) ?>">
                            <?= e($h['title']) ?>
                        </h5>
                        <?php if ($streak > 0): ?>
                            <span class="hb-streak-badge active" title="روزهای پشت‌سرهم">
                                <i class="bi bi-fire"></i> <?= $streak ?>
                            </span>
                        <?php elseif ($bestStreak > 0): ?>
                            <span class="hb-streak-badge" title="بهترین رکورد">
                                <i class="bi bi-trophy"></i> <?= $bestStreak ?>
                            </span>
                        <?php endif; ?>
                    </div>

                    <?php if ($h['content']): ?>
                        <div class="hb-card-desc"><?= e($h['content']) ?></div>
                    <?php endif; ?>

                    <!-- Progress row - FIXED: hb-progress-info حالا داخل progress-row هست -->
                    <div class="hb-progress-row">
                        <div class="hb-progress-circle"
                             style="--habit-color: <?= e($color) ?>; --habit-progress: <?= (int)$percent ?>%;">
                            <div class="hb-progress-circle-inner">
                                <div class="pct"><?= (int)$percent ?>%</div>
                                <div class="lbl">پیشرفت</div>
                            </div>
                        </div>

                        <div class="hb-progress-info">
                            <div class="row-line">
                                <span class="label">انجام‌شده</span>
                                <span class="value"><?= (int)$h['total_done'] ?> روز</span>
                            </div>
                            <div class="row-line">
                                <span class="label">هدف</span>
                                <span class="value"><?= (int)$h['target_days'] ?> روز</span>
                            </div>
                            <?php if ($bestStreak > 0 && $streak < $bestStreak): ?>
                                <div class="row-line">
                                    <span class="label">🏆 رکورد</span>
                                    <span class="value"><?= $bestStreak ?> روز</span>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <form method="POST">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="toggle">
                        <input type="hidden" name="habit_id" value="<?= (int)$h['id'] ?>">
                        <button type="submit" class="hb-toggle-btn <?= $isDoneToday ? 'checked' : '' ?>">
                            <i class="bi bi-<?= $isDoneToday ? 'check-circle-fill' : 'circle' ?>"></i>
                            <?= $isDoneToday ? 'امروز انجام شد' : 'ثبت انجام امروز' ?>
                        </button>
                    </form>

                    <div class="hb-card-footer">
                        <form method="POST" onsubmit="return confirm('عادت و تمام تاریخچه‌اش حذف شود؟')">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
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
     Modal: New habit
═══════════════════════════════════════════════════════════ -->
<div class="modal fade" id="habitModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="add">

                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="bi bi-plus-lg me-1"></i> عادت جدید
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">عنوان *</label>
                        <input type="text" name="title" class="form-control form-control-lg" required
                               placeholder="مثلاً: ورزش روزانه" autofocus>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">توضیحات</label>
                        <textarea name="description" class="form-control" rows="2"
                                  placeholder="جزئیات یا هدف..."></textarea>
                    </div>

                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label">رنگ</label>
                            <input type="color" name="color" class="form-control form-control-color w-100" value="#198754">
                        </div>
                        <div class="col-6">
                            <label class="form-label">هدف (روز)</label>
                            <input type="number" name="target_days" class="form-control" value="30" min="1" max="365">
                            <small class="text-muted">مثلاً: ۳۰ روز</small>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check2"></i> ساخت عادت
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>