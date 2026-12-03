<?php
require_once 'config.php';
requireLogin();

$current_page = 'everything';
$page_title = 'همه‌چیز';
$uid = currentUserId();

// ─── فیلترها ───
$type = is_string($_GET['type'] ?? null) ? $_GET['type'] : 'all';
$status = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'all';
$priority = is_string($_GET['priority'] ?? null) ? $_GET['priority'] : 'all';
$category = isset($_GET['category']) && is_scalar($_GET['category']) && $_GET['category'] !== '' ? max(0, (int)$_GET['category']) : 0;
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$search = function_exists('mb_substr') ? mb_substr($search, 0, 150, 'UTF-8') : $search;
$date_from = is_string($_GET['from'] ?? null) ? $_GET['from'] : '';
$date_to = is_string($_GET['to'] ?? null) ? $_GET['to'] : '';
$trash = isset($_GET['trash']) && $_GET['trash'] === '1';
$sort = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : 'date';
$page = isset($_GET['page']) && is_scalar($_GET['page']) ? max(1, (int)$_GET['page']) : 1;

$valid_types = ['task', 'reminder', 'event', 'note', 'habit'];
$valid_priorities = ['low', 'medium', 'high'];
$valid_sorts = ['date', 'newest', 'oldest', 'priority', 'title'];
if (!in_array($type, array_merge(['all'], $valid_types), true)) $type = 'all';
if (!in_array($status, ['all', 'active', 'done'], true)) $status = 'all';
if (!in_array($priority, array_merge(['all'], $valid_priorities), true)) $priority = 'all';
if (!in_array($sort, $valid_sorts, true)) $sort = 'date';

$validDate = static function (string $value): bool {
    if ($value === '') return true;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
};
if (!$validDate($date_from)) $date_from = '';
if (!$validDate($date_to)) $date_to = '';
if ($date_from !== '' && $date_to !== '' && $date_from > $date_to) {
    [$date_from, $date_to] = [$date_to, $date_from];
}

// ─── دسترسی‌ها ───
$can_todos = function_exists('canAccess') && canAccess('todos');
$can_reminders = function_exists('canAccess') && canAccess('reminders');
$can_events = function_exists('canAccess') && canAccess('events');
$can_notes = function_exists('canAccess') && canAccess('notes');
$can_habits = function_exists('canAccess') && canAccess('habits');

$type_conditions = [];
if ($can_todos)     $type_conditions[] = "(item_type='task' AND remind_at IS NULL)";
if ($can_reminders) $type_conditions[] = "(item_type='task' AND remind_at IS NOT NULL)";
if ($can_events)   $type_conditions[] = "item_type='event'";
if ($can_notes)     $type_conditions[] = "item_type='note'";
if ($can_habits)    $type_conditions[] = "item_type='habit'";

if (empty($type_conditions)) {
    redirect('index.php');
}

// ─── Build WHERE ───
$where  = "user_id = ?";
$params = [$uid];

$where .= " AND (" . implode(' OR ', $type_conditions) . ")";

if ($trash) {
    $where .= " AND deleted_at IS NOT NULL";
} else {
    $where .= " AND deleted_at IS NULL";
}

if ($type === 'task') {
    $where .= " AND item_type = 'task' AND remind_at IS NULL";
} elseif ($type === 'reminder') {
    $where .= " AND item_type = 'task' AND remind_at IS NOT NULL";
} elseif (in_array($type, ['event', 'note', 'habit'], true)) {
    $where .= " AND item_type = ?";
    $params[] = $type;
}

if ($status === 'done') {
    $where .= " AND is_done = 1";
} elseif ($status === 'active') {
    $where .= " AND is_done = 0";
}

if (in_array($priority, $valid_priorities, true)) {
    $where .= " AND priority = ?";
    $params[] = $priority;
}

if ($category > 0) {
    $where .= " AND category_id = ?";
    $params[] = $category;
}

if ($search !== '') {
    $where .= " AND (title LIKE ? OR content LIKE ? OR tags LIKE ?)";
    $like = "%$search%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

if ($date_from !== '' || $date_to !== '') {
    $dateExpression = "DATE(COALESCE(due_at, remind_at, start_at, created_at))";
    if ($date_from !== '') {
        $where .= " AND $dateExpression >= ?";
        $params[] = $date_from;
    }
    if ($date_to !== '') {
        $where .= " AND $dateExpression <= ?";
        $params[] = $date_to;
    }
}

$order_by = match($sort) {
    'newest'   => "created_at DESC, id DESC",
    'oldest'   => "created_at ASC, id ASC",
    'priority' => "CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END, created_at DESC, id DESC",
    'title'    => "title ASC, id DESC",
    default    => "COALESCE(due_at, remind_at, start_at, created_at) ASC, id DESC",
};

$per_page = 50;
$offset = ($page - 1) * $per_page;

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM items WHERE $where");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$total_pages = max(1, (int)ceil($total / $per_page));
$page = min($page, $total_pages);
$offset = ($page - 1) * $per_page;

$stmt = $pdo->prepare("SELECT * FROM items WHERE $where ORDER BY $order_by LIMIT $per_page OFFSET $offset");
$stmt->execute($params);
$items = $stmt->fetchAll();

// ─── آمار ───
$stats = [];
$statQueries = [
    'task'     => ["item_type = 'task' AND remind_at IS NULL", $can_todos],
    'reminder' => ["item_type = 'task' AND remind_at IS NOT NULL", $can_reminders],
    'event'    => ["item_type = 'event'", $can_events],
    'note'     => ["item_type = 'note'", $can_notes],
    'habit'    => ["item_type = 'habit'", $can_habits],
];

foreach ($statQueries as $key => [$condition, $allowed]) {
    $stats[$key] = 0;
    if ($allowed) {
        $s = $pdo->prepare("SELECT COUNT(*) FROM items WHERE user_id = ? AND deleted_at IS NULL AND $condition");
        $s->execute([$uid]);
        $stats[$key] = (int)$s->fetchColumn();
    }
}

// ─── دسته‌ها ───
$stmt = $pdo->prepare("SELECT id, name, color FROM categories WHERE user_id = ? ORDER BY name");
$stmt->execute([$uid]);
$catMap = [];
foreach ($stmt->fetchAll() as $c) $catMap[$c['id']] = $c;

// ─── Helpers ───
function effectiveType(array $item): string {
    if ($item['item_type'] === 'task') {
        return !empty($item['remind_at']) ? 'reminder' : 'task';
    }
    return $item['item_type'];
}

function typeMeta(string $t): array {
    return match($t) {
        'task'     => ['icon' => 'bi-check2-square',  'color' => 'primary',   'label' => 'کار'],
        'reminder' => ['icon' => 'bi-bell',           'color' => 'warning',   'label' => 'یادآور'],
        'event'    => ['icon' => 'bi-calendar-event', 'color' => 'info',      'label' => 'رویداد'],
        'note'     => ['icon' => 'bi-journal-text',   'color' => 'secondary', 'label' => 'یادداشت'],
        'habit'    => ['icon' => 'bi-check-circle',   'color' => 'success',   'label' => 'عادت'],
        default    => ['icon' => 'bi-circle',         'color' => 'secondary', 'label' => ''],
    };
}

function everythingTextExcerpt(string $value, int $length): string {
    if (function_exists('mb_substr')) return mb_substr($value, 0, $length, 'UTF-8');
    if (preg_match_all('/./us', $value, $chars)) return implode('', array_slice($chars[0], 0, $length));
    return substr($value, 0, $length);
}

function itemDate(array $item, string $t): ?string {
    return match($t) {
        'task'     => $item['due_at'],
        'reminder' => $item['remind_at'],
        'event'    => $item['start_at'],
        'note'     => $item['created_at'],
        'habit'    => $item['created_at'],
        default    => null,
    };
}

function itemDateDisplay(array $item, string $t): string {
    $d = itemDate($item, $t);
    if (!$d) return '';
    $withTime = in_array($t, ['reminder', 'note'], true);
    if ($t === 'event' && !empty($item['is_all_day'])) $withTime = false;
    return formatDate($d, $withTime);
}

function itemUrl(array $item, string $t): string {
    return match($t) {
        'task'     => 'todos.php?edit=' . $item['id'],
        'reminder' => 'reminders.php?edit=' . $item['id'],
        'event'    => 'calendar.php?event=' . $item['id'],
        'note'     => 'notes.php?edit=' . $item['id'],
        'habit'    => 'habits.php',
        default    => '#',
    };
}

function qs(array $override = []): string {
    $p = $_GET;
    foreach ($override as $k => $v) {
        if ($v === null || $v === '') unset($p[$k]);
        else $p[$k] = $v;
    }
    return http_build_query($p);
}

$hasActiveFilters = ($type !== 'all' || $status !== 'all' || $priority !== 'all' || $category > 0 || $search !== '' || $date_from !== '' || $date_to !== '' || $trash);

require_once 'includes/header.php';
?>

<!-- ═══════════════════════════════════════════════════════════
     Header
═══════════════════════════════════════════════════════════ -->
<div class="ev-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h4><i class="bi bi-collection me-2"></i> همه‌چیز</h4>
            <p>همه‌ی کارها، یادداشت‌ها، رویدادها و عادت‌ها در یک نگاه</p>
        </div>
        <div class="dropdown">
            <a class="ev-add-btn dropdown-toggle" data-bs-toggle="dropdown" href="#" role="button">
                <i class="bi bi-plus-lg"></i> افزودن
            </a>
            <ul class="dropdown-menu dropdown-menu-end">
                <?php if ($can_todos): ?>
                    <li><a class="dropdown-item" href="todos.php"><i class="bi bi-check2-square me-2"></i>کار</a></li>
                <?php endif; ?>
                <?php if ($can_reminders): ?>
                    <li><a class="dropdown-item" href="reminders.php"><i class="bi bi-bell me-2"></i>یادآور</a></li>
                <?php endif; ?>
                <?php if ($can_events): ?>
                    <li><a class="dropdown-item" href="calendar.php"><i class="bi bi-calendar-event me-2"></i>رویداد</a></li>
                <?php endif; ?>
                <?php if ($can_notes): ?>
                    <li><a class="dropdown-item" href="notes.php"><i class="bi bi-journal-text me-2"></i>یادداشت</a></li>
                <?php endif; ?>
                <?php if ($can_habits): ?>
                    <li><a class="dropdown-item" href="habits.php"><i class="bi bi-check-circle me-2"></i>عادت</a></li>
                <?php endif; ?>
            </ul>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Stat cards (as filters)
═══════════════════════════════════════════════════════════ -->
<div class="row g-2 mb-4">
    <?php
    $statsConfig = [
        'task'     => ['primary',   'check2-square',  'کارها'],
        'reminder' => ['warning',   'bell',           'یادآورها'],
        'event'    => ['info',      'calendar-event', 'رویدادها'],
        'note'  => ['secondary', 'journal-text',   'یادداشت‌ها'],
        'habit' => ['success',   'check-circle',   'عادت‌ها'],
    ];
    $statsPermissions = [
        'task' => $can_todos,
        'reminder' => $can_reminders,
        'event' => $can_events,
        'note' => $can_notes,
        'habit' => $can_habits,
    ];
    foreach ($statsConfig as $t => [$color, $icon, $label]):
        if (!$statsPermissions[$t]) continue;
        $active = $type === $t;
    ?>
        <div class="col-6 col-md-3">
            <a href="?<?= qs(['type' => $active ? null : $t, 'page' => null]) ?>" class="ev-stat">
                <div class="card h-100 <?= $active ? 'active' : '' ?>">
                    <div class="card-body text-center py-3">
                        <div class="stat-icon <?= $color ?> mx-auto">
                            <i class="bi bi-<?= $icon ?>"></i>
                        </div>
                        <div class="stat-number"><?= $stats[$t] ?></div>
                        <small class="text-muted"><?= $label ?></small>
                    </div>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Filter bar
═══════════════════════════════════════════════════════════ -->
<form method="GET" class="ev-filter-card">
    <?php if ($type !== 'all'): ?><input type="hidden" name="type" value="<?= e($type) ?>"><?php endif; ?>

    <div class="ev-filter-row mb-3">
        <div class="flex-grow-1" style="min-width: 200px;">
            <div class="input-group">
                <span class="input-group-text bg-transparent border-end-0">
                    <i class="bi bi-search text-muted"></i>
                </span>
                <input type="text" name="q" class="form-control border-start-0"
                       placeholder="جستجو در عنوان، متن، تگ‌ها..."
                       value="<?= e($search) ?>">
            </div>
        </div>

        <div class="d-flex gap-2 flex-wrap">
            <a href="?<?= qs(['status' => null]) ?>" class="ev-chip <?= $status === 'all'    ? 'active' : '' ?>">
                <i class="bi bi-list-ul"></i> همه
            </a>
            <a href="?<?= qs(['status' => 'active']) ?>" class="ev-chip <?= $status === 'active' ? 'active' : '' ?>">
                <i class="bi bi-hourglass-split"></i> فعال
            </a>
            <a href="?<?= qs(['status' => 'done']) ?>" class="ev-chip <?= $status === 'done'   ? 'active' : '' ?>">
                <i class="bi bi-check2-all"></i> انجام‌شده
            </a>
            <a href="?<?= qs(['trash' => $trash ? null : '1']) ?>" class="ev-chip danger <?= $trash ? 'active' : '' ?>">
                <i class="bi bi-trash"></i> سطل زباله
            </a>
        </div>

        <div class="ms-auto">
            <select name="sort" class="form-select form-select-sm" style="min-width: 140px;"
                    onchange="this.form.submit()">
                <option value="date"     <?= $sort === 'date'     ? 'selected' : '' ?>>تاریخ</option>
                <option value="newest"   <?= $sort === 'newest'   ? 'selected' : '' ?>>جدیدترین</option>
                <option value="oldest"   <?= $sort === 'oldest'   ? 'selected' : '' ?>>قدیمی‌ترین</option>
                <option value="priority" <?= $sort === 'priority' ? 'selected' : '' ?>>اولویت</option>
                <option value="title"    <?= $sort === 'title'    ? 'selected' : '' ?>>عنوان (الفبا)</option>
            </select>
        </div>
    </div>

    <div class="d-flex gap-2 flex-wrap align-items-center">
        <button class="ev-chip" type="button" data-bs-toggle="collapse" data-bs-target="#advFilter"
                style="border:none; background:transparent; padding-left:0">
            <i class="bi bi-funnel"></i> فیلترهای پیشرفته
        </button>

        <?php if ($hasActiveFilters): ?>
            <a href="everything.php" class="ev-chip" style="background:rgba(220,53,69,.1); color:#dc3545; border-color:rgba(220,53,69,.2)">
                <i class="bi bi-x-circle"></i> پاک کردن فیلترها
            </a>
        <?php endif; ?>

        <span class="ms-auto text-muted small">
            <strong><?= number_format($total) ?></strong> مورد
        </span>
    </div>

    <div class="collapse mt-3 <?= ($priority !== 'all' || $category > 0 || $date_from !== '' || $date_to !== '') ? 'show' : '' ?>" id="advFilter">
        <div class="row g-2">
            <div class="col-md-3">
                <label class="form-label small text-muted">اولویت</label>
                <select name="priority" class="form-select form-select-sm">
                    <option value="all">همه</option>
                    <option value="high"   <?= $priority === 'high'   ? 'selected' : '' ?>>بالا</option>
                    <option value="medium" <?= $priority === 'medium' ? 'selected' : '' ?>>متوسط</option>
                    <option value="low"    <?= $priority === 'low'    ? 'selected' : '' ?>>پایین</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small text-muted">دسته</label>
                <select name="category" class="form-select form-select-sm">
                    <option value="">همه</option>
                    <?php foreach ($catMap as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= $category === (int)$c['id'] ? 'selected' : '' ?>>
                            <?= e($c['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small text-muted">از تاریخ</label>
                <input type="date" name="from" class="form-control form-control-sm" value="<?= e($date_from) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label small text-muted">تا تاریخ</label>
                <input type="date" name="to" class="form-control form-control-sm" value="<?= e($date_to) ?>">
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="bi bi-check2"></i> اعمال فیلتر
                </button>
            </div>
        </div>
    </div>
</form>

<!-- ═══════════════════════════════════════════════════════════
     Items list
═══════════════════════════════════════════════════════════ -->
<?php if (empty($items)): ?>

    <div class="card">
        <?php if ($hasActiveFilters): ?>
            <?= renderEmptyState(
                'search',
                'چیزی پیدا نشد',
                'با فیلترهای دیگه امتحان کن یا فیلترها رو پاک کن.',
                'everything.php',
                'پاک کردن فیلترها',
                'info'
            ) ?>
        <?php else: ?>
            <?= renderEmptyState(
                'everything',
                'این‌جا خالیه',
                'اولین آیتم رو اضافه کن تا شروع کنیم.',
                '', '', 'primary'
            ) ?>
        <?php endif; ?>
    </div>

<?php else: ?>
    <div class="d-flex flex-column gap-2">
        <?php foreach ($items as $item):
            $effType = effectiveType($item);
            $meta    = typeMeta($effType);
            $dateStr = itemDateDisplay($item, $effType);
            $isDeleted = !empty($item['deleted_at']);
            $url = $isDeleted ? 'trash.php' : itemUrl($item, $effType);
            $isDone = !empty($item['is_done']);

            $itemClasses = 'ev-item';
            if ($isDeleted) $itemClasses .= ' is-deleted';
            if ($isDone)    $itemClasses .= ' is-done';
        ?>
            <a href="<?= e($url) ?>" class="<?= $itemClasses ?>">
                <div class="d-flex gap-3 align-items-start">
                    <div class="ev-item-icon <?= $meta['color'] ?>">
                        <i class="bi <?= $meta['icon'] ?>"></i>
                    </div>

                    <div class="flex-grow-1" style="min-width:0;">
                        <div class="ev-item-title">
                            <?php if (!empty($item['is_pinned'])): ?>
                                <i class="bi bi-pin-angle-fill text-warning"></i>
                            <?php endif; ?>
                            <span class="<?= $isDone ? 'text-decoration-line-through text-muted' : '' ?>">
                                <?= e($item['title']) ?>
                            </span>
                            <?php if ($isDone): ?>
                                <i class="bi bi-check-circle-fill text-success"></i>
                            <?php endif; ?>
                            <?php if ($isDeleted): ?>
                                <span class="badge bg-danger">حذف‌شده</span>
                            <?php endif; ?>
                        </div>

                        <?php if (!empty($item['content'])): ?>
                            <div class="text-muted small" style="display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;">
                                <?= e(everythingTextExcerpt((string)$item['content'], 150)) ?>
                            </div>
                        <?php endif; ?>

                        <div class="ev-item-meta">
                            <span class="badge bg-<?= $meta['color'] ?>"><?= $meta['label'] ?></span>
                            <?php if ($dateStr): ?>
                                <span><i class="bi bi-calendar"></i> <?= e($dateStr) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($item['priority']) && in_array($item['item_type'], ['task', 'event'], true)): ?>
                                <span class="badge bg-<?= $item['priority'] === 'high' ? 'danger' : ($item['priority'] === 'medium' ? 'warning' : 'success') ?>">
                                    <?= $item['priority'] === 'high' ? 'بالا' : ($item['priority'] === 'medium' ? 'متوسط' : 'پایین') ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($item['category_id']) && isset($catMap[$item['category_id']])): ?>
                                <span class="badge" style="background:<?= e($catMap[$item['category_id']]['color']) ?>">
                                    <?= e($catMap[$item['category_id']]['name']) ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($item['tags'])): ?>
                                <?php foreach (explode(',', $item['tags']) as $tag): ?>
                                    <?php if (trim($tag) !== ''): ?>
                                        <span class="badge bg-light text-dark">
                                            <i class="bi bi-tag"></i> <?= e(trim($tag)) ?>
                                        </span>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="text-muted" style="flex-shrink:0;">
                        <i class="bi bi-chevron-left"></i>
                    </div>
                </div>
            </a>
        <?php endforeach; ?>
    </div>

    <!-- Pagination -->
    <?php if ($total_pages > 1): ?>
        <nav class="mt-4">
            <ul class="pagination ev-pagination justify-content-center">
                <?php if ($page > 1): ?>
                    <li class="page-item">
                        <a class="page-link" href="?<?= qs(['page' => $page - 1]) ?>">
                            <i class="bi bi-chevron-right"></i>
                        </a>
                    </li>
                <?php endif; ?>

                <?php
                $start = max(1, $page - 2);
                $end = min($total_pages, $page + 2);
                if ($start > 1) {
                    echo '<li class="page-item"><a class="page-link" href="?' . qs(['page' => 1]) . '">1</a></li>';
                    if ($start > 2) echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
                }
                for ($i = $start; $i <= $end; $i++):
                ?>
                    <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                        <a class="page-link" href="?<?= qs(['page' => $i]) ?>"><?= $i ?></a>
                    </li>
                <?php endfor; ?>
                <?php if ($end < $total_pages): ?>
                    <?php if ($end < $total_pages - 1): ?>
                        <li class="page-item disabled"><span class="page-link">…</span></li>
                    <?php endif; ?>
                    <li class="page-item">
                        <a class="page-link" href="?<?= qs(['page' => $total_pages]) ?>"><?= $total_pages ?></a>
                    </li>
                <?php endif; ?>

                <?php if ($page < $total_pages): ?>
                    <li class="page-item">
                        <a class="page-link" href="?<?= qs(['page' => $page + 1]) ?>">
                            <i class="bi bi-chevron-left"></i>
                        </a>
                    </li>
                <?php endif; ?>
            </ul>
        </nav>
    <?php endif; ?>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>