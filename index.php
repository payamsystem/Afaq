<?php
require_once 'config.php';
requireLogin();

$current_page = 'dashboard';
$page_title = 'داشبورد';
$uid = currentUserId();
$t = function($k, $f = null) {
    return function_exists('__') ? __($k, $f ?? $k) : ($f ?? $k);
};

// کنترل دسترسی داشبورد؛ در نبود تابع مجوزدهی، دسترسی ماژول‌ها بسته است.
$canViewTodos = function_exists('canAccess') && canAccess('todos');
$canManageTodos = $canViewTodos;
$canViewReminders = function_exists('canAccess') && canAccess('reminders');
$canViewEvents = function_exists('canAccess') && canAccess('events');
$canViewNotes = function_exists('canAccess') && canAccess('notes');
$canViewHabits = function_exists('canAccess') && canAccess('habits');

// ─── افزودن سریع کار ───
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['quick_todo'])) {
    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    if (!$canManageTodos) {
        http_response_code(403);
        exit('شما اجازه افزودن کار را ندارید.');
    }

    $title = trim((string)($_POST['quick_todo'] ?? ''));
    if ($title !== '') {
        // محدودیت طول بر اساس نویسه، نه بایت؛ تا UTF-8 در هاست فاقد mbstring خراب نشود.
        if (function_exists('mb_substr')) {
            $title = mb_substr($title, 0, 255, 'UTF-8');
        } elseif (preg_match_all('/./us', $title, $titleChars) !== false) {
            $title = implode('', array_slice($titleChars[0], 0, 255));
        } else {
            $title = substr($title, 0, 255);
        }
        $stmt = $pdo->prepare("
            INSERT INTO items (user_id, item_type, title, priority, remind_at)
            VALUES (?, 'task', ?, 'medium', NULL)
        ");
        $stmt->execute([$uid, $title]);
        header('Location: index.php?added=1');
        exit;
    }
}

$today = date('Y-m-d');

// ═══════════════════════════════════════════════════════════
// آمار کلی؛ هر آمار فقط با مجوز همان ماژول خوانده می‌شود.
// ═══════════════════════════════════════════════════════════
$stats = [
    'todos_pending' => 0,
    'todos_done' => 0,
    'todos_overdue' => 0,
    'notes' => 0,
    'reminders' => 0,
];

if ($canViewTodos) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM items
        WHERE user_id = ? AND item_type='task' AND remind_at IS NULL AND is_done = 0 AND deleted_at IS NULL
    ");
    $stmt->execute([$uid]);
    $stats['todos_pending'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM items
        WHERE user_id = ? AND item_type='task' AND remind_at IS NULL AND is_done = 1 AND deleted_at IS NULL
    ");
    $stmt->execute([$uid]);
    $stats['todos_done'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM items
        WHERE user_id = ? AND item_type='task' AND remind_at IS NULL AND is_done = 0
          AND deleted_at IS NULL AND due_at IS NOT NULL AND DATE(due_at) < ?
    ");
    $stmt->execute([$uid, $today]);
    $stats['todos_overdue'] = (int)$stmt->fetchColumn();
}

if ($canViewNotes) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM items
        WHERE user_id = ? AND item_type='note' AND deleted_at IS NULL
    ");
    $stmt->execute([$uid]);
    $stats['notes'] = (int)$stmt->fetchColumn();
}

if ($canViewReminders) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM items
        WHERE user_id = ? AND item_type='task' AND remind_at IS NOT NULL AND is_done = 0
          AND deleted_at IS NULL AND remind_at >= NOW()
    ");
    $stmt->execute([$uid]);
    $stats['reminders'] = (int)$stmt->fetchColumn();
}

$priorityData = ['high' => 0, 'medium' => 0, 'low' => 0];
$weekLabels = $weekValues = $monthLabels = $monthValues = [];
if ($canViewTodos) {
// ═══════════════════════════════════════════════════════════
// چارت ۱: توزیع کارها بر اساس اولویت
// ═══════════════════════════════════════════════════════════
$stmt = $pdo->prepare("
    SELECT priority, COUNT(*) as c
    FROM items
    WHERE user_id = ? AND item_type='task' AND remind_at IS NULL
      AND is_done = 0 AND deleted_at IS NULL
    GROUP BY priority
");
$stmt->execute([$uid]);
$prioRows = $stmt->fetchAll();

$priorityData = ['high' => 0, 'medium' => 0, 'low' => 0];
foreach ($prioRows as $r) {
    if (isset($priorityData[$r['priority']])) {
        $priorityData[$r['priority']] = (int)$r['c'];
    }
}

// ═══════════════════════════════════════════════════════════
// چارت ۲: کارهای انجام‌شده در ۷ روز اخیر (بر اساس آخرین ویرایش؛ completed_at در جدول وجود ندارد)
// ═══════════════════════════════════════════════════════════
$weekLabels = [];
$weekValues = [];
$weekDays = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنج‌شنبه', 'جمعه', 'شنبه'];

// یک کوئری برای همه‌ی ۷ روز
$weekStart = date('Y-m-d', strtotime('-6 days'));
$weekEnd   = date('Y-m-d');

$stmt = $pdo->prepare("
    SELECT DATE(updated_at) AS d, COUNT(*) AS c
    FROM items
    WHERE user_id = ? AND item_type='task' AND remind_at IS NULL
      AND is_done = 1 AND deleted_at IS NULL
      AND DATE(updated_at) BETWEEN ? AND ?
    GROUP BY DATE(updated_at)
");
$stmt->execute([$uid, $weekStart, $weekEnd]);
$weekCounts = [];
foreach ($stmt->fetchAll() as $row) {
    $weekCounts[$row['d']] = (int)$row['c'];
}

for ($i = 6; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days"));
    $weekLabels[] = $weekDays[(int)date('w', strtotime($date))];
    $weekValues[] = $weekCounts[$date] ?? 0;
}
// ═══════════════════════════════════════════════════════════
// چارت ۳: روند ۳۰ روزه (بر اساس آخرین ویرایش؛ completed_at در جدول وجود ندارد)
// ═══════════════════════════════════════════════════════════
$monthLabels = [];
$monthValues = [];

$monthStart = date('Y-m-d', strtotime('-29 days'));
$monthEnd   = date('Y-m-d');

$stmt = $pdo->prepare("
    SELECT DATE(updated_at) AS d, COUNT(*) AS c
    FROM items
    WHERE user_id = ? AND item_type='task' AND remind_at IS NULL
      AND is_done = 1 AND deleted_at IS NULL
      AND DATE(updated_at) BETWEEN ? AND ?
    GROUP BY DATE(updated_at)
");
$stmt->execute([$uid, $monthStart, $monthEnd]);
$monthCounts = [];
foreach ($stmt->fetchAll() as $row) {
    $monthCounts[$row['d']] = (int)$row['c'];
}

for ($i = 29; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days"));
    $monthLabels[] = jdate('m/d', strtotime($date));
    $monthValues[] = $monthCounts[$date] ?? 0;
}

}
// ═══════════════════════════════════════════════════════════
// برنامه امروز از Kernel
// ═══════════════════════════════════════════════════════════
$todayItems = [];
try {
    $kernel = \App\Core\Kernel::boot($pdo);
    $todayRange = \App\Core\Foundation\DateRange::singleDay(new \DateTimeImmutable('today'));
    $todayItems = $kernel->collectTimeline($uid, $todayRange);
    $moduleAccess = [
        'todos' => $canViewTodos,
        'reminders' => $canViewReminders,
        'events' => $canViewEvents,
        'notes' => $canViewNotes,
        'habits' => $canViewHabits,
    ];
    $todayItems = array_values(array_filter($todayItems, static function ($item) use ($moduleAccess) {
        return isset($moduleAccess[$item->module]) && $moduleAccess[$item->module] === true;
    }));
} catch (Throwable $e) {
    error_log('Dashboard timeline error: ' . $e->getMessage());
}

// ─── کارهای مهم ───
$upcoming_todos = [];
if ($canViewTodos) {
    $stmt = $pdo->prepare("
        SELECT * FROM items
        WHERE user_id = ? AND item_type='task' AND remind_at IS NULL AND is_done = 0 AND deleted_at IS NULL
        ORDER BY CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END, due_at ASC
        LIMIT 5
    ");
    $stmt->execute([$uid]);
    $upcoming_todos = $stmt->fetchAll();
}

// ─── یادآورهای نزدیک ───
$upcoming_reminders = [];
if ($canViewReminders) {
    $stmt = $pdo->prepare("
        SELECT * FROM items
        WHERE user_id = ? AND item_type='task' AND remind_at IS NOT NULL
          AND is_done = 0 AND deleted_at IS NULL AND remind_at >= NOW()
        ORDER BY remind_at ASC LIMIT 4
    ");
    $stmt->execute([$uid]);
    $upcoming_reminders = $stmt->fetchAll();
}

if ($canViewEvents) {
    // ─── رویدادهای پیش‌رو ───
    $stmt = $pdo->prepare("
        SELECT id, title, content, start_at, end_at
        FROM items
        WHERE user_id = ? AND item_type = 'event'
          AND deleted_at IS NULL AND DATE(start_at) >= CURDATE()
        ORDER BY start_at ASC, id ASC
        LIMIT 5
    ");
    $stmt->execute([$uid]);
    $upcoming_events = $stmt->fetchAll();
} else {
    $upcoming_events = [];
}

// ─── آخرین یادداشت‌ها ───
$recent_notes = [];
if ($canViewNotes) {
    $stmt = $pdo->prepare("
        SELECT * FROM items
        WHERE user_id = ? AND item_type='note' AND deleted_at IS NULL
        ORDER BY updated_at DESC LIMIT 4
    ");
    $stmt->execute([$uid]);
    $recent_notes = $stmt->fetchAll();
}

// ─── آب‌وهوا (با کش ۱۵ دقیقه) ───
$weather = null;
$weatherCache = $_SESSION['weather_cache'] ?? null;
if (
    is_array($weatherCache)
    && isset($weatherCache['ts'], $weatherCache['data'])
    && is_numeric($weatherCache['ts'])
    && (time() - (int)$weatherCache['ts'] < 900)
    && (time() - (int)$weatherCache['ts'] >= 0)
    && is_array($weatherCache['data'])
    && isset($weatherCache['data']['temperature_2m'], $weatherCache['data']['desc'], $weatherCache['data']['icon'])
) {
    $weather = $weatherCache['data'];
} else {
    try {
        // مختصات تنظیمات را به عدد محدود می‌کنیم تا ورودی نامعتبر وارد URL نشود.
        $lat = filter_var(getSetting('weather_lat', '35.69'), FILTER_VALIDATE_FLOAT);
        $lon = filter_var(getSetting('weather_lon', '51.39'), FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lat < -90 || $lat > 90) $lat = 35.69;
        if ($lon === false || $lon < -180 || $lon > 180) $lon = 51.39;
        $url = 'https://api.open-meteo.com/v1/forecast?latitude=' . rawurlencode((string)$lat)
             . '&longitude=' . rawurlencode((string)$lon)
             . '&current=temperature_2m,weather_code&timezone=Asia%2FTehran';
        $ctx = stream_context_create(['http' => ['timeout' => 3]]);
        $json = @file_get_contents($url, false, $ctx);
        if ($json) {
            $data = json_decode($json, true);
            if (
                is_array($data)
                && isset($data['current']['temperature_2m'], $data['current']['weather_code'])
                && is_numeric($data['current']['temperature_2m'])
                && is_numeric($data['current']['weather_code'])
            ) {
                $weather = $data['current'];
                $codes = [
                    0=>['آفتابی','sun'],1=>['عمدتاً صاف','sun'],2=>['نیمه‌ابری','cloud-sun'],3=>['ابری','cloud'],
                    45=>['مه‌آلود','cloud-fog'],48=>['مه‌آلود','cloud-fog'],
                    51=>['نم‌نم باران','cloud-drizzle'],61=>['بارانی','cloud-rain'],63=>['باران شدید','cloud-rain-heavy'],
                    71=>['برفی','cloud-snow'],80=>['رگبار','cloud-rain'],95=>['رعد و برق','cloud-lightning'],
                ];
                $meta = $codes[$weather['weather_code']] ?? ['نامشخص','cloud'];
                $weather['desc'] = $meta[0];
                $weather['icon'] = $meta[1];
                $_SESSION['weather_cache'] = ['ts' => time(), 'data' => $weather];
            }
        }
    } catch (Throwable $e) {
        error_log('Dashboard weather error: ' . $e->getMessage());
    }
}

require_once 'includes/header.php';
?>

<style>
/* ─── Dashboard ─── */
.dash-hero {
    background: linear-gradient(135deg, #1e3a5f 0%, #0d6efd 100%);
    border-radius: 20px;
    padding: 2rem;
    color: #fff;
    margin-bottom: 1.5rem;
    position: relative;
    overflow: hidden;
}
.dash-hero::before {
    content: '';
    position: absolute;
    top: -100px; left: -100px;
    width: 300px; height: 300px;
    background: radial-gradient(circle, rgba(255,255,255,.1), transparent 70%);
    pointer-events: none;
}
.dash-hero h3 { color: #fff; font-weight: 700; margin: 0 0 .25rem; }
.dash-hero .text-muted { color: rgba(255,255,255,.75) !important; }
.dash-weather-badge {
    background: rgba(255,255,255,.15);
    backdrop-filter: blur(10px);
    border: 1px solid rgba(255,255,255,.2);
    border-radius: 16px;
    padding: .75rem 1.25rem;
    display: flex;
    align-items: center;
    gap: 1rem;
    color: #fff;
}
.dash-weather-badge .bi { font-size: 2rem; opacity: .9; }
.dash-weather-badge .temp { font-size: 1.75rem; font-weight: 700; line-height: 1; }
.dash-weather-badge .desc { font-size: .85rem; opacity: .85; }

/* Stat cards */
.dash-stat { display: block; text-decoration: none; color: inherit; transition: transform .2s; }
.dash-stat:hover { transform: translateY(-3px); color: inherit; }
.dash-stat .card { border-radius: 16px; overflow: hidden; }
.dash-stat .stat-icon {
    width: 48px; height: 48px; border-radius: 12px;
    display: inline-flex; align-items: center; justify-content: center;
    font-size: 1.4rem; color: #fff;
    box-shadow: 0 4px 12px rgba(0,0,0,.15);
}
.dash-stat .stat-icon.primary { background: linear-gradient(135deg, #0d6efd, #0b5ed7); }
.dash-stat .stat-icon.success { background: linear-gradient(135deg, #198754, #157347); }
.dash-stat .stat-icon.warning { background: linear-gradient(135deg, #ffc107, #f0ad00); color: #333; }
.dash-stat .stat-icon.info    { background: linear-gradient(135deg, #0dcaf0, #0aa2c0); }
.dash-stat .stat-icon.danger  { background: linear-gradient(135deg, #dc3545, #b02a37); }
.dash-stat .stat-number { font-size: 2rem; font-weight: 800; line-height: 1; margin: .75rem 0 .25rem; }
.dash-stat .stat-label { font-size: .85rem; color: var(--ds-text-muted); font-weight: 500; }

/* Chart cards */
.chart-card {
    background: var(--ds-surface);
    border: 1px solid var(--ds-border);
    border-radius: 16px;
    padding: 1.25rem;
    height: 100%;
    box-shadow: 0 2px 8px rgba(0,0,0,.04);
}
.chart-card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 1rem;
}
.chart-card-header h6 {
    margin: 0;
    font-weight: 700;
    font-size: .95rem;
    display: flex;
    align-items: center;
    gap: .5rem;
}
.chart-card-header .badge {
    font-size: .72rem;
    font-weight: 600;
}
.chart-wrapper {
    position: relative;
    height: 240px;
}
.chart-wrapper.small { height: 200px; }

/* Donut legend */
.donut-legend {
    display: flex;
    flex-direction: column;
    gap: .5rem;
    margin-top: 1rem;
}
.donut-legend-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: .4rem .6rem;
    background: var(--ds-bg);
    border-radius: 8px;
    font-size: .85rem;
}
.donut-legend-label {
    display: flex;
    align-items: center;
    gap: .5rem;
}
.donut-legend-dot {
    width: 12px;
    height: 12px;
    border-radius: 4px;
}
.donut-legend-value {
    font-weight: 700;
    font-size: .9rem;
}

/* Timeline */
.dash-timeline-item {
    display: flex;
    gap: .85rem;
    padding: .75rem 0;
    border-bottom: 1px solid var(--ds-border);
    text-decoration: none;
    color: inherit;
    transition: background .15s;
    border-radius: 8px;
    padding-right: .5rem;
}
.dash-timeline-item:hover { background: rgba(13,110,253,.04); color: inherit; }
.dash-timeline-item:last-child { border-bottom: none; }
.dash-timeline-icon {
    width: 36px; height: 36px; border-radius: 10px;
    display: inline-flex; align-items: center; justify-content: center;
    font-size: 1rem; flex-shrink: 0;
}
.dash-timeline-icon.event    { background: rgba(13,202,240,.15); color: #0aa2c0; }
.dash-timeline-icon.todo     { background: rgba(13,110,253,.15); color: #0d6efd; }
.dash-timeline-icon.reminder { background: rgba(255,193,7,.2);  color: #b8860b; }
.dash-timeline-icon.note     { background: rgba(108,117,125,.15); color: #6c757d; }
.dash-timeline-icon.habit    { background: rgba(25,135,84,.15);  color: #198754; }
.dash-timeline-icon.transaction { background: rgba(25,135,84,.15); color: #198754; }
.dash-timeline-time {
    font-size: .78rem; color: var(--ds-text-muted);
    font-variant-numeric: tabular-nums;
    flex-shrink: 0; padding-top: 2px;
}
.dash-priority-high   { border-right: 3px solid #dc3545; padding-right: .75rem; }
.dash-priority-medium { border-right: 3px solid #ffc107; padding-right: .75rem; }
.dash-priority-low    { border-right: 3px solid #28a745; padding-right: .75rem; }

/* Notes grid */
.dash-note-card {
    border: 1px solid var(--ds-border);
    border-radius: 12px;
    padding: 1rem;
    height: 100%;
    transition: all .2s;
    text-decoration: none;
    color: inherit;
    display: block;
}
.dash-note-card:hover {
    border-color: var(--ds-primary);
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(13,110,253,.1);
    color: inherit;
}
.dash-note-card .note-title { font-weight: 600; margin-bottom: .5rem; display: flex; align-items: center; gap: .25rem; }
.dash-note-card .note-preview {
    font-size: .85rem; color: var(--ds-text-muted);
    display: -webkit-box; -webkit-line-clamp: 2;
    -webkit-box-orient: vertical; overflow: hidden;
    margin-bottom: .5rem; min-height: 2.5em;
}
.dash-note-card .note-date { font-size: .75rem; color: var(--ds-text-muted); }

/* Empty */
.dash-empty {
    text-align: center; padding: 2rem 1rem;
    color: var(--ds-text-muted);
}
.dash-empty i { font-size: 2.5rem; display: block; margin-bottom: .5rem; opacity: .4; }

/* Section header */
.dash-section-header {
    display: flex; justify-content: space-between; align-items: center;
    margin-bottom: .75rem; padding: 0 .25rem;
}
.dash-section-header h6 {
    margin: 0; font-weight: 700;
    display: flex; align-items: center; gap: .5rem;
}

@media (max-width: 768px) {
    .dash-hero { padding: 1.25rem; }
    .dash-hero h3 { font-size: 1.1rem; }
    .dash-weather-badge { padding: .5rem .85rem; }
    .dash-weather-badge .bi { font-size: 1.5rem; }
    .dash-weather-badge .temp { font-size: 1.25rem; }
    .dash-stat .stat-number { font-size: 1.5rem; }
    .chart-wrapper { height: 200px; }
}
</style>

<!-- ═══════════════════════════════════════════════════════════
     HERO
═══════════════════════════════════════════════════════════ -->
<div class="dash-hero">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h3><?= $t('welcome', 'سلام') ?>، <?= e($_SESSION['username']) ?> 👋</h3>
            <p class="text-muted mb-0" style="font-size: 0.95rem">
                <?= jdate('l j F Y') ?>
                <span class="mx-2">·</span>
                <span id="clockTime"><?= date('H:i') ?></span>
            </p>
        </div>
        <?php if ($weather): ?>
            <div class="dash-weather-badge">
                <i class="bi bi-<?= e($weather['icon'] ?? 'cloud') ?>"></i>
                <div>
                    <div class="temp"><?= round($weather['temperature_2m']) ?>°</div>
                    <div class="desc"><?= e($weather['desc']) ?></div>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
setInterval(() => {
    const now = new Date();
    const el = document.getElementById('clockTime');
    if (el) el.textContent = String(now.getHours()).padStart(2,'0') + ':' + String(now.getMinutes()).padStart(2,'0');
}, 1000);
</script>

<?php if (isset($_GET['added'])): ?>
    <div class="alert alert-success alert-dismissible fade show py-2" data-no-toast>
        <?= $t('todo_added', 'کار اضافه شد.') ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Quick add
═══════════════════════════════════════════════════════════ -->
<?php if ($canManageTodos): ?>
<div class="card mb-4">
    <div class="card-body py-3">
        <form method="POST" class="d-flex gap-2">
            <?= csrfField() ?>
            <input type="text" name="quick_todo" class="form-control form-control-lg"
                   placeholder="<?= e($t('quick_add', 'افزودن سریع کار جدید...')) ?>" required>
            <button type="submit" class="btn btn-primary text-nowrap px-4">
                <i class="bi bi-plus-lg"></i>
            </button>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Stats
═══════════════════════════════════════════════════════════ -->
<div class="row g-3 mb-4">
    <?php if ($canViewTodos): ?>
    <div class="col-6 col-md-3">
        <a href="todos.php?filter=active" class="dash-stat">
            <div class="card h-100">
                <div class="card-body text-center py-4">
                    <div class="stat-icon primary mx-auto"><i class="bi bi-check2-square"></i></div>
                    <div class="stat-number text-primary"><?= $stats['todos_pending'] ?></div>
                    <div class="stat-label"><?= $t('pending_todos', 'کار باقی‌مانده') ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="todos.php?filter=done" class="dash-stat">
            <div class="card h-100">
                <div class="card-body text-center py-4">
                    <div class="stat-icon success mx-auto"><i class="bi bi-check-circle"></i></div>
                    <div class="stat-number text-success"><?= $stats['todos_done'] ?></div>
                    <div class="stat-label"><?= $t('done_todos', 'انجام‌شده') ?></div>
                </div>
            </div>
        </a>
    </div>
    <?php endif; ?>
    <?php if ($canViewReminders): ?>
    <div class="col-6 col-md-3">
        <a href="reminders.php" class="dash-stat">
            <div class="card h-100">
                <div class="card-body text-center py-4">
                    <div class="stat-icon warning mx-auto"><i class="bi bi-bell"></i></div>
                    <div class="stat-number text-warning"><?= $stats['reminders'] ?></div>
                    <div class="stat-label"><?= $t('active_reminders', 'یادآور فعال') ?></div>
                </div>
            </div>
        </a>
    </div>
    <?php endif; ?>
    <?php if ($canViewNotes): ?>
    <div class="col-6 col-md-3">
        <a href="notes.php" class="dash-stat">
            <div class="card h-100">
                <div class="card-body text-center py-4">
                    <div class="stat-icon info mx-auto"><i class="bi bi-journal-text"></i></div>
                    <div class="stat-number text-info"><?= $stats['notes'] ?></div>
                    <div class="stat-label"><?= $t('notes_count', 'یادداشت') ?></div>
                </div>
            </div>
        </a>
    </div>
    <?php endif; ?>
</div>

<?php if ($canViewTodos && $stats['todos_overdue'] > 0): ?>
<div class="alert alert-danger d-flex align-items-center justify-content-between mb-4" data-no-toast>
    <div>
        <i class="bi bi-exclamation-triangle-fill me-2"></i>
        <strong><?= $stats['todos_overdue'] ?></strong> کار عقب‌افتاده داری!
    </div>
    <a href="todos.php?filter=active" class="btn btn-sm btn-outline-danger">مشاهده</a>
</div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     CHARTS
═══════════════════════════════════════════════════════════ -->
<?php if ($canViewTodos): ?>
<div class="row g-3 mb-4">

    <!-- Donut: توزیع اولویت -->
    <div class="col-lg-4">
        <div class="chart-card">
            <div class="chart-card-header">
                <h6><i class="bi bi-pie-chart-fill text-primary"></i> توزیع اولویت</h6>
                <span class="badge bg-primary bg-opacity-10 text-primary">
                    <?= array_sum($priorityData) ?> کار
                </span>
            </div>
            <div class="chart-wrapper small">
                <canvas id="priorityChart"></canvas>
            </div>
            <div class="donut-legend">
                <div class="donut-legend-item">
                    <span class="donut-legend-label">
                        <span class="donut-legend-dot" style="background:#dc3545"></span> بالا
                    </span>
                    <span class="donut-legend-value"><?= $priorityData['high'] ?></span>
                </div>
                <div class="donut-legend-item">
                    <span class="donut-legend-label">
                        <span class="donut-legend-dot" style="background:#ffc107"></span> متوسط
                    </span>
                    <span class="donut-legend-value"><?= $priorityData['medium'] ?></span>
                </div>
                <div class="donut-legend-item">
                    <span class="donut-legend-label">
                        <span class="donut-legend-dot" style="background:#28a745"></span> پایین
                    </span>
                    <span class="donut-legend-value"><?= $priorityData['low'] ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Bar: ۷ روز اخیر -->
    <div class="col-lg-8">
        <div class="chart-card">
            <div class="chart-card-header">
                <h6><i class="bi bi-bar-chart-fill text-success"></i> آخرین به‌روزرسانی کارهای تکمیل‌شده (۷ روز)</h6>
                <span class="badge bg-success bg-opacity-10 text-success">
                    <?= array_sum($weekValues) ?> کار با آخرین ویرایش
                </span>
            </div>
            <div class="chart-wrapper small">
                <canvas id="weekChart"></canvas>
            </div>
        </div>
    </div>

</div>

<!-- Line chart: ۳۰ روز -->
<div class="row g-3 mb-4">
    <div class="col-12">
        <div class="chart-card">
            <div class="chart-card-header">
                <h6><i class="bi bi-graph-up-arrow text-info"></i> روند آخرین ویرایش کارهای تکمیل‌شده (۳۰ روز)</h6>
                <span class="badge bg-info bg-opacity-10 text-info">
                    <?= array_sum($monthValues) ?> کار با آخرین ویرایش
                </span>
            </div>
            <div class="chart-wrapper">
                <canvas id="monthChart"></canvas>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     MAIN GRID
═══════════════════════════════════════════════════════════ -->
<div class="row g-4">

    <!-- برنامه امروز -->
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-body">
                <div class="dash-section-header">
                    <h6>
                        <i class="bi bi-calendar-check text-primary"></i>
                        برنامه امروز
                        <?php if (!empty($todayItems)): ?>
                            <span class="badge bg-primary"><?= count($todayItems) ?></span>
                        <?php endif; ?>
                    </h6>
                    <a href="calendar.php" class="btn btn-sm btn-outline-primary">
                        تقویم <i class="bi bi-arrow-left"></i>
                    </a>
                </div>

                <?php if (empty($todayItems)): ?>
                    <div class="dash-empty">
                        <i class="bi bi-calendar-check"></i>
                        <div>برای امروز برنامه‌ای ثبت نشده.</div>
                    </div>
                <?php else: ?>
                    <?php foreach ($todayItems as $item):
                        $typeLabel = match($item->type) {
                            'event'=>'رویداد','todo'=>'کار','reminder'=>'یادآور',
                            'note'=>'یادداشت','habit'=>'عادت','transaction'=>'مالی',
                            default=>'',
                        };
                        $typeIcon = match($item->type) {
                            'event'=>'calendar-event','todo'=>'check2-square','reminder'=>'bell',
                            'note'=>'journal-text','habit'=>'check-circle','transaction'=>'cash-coin',
                            default=>'circle',
                        };
                        $timeLabel = '';
                        if ($item->type === 'event') $timeLabel = $item->hasTime ? $item->date->format('H:i') : 'تمام روز';
                        elseif ($item->type === 'reminder') $timeLabel = $item->date->format('H:i');
                    ?>
                        <a href="<?= e($item->url ?: '#') ?>" class="dash-timeline-item">
                            <div class="dash-timeline-icon <?= e($item->type) ?>">
                                <i class="bi bi-<?= e($typeIcon) ?>"></i>
                            </div>
                            <div class="flex-grow-1">
                                <div class="fw-semibold <?= $item->isDone ? 'text-decoration-line-through text-muted' : '' ?>">
                                    <?= e($item->title) ?>
                                </div>
                                <small class="text-muted"><?= e($typeLabel) ?></small>
                            </div>
                            <?php if ($timeLabel): ?>
                                <div class="dash-timeline-time"><?= e($timeLabel) ?></div>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($canViewReminders): ?>
    <!-- یادآورهای نزدیک -->
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-body">
                <div class="dash-section-header">
                    <h6>
                        <i class="bi bi-bell text-warning"></i>
                        یادآورهای نزدیک
                    </h6>
                    <a href="reminders.php" class="btn btn-sm btn-outline-warning">همه</a>
                </div>
                <?php if (empty($upcoming_reminders)): ?>
                    <div class="dash-empty">
                        <i class="bi bi-bell-slash"></i>
                        <div>یادآوری نداری.</div>
                    </div>
                <?php else: ?>
                    <?php foreach ($upcoming_reminders as $rem): ?>
                        <a href="reminders.php?edit=<?= $rem['id'] ?>" class="dash-timeline-item">
                            <div class="dash-timeline-icon reminder"><i class="bi bi-bell"></i></div>
                            <div class="flex-grow-1">
                                <div class="fw-semibold"><?= e($rem['title']) ?></div>
                                <small class="text-muted"><?= formatDate($rem['remind_at'], true) ?></small>
                            </div>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($canViewEvents): ?>
    <!-- رویدادهای پیش‌رو -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-body">
                <div class="dash-section-header">
                    <h6><i class="bi bi-calendar-event text-info"></i> رویدادهای پیش‌رو</h6>
                    <div class="d-flex gap-2">
                        <a href="events.php" class="btn btn-sm btn-outline-info">همه رویدادها</a>
                        <a href="events.php?new=1" class="btn btn-sm btn-info text-white" title="رویداد جدید"><i class="bi bi-plus-lg"></i></a>
                    </div>
                </div>
                <?php if (empty($upcoming_events)): ?>
                    <div class="dash-empty">
                        <i class="bi bi-calendar2-plus"></i>
                        <div>رویداد پیش‌رو ثبت نشده است.</div>
                    </div>
                <?php else: ?>
                    <?php foreach ($upcoming_events as $event): ?>
                        <a href="events.php?edit=<?= (int)$event['id'] ?>" class="dash-timeline-item">
                            <div class="dash-timeline-icon event"><i class="bi bi-calendar-event"></i></div>
                            <div class="flex-grow-1" style="min-width:0">
                                <div class="fw-semibold"><?= e($event['title']) ?></div>
                                <small class="text-muted"><?= e(formatDate($event['start_at'], true)) ?></small>
                            </div>
                            <?php if (!empty($event['end_at'])): ?>
                                <small class="text-muted"><?= e(date('H:i', strtotime($event['start_at']))) ?>–<?= e(date('H:i', strtotime($event['end_at']))) ?></small>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php endif; ?>

    <?php if ($canViewTodos): ?>
    <!-- کارهای مهم -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-body">
                <div class="dash-section-header">
                    <h6><i class="bi bi-list-check text-primary"></i> <?= $t('important_todos', 'کارهای مهم') ?></h6>
                    <a href="todos.php" class="btn btn-sm btn-outline-primary">همه</a>
                </div>
                <?php if (empty($upcoming_todos)): ?>
                    <div class="dash-empty">
                        <i class="bi bi-check-circle"></i>
                        <div><?= $t('no_todos', 'هیچ کاری نداری') ?> 🎉</div>
                    </div>
                <?php else: ?>
                    <?php foreach ($upcoming_todos as $todo):
                        $prioColor = match($todo['priority']) { 'high'=>'danger','medium'=>'warning','low'=>'success',default=>'secondary' };
                        $prioLabel = match($todo['priority']) { 'high'=>'بالا','medium'=>'متوسط','low'=>'پایین',default=>'معمولی' };
                    ?>
                        <a href="todos.php?edit=<?= $todo['id'] ?>" class="dash-timeline-item dash-priority-<?= e($todo['priority']) ?>">
                            <div class="flex-grow-1">
                                <div class="fw-semibold"><?= e($todo['title']) ?></div>
                                <div class="d-flex gap-2 align-items-center mt-1">
                                    <span class="badge bg-<?= $prioColor ?>"><?= $prioLabel ?></span>
                                    <?php if ($todo['due_at']): ?>
                                        <small class="text-muted"><i class="bi bi-calendar"></i> <?= formatDate($todo['due_at']) ?></small>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($canViewNotes): ?>
    <!-- یادداشت‌ها -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-body">
                <div class="dash-section-header">
                    <h6><i class="bi bi-journal-text text-info"></i> <?= $t('recent_notes', 'آخرین یادداشت‌ها') ?></h6>
                    <a href="notes.php" class="btn btn-sm btn-outline-info">همه</a>
                </div>
                <?php if (empty($recent_notes)): ?>
                    <div class="dash-empty">
                        <i class="bi bi-journal-x"></i>
                        <div><?= $t('no_notes', 'هنوز یادداشتی ننوشته‌اید') ?></div>
                    </div>
                <?php else: ?>
                    <div class="row g-2">
                        <?php foreach ($recent_notes as $note): ?>
                            <div class="col-sm-6">
                                <a href="notes.php?edit=<?= $note['id'] ?>" class="dash-note-card">
                                    <div class="note-title">
                                        <?php if (!empty($note['is_pinned'])): ?>
                                            <i class="bi bi-pin-angle-fill text-warning"></i>
                                        <?php endif; ?>
                                        <?= e($note['title']) ?>
                                    </div>
                                    <div class="note-preview"><?= e(function_exists('mb_substr') ? mb_substr(strip_tags($note['content'] ?? ''), 0, 80) : substr(strip_tags($note['content'] ?? ''), 0, 80)) ?></div>
                                    <div class="note-date"><i class="bi bi-clock"></i> <?= formatDate($note['updated_at'], true) ?></div>
                                </a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

</div>

<!-- ═══════════════════════════════════════════════════════════
     Chart.js + Configuration
═══════════════════════════════════════════════════════════ -->
<script src="assets/vendor/chart.umd.min.js?v=4.4.1"></script>
<script>
(function() {
    const isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    const textColor = isDark ? '#94a3b8' : '#64748b';
    const gridColor = isDark ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.05)';
    const fontFamily = 'Vazirmatn, Tahoma, sans-serif';

    // ═══════════════════════════════════════════════════════════
    // Donut: توزیع اولویت
    // ═══════════════════════════════════════════════════════════
    const priorityData = {
        labels: ['بالا', 'متوسط', 'پایین'],
        datasets: [{
            data: [<?= $priorityData['high'] ?>, <?= $priorityData['medium'] ?>, <?= $priorityData['low'] ?>],
            backgroundColor: ['#dc3545', '#ffc107', '#28a745'],
            borderColor: isDark ? '#1e293b' : '#fff',
            borderWidth: 4,
            hoverOffset: 8,
        }]
    };

    const priorityTotal = priorityData.datasets[0].data.reduce((a, b) => a + b, 0);

    const priorityCanvas = document.getElementById('priorityChart');
    if (priorityCanvas && typeof Chart !== 'undefined') new Chart(priorityCanvas, {
        type: 'doughnut',
        data: priorityData,
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '70%',
            plugins: {
                legend: { display: false },
                tooltip: {
                    rtl: true,
                    textDirection: 'rtl',
                    titleFont: { family: fontFamily, size: 13 },
                    bodyFont: { family: fontFamily, size: 13 },
                    callbacks: {
                        label: function(ctx) {
                            const v = ctx.parsed;
                            const pct = priorityTotal > 0 ? Math.round(v / priorityTotal * 100) : 0;
                            return ' ' + ctx.label + ': ' + v + ' (' + pct + '%)';
                        }
                    }
                }
            }
        },
        plugins: [{
            id: 'centerText',
            beforeDraw: function(chart) {
                if (priorityTotal === 0) return;
                const { ctx, chartArea } = chart;
                const centerX = (chartArea.left + chartArea.right) / 2;
                const centerY = (chartArea.top + chartArea.bottom) / 2;
                ctx.save();
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillStyle = isDark ? '#f1f5f9' : '#0f172a';
                ctx.font = '700 22px ' + fontFamily;
                ctx.fillText(priorityTotal, centerX, centerY - 6);
                ctx.fillStyle = textColor;
                ctx.font = '500 11px ' + fontFamily;
                ctx.fillText('کل', centerX, centerY + 14);
                ctx.restore();
            }
        }]
    });

    // ═══════════════════════════════════════════════════════════
    // Bar: ۷ روز اخیر
    // ═══════════════════════════════════════════════════════════
    const weekCanvas = document.getElementById('weekChart');
    if (weekCanvas && typeof Chart !== 'undefined') {
    const weekCtx = weekCanvas.getContext('2d');
    const weekGradient = weekCtx.createLinearGradient(0, 0, 0, 200);
    weekGradient.addColorStop(0, '#198754');
    weekGradient.addColorStop(1, '#0dcaf0');

    new Chart(weekCtx, {
        type: 'bar',
        data: {
            labels: <?= json_encode($weekLabels, JSON_UNESCAPED_UNICODE) ?>,
            datasets: [{
                data: <?= json_encode($weekValues) ?>,
                backgroundColor: weekGradient,
                borderRadius: 10,
                borderSkipped: false,
                maxBarThickness: 40,
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    rtl: true,
                    textDirection: 'rtl',
                    titleFont: { family: fontFamily, size: 13 },
                    bodyFont: { family: fontFamily, size: 13 },
                    callbacks: {
                        label: ctx => ' ' + ctx.parsed.y + ' کار انجام شده'
                    }
                }
            },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: { font: { family: fontFamily, size: 11 }, color: textColor }
                },
                y: {
                    beginAtZero: true,
                    grid: { color: gridColor, drawBorder: false },
                    ticks: { font: { family: fontFamily, size: 11 }, color: textColor, precision: 0 }
                }
            }
        }
    });

    }

    // ═══════════════════════════════════════════════════════════
    // Line: ۳۰ روز
    // ═══════════════════════════════════════════════════════════
    const monthCanvas = document.getElementById('monthChart');
    if (monthCanvas && typeof Chart !== 'undefined') {
    const monthCtx = monthCanvas.getContext('2d');
    const monthGradient = monthCtx.createLinearGradient(0, 0, 0, 240);
    monthGradient.addColorStop(0, 'rgba(13,110,253,0.3)');
    monthGradient.addColorStop(1, 'rgba(13,110,253,0)');

    new Chart(monthCtx, {
        type: 'line',
        data: {
            labels: <?= json_encode($monthLabels, JSON_UNESCAPED_UNICODE) ?>,
            datasets: [{
                data: <?= json_encode($monthValues) ?>,
                borderColor: '#0d6efd',
                backgroundColor: monthGradient,
                borderWidth: 2.5,
                fill: true,
                tension: 0.35,
                pointRadius: 0,
                pointHoverRadius: 6,
                pointHoverBackgroundColor: '#0d6efd',
                pointHoverBorderColor: '#fff',
                pointHoverBorderWidth: 2,
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { intersect: false, mode: 'index' },
            plugins: {
                legend: { display: false },
                tooltip: {
                    rtl: true,
                    textDirection: 'rtl',
                    titleFont: { family: fontFamily, size: 13 },
                    bodyFont: { family: fontFamily, size: 13 },
                    callbacks: { label: ctx => ' ' + ctx.parsed.y + ' کار' }
                }
            },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: {
                        font: { family: fontFamily, size: 10 },
                        color: textColor,
                        maxRotation: 0,
                        autoSkip: true,
                        maxTicksLimit: 10,
                    }
                },
                y: {
                    beginAtZero: true,
                    grid: { color: gridColor, drawBorder: false },
                    ticks: { font: { family: fontFamily, size: 11 }, color: textColor, precision: 0 }
                }
            }
        }
    });
    }
})();
</script>

<?php require_once 'includes/footer.php'; ?>