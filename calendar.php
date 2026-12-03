<?php
require_once 'config.php';
require_once 'includes/holidays.php';
requireLogin();
requireModule('calendar');

$current_page = 'calendar';
$page_title = 'تقویم';
$message = '';
$uid = currentUserId();
$canManageEvents = function_exists('canAccess') && canAccess('events');
$canManageTodos = function_exists('canAccess') && canAccess('todos');
$canManageReminders = function_exists('canAccess') && canAccess('reminders');
$canViewNotes = function_exists('canAccess') && canAccess('notes');
$canViewHabits = function_exists('canAccess') && canAccess('habits');
$canAddCalendarItems = $canManageEvents || $canManageTodos || $canManageReminders;

/** تبدیل تاریخ شمسی معتبر به تاریخ میلادی؛ ورودی نامعتبر را رد می‌کند. */
function calendarParseJalaliDate(string $value): ?string
{
    if (!preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', trim($value), $m)) {
        return null;
    }
    $jy = (int)$m[1]; $jm = (int)$m[2]; $jd = (int)$m[3];
    if ($jy < 1200 || $jy > 1600 || $jm < 1 || $jm > 12 || $jd < 1 || $jd > 31) {
        return null;
    }
    [$gy, $gm, $gd] = jalali_to_gregorian($jy, $jm, $jd);
    [$ry, $rm, $rd] = gregorian_to_jalali((int)$gy, (int)$gm, (int)$gd);
    if ((int)$ry !== $jy || (int)$rm !== $jm || (int)$rd !== $jd) {
        return null;
    }
    return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
}

function calendarValidTime(?string $value): bool
{
    return $value === null || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
}

// ═══════════════════════════════════════════════════════════
// پردازش POST
// ═══════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $action = $_POST['action'];

    // کنترل دسترسی سمت سرور؛ مخفی‌کردن فرم به‌تنهایی کافی نیست.
    $actionPermissions = [
        'add_event' => $canManageEvents, 'edit_event' => $canManageEvents, 'delete_event' => $canManageEvents,
        'add_todo' => $canManageTodos, 'edit_todo' => $canManageTodos, 'delete_todo' => $canManageTodos,
        'add_reminder' => $canManageReminders, 'edit_reminder' => $canManageReminders, 'delete_reminder' => $canManageReminders,
    ];
    if (isset($actionPermissions[$action]) && !$actionPermissions[$action]) {
        http_response_code(403);
        exit('شما اجازه انجام این عملیات را ندارید.');
    }

    // ─── افزودن کار ───
    if ($action === 'add_todo') {
        $title = trim($_POST['title'] ?? '');
        $priority = $_POST['priority'] ?? 'medium';
        $due_at = null;
        if (!empty($_POST['due_date'])) {
            $parsedDate = calendarParseJalaliDate((string)$_POST['due_date']);
            if ($parsedDate === null) { http_response_code(422); exit('تاریخ کار معتبر نیست.'); }
            $due_at = $parsedDate . ' 00:00:00';
        }
        if (!in_array($priority, ['high', 'medium', 'low'], true)) { $priority = 'medium'; }
        if ($title !== '') {
            $pdo->prepare("INSERT INTO items (user_id, item_type, title, priority, due_at, remind_at) VALUES (?, 'task', ?, ?, ?, NULL)")
                ->execute([$uid, $title, $priority, $due_at]);
            $message = 'کار اضافه شد.';
        }
    }

    // ─── افزودن یادآور ───
    if ($action === 'add_reminder') {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $remind_at_raw = trim($_POST['remind_at'] ?? '');
        $remind_at = '';
        if ($title && $remind_at_raw) {
            $parts = preg_split('/\s+/', $remind_at_raw);
            $datePart = $parts[0] ?? '';
            $timePart = $parts[1] ?? '09:00';
            $parsedDate = calendarParseJalaliDate($datePart);
            if ($parsedDate !== null && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $timePart)) {
                $remind_at = $parsedDate . ' ' . $timePart . ':00';
            }
        }
        if ($title && $remind_at) {
            $pdo->prepare("INSERT INTO items (user_id, item_type, title, content, remind_at) VALUES (?, 'task', ?, ?, ?)")
                ->execute([$uid, $title, $description, $remind_at]);
            $message = 'یادآور اضافه شد.';
        }
    }

    // ─── افزودن/ویرایش رویداد ───
    if ($action === 'add_event' || $action === 'edit_event') {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $jalali_date = trim($_POST['event_date'] ?? '');
        $start_time = (($_POST['start_time'] ?? '') !== '') ? $_POST['start_time'] : null;
        $end_time = (($_POST['end_time'] ?? '') !== '') ? $_POST['end_time'] : null;

        if ($title !== '' && $jalali_date !== '') {
            $event_date = calendarParseJalaliDate($jalali_date);
            if ($event_date === null || !calendarValidTime($start_time) || !calendarValidTime($end_time)) {
                http_response_code(422);
                exit('تاریخ یا ساعت رویداد معتبر نیست.');
            }
            if ($start_time !== null && $end_time !== null && $end_time < $start_time) {
                http_response_code(422);
                exit('ساعت پایان نمی‌تواند قبل از ساعت شروع باشد.');
            }

            if ($action === 'edit_event' && !empty($_POST['id'])) {
                    $pdo->prepare("UPDATE items SET title=?, content=?, start_at=CONCAT(?, ' ', COALESCE(?, '00:00:00')), end_at=CONCAT(?, ' ', ?) WHERE id=? AND user_id=? AND item_type='event' AND deleted_at IS NULL")
                        ->execute([$title, $description, $event_date, $start_time, $event_date, $end_time, (int)$_POST['id'], $uid]);
                    $message = 'رویداد ویرایش شد.';
                } else {
                    $pdo->prepare("INSERT INTO items (user_id, item_type, title, content, start_at, end_at) VALUES (?, 'event', ?, ?, CONCAT(?, ' ', COALESCE(?, '00:00:00')), CONCAT(?, ' ', ?))")
                        ->execute([$uid, $title, $description, $event_date, $start_time, $event_date, $end_time]);
                    $message = 'رویداد اضافه شد.';
            }
        }
    }

    if ($action === 'delete_event' && (int)($_POST['id'] ?? 0) > 0) {
        $pdo->prepare("UPDATE items SET deleted_at = NOW() WHERE id = ? AND user_id = ? AND item_type='event' AND deleted_at IS NULL")
            ->execute([(int)$_POST['id'], $uid]);
        $message = 'رویداد حذف شد.';
    }

    // ─── ویرایش/حذف کار ───
    if ($action === 'edit_todo' && isset($_POST['id'])) {
        $title = trim($_POST['title'] ?? '');
        $priority = $_POST['priority'] ?? 'medium';
        $is_done = isset($_POST['is_done']) ? 1 : 0;
        $due_at = null;
        if (!empty($_POST['due_date'])) {
            $parsedDate = calendarParseJalaliDate((string)$_POST['due_date']);
            if ($parsedDate === null) { http_response_code(422); exit('تاریخ کار معتبر نیست.'); }
            $due_at = $parsedDate . ' 00:00:00';
        }
        if (!in_array($priority, ['high', 'medium', 'low'], true)) { $priority = 'medium'; }
        if ($title !== '' && (int)$_POST['id'] > 0) {
            $pdo->prepare("UPDATE items SET title=?, priority=?, due_at=?, is_done=? WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL")
                ->execute([$title, $priority, $due_at, $is_done, (int)$_POST['id'], $uid]);
            $message = 'کار ویرایش شد.';
        }
    }

    if ($action === 'delete_todo' && (int)($_POST['id'] ?? 0) > 0) {
        $pdo->prepare("UPDATE items SET deleted_at = NOW() WHERE id = ? AND user_id = ? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL")
            ->execute([(int)$_POST['id'], $uid]);
        $message = 'کار حذف شد.';
    }

    // ─── ویرایش/حذف یادآور ───
    if ($action === 'edit_reminder' && isset($_POST['id'])) {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $remind_at_raw = trim($_POST['remind_at'] ?? '');
        $remind_at = '';
        if ($title && $remind_at_raw) {
            $parts = preg_split('/\s+/', $remind_at_raw);
            $datePart = $parts[0] ?? '';
            $timePart = $parts[1] ?? '00:00';
            $parsedDate = calendarParseJalaliDate($datePart);
            if ($parsedDate !== null && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $timePart)) {
                $remind_at = $parsedDate . ' ' . $timePart . ':00';
            }
        }
        if ($title && $remind_at) {
            $pdo->prepare("UPDATE items SET title=?, content=?, remind_at=? WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL")
                ->execute([$title, $description, $remind_at, (int)$_POST['id'], $uid]);
            $message = 'یادآور ویرایش شد.';
        }
    }

    if ($action === 'delete_reminder' && (int)($_POST['id'] ?? 0) > 0) {
        $pdo->prepare("UPDATE items SET deleted_at = NOW() WHERE id = ? AND user_id = ? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL")
            ->execute([(int)$_POST['id'], $uid]);
        $message = 'یادآور حذف شد.';
    }
}

// ═══════════════════════════════════════════════════════════
// ماه و سال
// ═══════════════════════════════════════════════════════════
$now = gregorian_to_jalali((int)date('Y'), (int)date('m'), (int)date('d'));
$jy = isset($_GET['jy']) ? (int)$_GET['jy'] : $now[0];
$jm = isset($_GET['jm']) ? (int)$_GET['jm'] : $now[1];
if ($jm < 1)  { $jm = 12; $jy--; }
if ($jm > 12) { $jm = 1;  $jy++; }

function jalali_month_days($jy, $jm) {
    if ($jm <= 6)  return 31;
    if ($jm <= 11) return 30;
    $leap = ((((($jy - 474) % 2820) + 474 + 38) * 682) % 2816) < 682;
    return $leap ? 30 : 29;
}
$days_in_month = jalali_month_days($jy, $jm);

list($gy, $gm, $gd) = jalali_to_gregorian($jy, $jm, 1);
$ts = mktime(0, 0, 0, $gm, $gd, $gy);
$first_day = ((int)date('w', $ts) + 1) % 7;

$month_names = [
    1 => 'فروردین', 2 => 'اردیبهشت', 3 => 'خرداد',
    4 => 'تیر', 5 => 'مرداد', 6 => 'شهریور',
    7 => 'مهر', 8 => 'آبان', 9 => 'آذر',
    10 => 'دی', 11 => 'بهمن', 12 => 'اسفند'
];

list($sg, $sm, $sd) = jalali_to_gregorian($jy, $jm, 1);
list($eg, $em, $ed) = jalali_to_gregorian($jy, $jm, $days_in_month);
$start_date = sprintf('%04d-%02d-%02d', $sg, $sm, $sd);
$end_date = sprintf('%04d-%02d-%02d', $eg, $em, $ed);

// ═══════════════════════════════════════════════════════════
// داده‌های گرید تقویم
// ═══════════════════════════════════════════════════════════

// دریافت داده‌های هر ماژول فقط در صورت داشتن دسترسی همان ماژول
$events = $todos = $reminders = $notes = $habits = [];

if ($canManageEvents) {
    $stmt = $pdo->prepare("SELECT id, title, DATE(start_at) AS event_date FROM items WHERE user_id = ? AND item_type='event' AND deleted_at IS NULL AND DATE(start_at) BETWEEN ? AND ? ORDER BY start_at");
    $stmt->execute([$uid, $start_date, $end_date]);
    $events = $stmt->fetchAll();
}
if ($canManageTodos) {
    $stmt = $pdo->prepare("SELECT id, title, DATE(due_at) AS due_date, is_done FROM items WHERE user_id = ? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL AND DATE(due_at) BETWEEN ? AND ? ORDER BY due_at");
    $stmt->execute([$uid, $start_date, $end_date]);
    $todos = $stmt->fetchAll();
}
if ($canManageReminders) {
    $stmt = $pdo->prepare("SELECT id, title, remind_at FROM items WHERE user_id = ? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL AND is_done = 0 AND DATE(remind_at) BETWEEN ? AND ? ORDER BY remind_at");
    $stmt->execute([$uid, $start_date, $end_date]);
    $reminders = $stmt->fetchAll();
}
if ($canViewNotes) {
    $stmt = $pdo->prepare("SELECT id, title, DATE(created_at) AS note_date FROM items WHERE user_id = ? AND item_type='note' AND deleted_at IS NULL AND DATE(created_at) BETWEEN ? AND ? ORDER BY created_at");
    $stmt->execute([$uid, $start_date, $end_date]);
    $notes = $stmt->fetchAll();
}
if ($canViewHabits) {
    $stmt = $pdo->prepare("
        SELECT h.id, h.title, l.log_date
        FROM items h
        INNER JOIN item_logs l ON l.item_id = h.id
        WHERE h.user_id = ? AND h.item_type='habit' AND h.deleted_at IS NULL
          AND l.log_date BETWEEN ? AND ?
        ORDER BY l.log_date
    ");
    $stmt->execute([$uid, $start_date, $end_date]);
    $habits = $stmt->fetchAll();
}

// ─── گروه‌بندی بر اساس روز ───
$items_by_day = [];

foreach ($events as $e) {
    $p = explode('-', $e['event_date']);
    list($jy2, $jm2, $jd2) = gregorian_to_jalali((int)$p[0], (int)$p[1], (int)$p[2]);
    if ($jy2 == $jy && $jm2 == $jm) {
        $items_by_day[$jd2][] = ['type' => 'event', 'id' => $e['id'], 'title' => $e['title'], 'done' => false];
    }
}

foreach ($todos as $t) {
    $p = explode('-', $t['due_date']);
    list($jy2, $jm2, $jd2) = gregorian_to_jalali((int)$p[0], (int)$p[1], (int)$p[2]);
    if ($jy2 == $jy && $jm2 == $jm) {
        $items_by_day[$jd2][] = ['type' => 'todo', 'id' => $t['id'], 'title' => $t['title'], 'done' => (bool)$t['is_done']];
    }
}

foreach ($reminders as $r) {
    $p = explode('-', date('Y-m-d', strtotime($r['remind_at'])));
    list($jy2, $jm2, $jd2) = gregorian_to_jalali((int)$p[0], (int)$p[1], (int)$p[2]);
    if ($jy2 == $jy && $jm2 == $jm) {
        $items_by_day[$jd2][] = ['type' => 'reminder', 'id' => $r['id'], 'title' => $r['title'], 'done' => false];
    }
}

foreach ($notes as $n) {
    $p = explode('-', $n['note_date']);
    list($jy2, $jm2, $jd2) = gregorian_to_jalali((int)$p[0], (int)$p[1], (int)$p[2]);
    if ($jy2 == $jy && $jm2 == $jm) {
        $items_by_day[$jd2][] = ['type' => 'note', 'id' => $n['id'], 'title' => $n['title'], 'done' => false];
    }
}

foreach ($habits as $h) {
    $p = explode('-', $h['log_date']);
    list($jy2, $jm2, $jd2) = gregorian_to_jalali((int)$p[0], (int)$p[1], (int)$p[2]);
    if ($jy2 == $jy && $jm2 == $jm) {
        $items_by_day[$jd2][] = ['type' => 'habit', 'id' => $h['id'], 'title' => $h['title'], 'done' => true];
    }
}

$today_j = gregorian_to_jalali((int)date('Y'), (int)date('m'), (int)date('d'));
$today_date = date('Y-m-d');

// ═══════════════════════════════════════════════════════════
// برنامه فردا
// ═══════════════════════════════════════════════════════════
$tomorrow_date = date('Y-m-d', strtotime('+1 day'));
$tomorrow_items = [];

if ($canManageEvents) {
$stmt = $pdo->prepare("SELECT id, title, TIME(start_at) AS start_time FROM items WHERE user_id = ? AND item_type='event' AND deleted_at IS NULL AND DATE(start_at) = ? ORDER BY start_at");
$stmt->execute([$uid, $tomorrow_date]);
foreach ($stmt->fetchAll() as $e) {
    $tomorrow_items[] = [
        'type' => 'event', 'id' => $e['id'], 'title' => $e['title'],
        'time' => $e['start_time'] ? substr($e['start_time'], 0, 5) : 'تمام روز',
        'sort_time' => $e['start_time'] ?: '00:00:00'
    ];
}
}

if ($canManageTodos) {
$stmt = $pdo->prepare("SELECT id, title FROM items WHERE user_id = ? AND item_type='task' AND remind_at IS NULL AND DATE(due_at) = ? AND deleted_at IS NULL AND is_done = 0");
$stmt->execute([$uid, $tomorrow_date]);
foreach ($stmt->fetchAll() as $t) {
    $tomorrow_items[] = [
        'type' => 'todo', 'id' => $t['id'], 'title' => $t['title'],
        'time' => 'بدون ساعت', 'sort_time' => '23:59:59'
    ];
}
}

if ($canManageReminders) {
$stmt = $pdo->prepare("SELECT id, title, remind_at FROM items WHERE user_id = ? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL AND DATE(remind_at) = ? AND is_done = 0 ORDER BY remind_at");
$stmt->execute([$uid, $tomorrow_date]);
foreach ($stmt->fetchAll() as $r) {
    $tomorrow_items[] = [
        'type' => 'reminder', 'id' => $r['id'], 'title' => $r['title'],
        'time' => date('H:i', strtotime($r['remind_at'])),
        'sort_time' => date('H:i:s', strtotime($r['remind_at']))
    ];
}
}

usort($tomorrow_items, fn($a, $b) => strcmp($a['sort_time'], $b['sort_time']));

// ═══════════════════════════════════════════════════════════
// کارهای عقب‌افتاده
// ═══════════════════════════════════════════════════════════
$overdue_todos = [];
if ($canManageTodos) {
    $stmt = $pdo->prepare("SELECT id, title, DATE(due_at) AS due_date, priority FROM items WHERE user_id = ? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL AND is_done = 0 AND DATE(due_at) < ? ORDER BY due_at ASC LIMIT 20");
    $stmt->execute([$uid, $today_date]);
    $overdue_todos = $stmt->fetchAll();
}

// ═══════════════════════════════════════════════════════════
// برنامه امروز از Kernel
// ═══════════════════════════════════════════════════════════
$kernel = \App\Core\Kernel::boot($pdo);
$todayRange = \App\Core\Foundation\DateRange::singleDay(new \DateTimeImmutable($today_date));
$timelineItems = $kernel->collectTimeline($uid, $todayRange);
$allowedTimelineModules = [
    'events' => $canManageEvents, 'todos' => $canManageTodos,
    'reminders' => $canManageReminders, 'notes' => $canViewNotes, 'habits' => $canViewHabits,
];
$timelineItems = array_values(array_filter($timelineItems, static function ($item) use ($allowedTimelineModules) {
    return !empty($allowedTimelineModules[$item->module] ?? false);
}));

$today_items = [];
foreach ($timelineItems as $item) {
    $timeLabel = 'بدون ساعت';
    if ($item->type === 'event') {
        $timeLabel = $item->hasTime ? $item->date->format('H:i') : 'تمام روز';
    } elseif ($item->type === 'reminder') {
        $timeLabel = $item->date->format('H:i');
    }

    $sortTime = $item->date->format('H:i:s');
    if ($item->type === 'todo') {
        $sortTime = '23:59:59';
    } elseif ($item->type === 'habit') {
        $sortTime = '23:59:57';
    } elseif ($item->type === 'note') {
        $sortTime = '23:59:58';
    } elseif ($item->type === 'transaction') {
        $sortTime = '23:59:56';
    }

    $today_items[] = [
        'type'      => $item->type,
        'id'        => $item->id,
        'title'     => $item->title,
        'time'      => $timeLabel,
        'sort_time' => $sortTime,
        'done'      => $item->isDone,
    ];
}

// آمار امروز
$today_todos_done = 0;
$today_todos_pending = 0;
foreach ($today_items as $item) {
    if ($item['type'] === 'todo') {
        if ($item['done']) $today_todos_done++;
        else              $today_todos_pending++;
    }
}
$today_todos_total = $today_todos_done + $today_todos_pending;
$today_progress = $today_todos_total > 0 ? round(($today_todos_done / $today_todos_total) * 100) : 0;

usort($today_items, fn($a, $b) => strcmp($a['sort_time'], $b['sort_time']));

// ═══════════════════════════════════════════════════════════
// مودال‌های ویرایش
// ═══════════════════════════════════════════════════════════
$modal_event = null;
$modal_todo = null;
$modal_reminder = null;

if ($canManageEvents && isset($_GET['event']) && is_numeric($_GET['event'])) {
    $stmt = $pdo->prepare("SELECT *, content AS description, DATE(start_at) AS event_date, TIME(start_at) AS start_time, TIME(end_at) AS end_time FROM items WHERE id = ? AND user_id = ? AND item_type='event' AND deleted_at IS NULL");
    $stmt->execute([(int)$_GET['event'], $uid]);
    $modal_event = $stmt->fetch();
    if ($modal_event) {
        $p = explode('-', $modal_event['event_date']);
        list($a,$b,$c) = gregorian_to_jalali((int)$p[0],(int)$p[1],(int)$p[2]);
        $modal_event['jalali'] = sprintf('%04d/%02d/%02d', $a, $b, $c);
    }
}
if ($canManageTodos && isset($_GET['todo']) && is_numeric($_GET['todo'])) {
    $stmt = $pdo->prepare("SELECT *, content AS description, DATE(due_at) AS due_date FROM items WHERE id = ? AND user_id = ? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL");
    $stmt->execute([(int)$_GET['todo'], $uid]);
    $modal_todo = $stmt->fetch();
    if ($modal_todo && $modal_todo['due_date']) {
        $p = explode('-', $modal_todo['due_date']);
        list($a,$b,$c) = gregorian_to_jalali((int)$p[0],(int)$p[1],(int)$p[2]);
        $modal_todo['jalali'] = sprintf('%04d/%02d/%02d', $a, $b, $c);
    }
}
if ($canManageReminders && isset($_GET['reminder']) && is_numeric($_GET['reminder'])) {
    $stmt = $pdo->prepare("SELECT *, content AS description FROM items WHERE id = ? AND user_id = ? AND item_type='task' AND remind_at IS NOT NULL AND deleted_at IS NULL");
    $stmt->execute([(int)$_GET['reminder'], $uid]);
    $modal_reminder = $stmt->fetch();
    if ($modal_reminder) {
        $tsr = strtotime($modal_reminder['remind_at']);
        $p = explode('-', date('Y-m-d', $tsr));
        list($a,$b,$c) = gregorian_to_jalali((int)$p[0],(int)$p[1],(int)$p[2]);
        $modal_reminder['jalali'] = sprintf('%04d/%02d/%02d %s', $a, $b, $c, date('H:i', $tsr));
    }
}

require_once 'includes/header.php';
?>

<style>
:root { --cal-progress: <?= (int)$today_progress ?>%; }
</style>

<!-- ═══════════════════════════════════════════════════════════
     Header
═══════════════════════════════════════════════════════════ -->
<div class="cal-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h4><i class="bi bi-calendar3 me-2"></i> تقویم شمسی</h4>
            <p>برنامه‌های امروز، فردا و کارهای عقب‌افتاده در یک نگاه</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <?php if ($canManageEvents): ?>
            <a href="events.php" class="btn btn-outline-primary"><i class="bi bi-list-ul me-1"></i>مدیریت رویدادها</a>

            <button class="cal-add-btn" data-bs-toggle="modal" data-bs-target="#eventModal">
                <i class="bi bi-plus-lg"></i> رویداد جدید
            </button>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success alert-dismissible fade show">
        <?= e($message) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Legend + Month nav
═══════════════════════════════════════════════════════════ -->
<div class="cal-legend">
    <span class="cal-legend-item"><span class="cal-legend-dot" style="background:rgba(13,202,240,.7)"></span> رویداد</span>
    <span class="cal-legend-item"><span class="cal-legend-dot" style="background:rgba(13,110,253,.7)"></span> کار</span>
    <span class="cal-legend-item"><span class="cal-legend-dot" style="background:rgba(255,193,7,.9)"></span> یادآور</span>
    <span class="cal-legend-item"><span class="cal-legend-dot" style="background:rgba(108,117,125,.7)"></span> یادداشت</span>
    <span class="cal-legend-item"><span class="cal-legend-dot" style="background:rgba(25,135,84,.7)"></span> عادت</span>
    <span class="cal-legend-item"><span class="cal-legend-dot" style="background:rgba(220,53,69,.3)"></span> تعطیل</span>
</div>

<div class="cal-nav">
    <a href="?jy=<?= $jy ?>&jm=<?= $jm - 1 ?>" class="cal-nav-btn" title="ماه قبل">
        <i class="bi bi-chevron-right"></i>
    </a>
    <h5 class="cal-nav-title">
        <?= $month_names[$jm] ?> <?= $jy ?>
        <small>ماه <?= $jm ?> از سال <?= $jy ?></small>
    </h5>
    <a href="?jy=<?= $jy ?>&jm=<?= $jm + 1 ?>" class="cal-nav-btn" title="ماه بعد">
        <i class="bi bi-chevron-left"></i>
    </a>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Grid + Side panels
═══════════════════════════════════════════════════════════ -->
<div class="row g-4">
    <div class="col-lg-8">
        <div class="cal-grid-card">
            <table class="cal-table">
                <thead>
                    <tr>
                        <th>ش</th><th>ی</th><th>د</th><th>س</th><th>چ</th><th>پ</th>
                        <th class="friday">ج</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $day = 1;
                    $started = false;
                    for ($row = 0; $row < 6; $row++):
                    ?>
                    <tr>
                        <?php for ($col = 0; $col < 7; $col++):
                            if (!$started && $col == $first_day) $started = true;
                            $in_month = ($started && $day <= $days_in_month);
                            $is_today = ($in_month && $day == $today_j[2] && $jm == $today_j[1] && $jy == $today_j[0]);
                            $is_friday = ($col === 6);
                            $holiday_name = $in_month ? getHolidayName($jm, $day) : null;
                            $is_hol = (bool)$holiday_name;

                            $td_classes = [];
                            if (!$in_month) $td_classes[] = 'empty';
                            if ($is_today) $td_classes[] = 'is-today';
                            if ($is_hol) $td_classes[] = 'is-holiday';
                        ?>
                        <td class="<?= implode(' ', $td_classes) ?>"
                            <?php if ($in_month): ?>
                                onclick="openDayModal(this, <?= $jy ?>, <?= $jm ?>, <?= $day ?>)"
                                data-items="<?= htmlspecialchars(json_encode($items_by_day[$day] ?? [], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
                            <?php endif; ?>
                        >
                            <?php if ($in_month): ?>
                                <div class="cal-day-num"><?= $day ?></div>
                                <?php if ($holiday_name): ?>
                                    <span class="cal-holiday-label"><?= e($holiday_name) ?></span>
                                <?php endif; ?>
                                <?php if (isset($items_by_day[$day])): foreach ($items_by_day[$day] as $item):
                                    // تعیین کلاس CSS بر اساس نوع
                                    $itemClass = match($item['type']) {
                                        'event'    => 'event',
                                        'todo'     => $item['done'] ? 'done' : 'todo',
                                        'reminder' => 'reminder',
                                        'note'     => 'note',
                                        'habit'    => 'habit',
                                        default    => 'todo',
                                    };
                                    // تعیین URL
                                    $url = match($item['type']) {
                                        'note'  => 'notes.php?edit=' . $item['id'],
                                        'habit' => 'habits.php',
                                        default => '?jy=' . $jy . '&jm=' . $jm . '&' . $item['type'] . '=' . $item['id'],
                                    };
                                ?>
                                    <a href="<?= e($url) ?>"
                                       class="cal-item <?= $itemClass ?>"
                                       onclick="event.stopPropagation()">
                                        <?= e(mb_substr($item['title'], 0, 16)) ?>
                                    </a>
                                <?php endforeach; endif; ?>
                                <?php $day++; ?>
                            <?php endif; ?>
                        </td>
                        <?php endfor; ?>
                    </tr>
                    <?php if ($day > $days_in_month) break; endfor; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="col-lg-4">

        <!-- ─── برنامه امروز ─── -->
        <div class="cal-side-panel">
            <div class="cal-panel-header">
                <h6>
                    <i class="bi bi-calendar-check text-primary"></i>
                    برنامه امروز
                </h6>
                <span class="badge bg-primary"><?= count($today_items) ?></span>
            </div>
            <div class="cal-panel-body">
                <?php if ($today_todos_total > 0): ?>
                    <div class="cal-progress">
                        <div class="cal-progress-circle">
                            <span><?= (int)$today_progress ?>%</span>
                        </div>
                        <div class="cal-progress-body">
                            <div class="d-flex justify-content-between">
                                <small>انجام‌شده</small>
                                <span class="stat-num text-success"><?= $today_todos_done ?></span>
                            </div>
                            <div class="d-flex justify-content-between">
                                <small>باقی‌مانده</small>
                                <span class="stat-num text-warning"><?= $today_todos_pending ?></span>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (empty($today_items)): ?>
                    <div class="cal-empty">
                        <i class="bi bi-calendar-check"></i>
                        برای امروز برنامه‌ای ثبت نشده.
                    </div>
                <?php else: ?>
                    <?php foreach ($today_items as $item):
                        $icon = match($item['type']) {
                            'event'    => 'calendar-event',
                            'todo'     => 'check2-square',
                            'reminder' => 'bell',
                            'note'     => 'journal-text',
                            'habit'    => 'check-circle',
                            'transaction' => 'cash-coin',
                            default    => 'circle',
                        };
                        $typeLabel = match($item['type']) {
                            'event'    => 'رویداد',
                            'todo'     => 'کار',
                            'reminder' => 'یادآور',
                            'note'     => 'یادداشت',
                            'habit'    => 'عادت',
                            'transaction' => 'مالی',
                            default    => '',
                        };
                        $url = match($item['type']) {
                            'note'        => 'notes.php?edit=' . $item['id'],
                            'habit'       => 'habits.php',
                            'transaction' => '#',
                            default       => '?jy=' . $jy . '&jm=' . $jm . '&' . $item['type'] . '=' . $item['id'],
                        };
                    ?>
                        <a href="<?= e($url) ?>" class="cal-timeline-item">
                            <div class="cal-tl-icon <?= e($item['type']) ?>">
                                <i class="bi bi-<?= $icon ?>"></i>
                            </div>
                            <div class="flex-grow-1" style="min-width:0;">
                                <div class="cal-tl-title <?= $item['done'] ? 'done' : '' ?>"><?= e($item['title']) ?></div>
                                <div class="cal-tl-meta"><?= $typeLabel ?></div>
                            </div>
                            <div class="cal-tl-time"><?= e($item['time']) ?></div>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- ─── برنامه فردا ─── -->
        <div class="cal-side-panel">
            <div class="cal-panel-header">
                <h6>
                    <i class="bi bi-calendar2-day text-info"></i>
                    برنامه فردا
                </h6>
                <span class="badge bg-info text-dark"><?= count($tomorrow_items) ?></span>
            </div>
            <div class="cal-panel-body">
                <?php if (empty($tomorrow_items)): ?>
                    <div class="cal-empty">
                        <i class="bi bi-calendar2-plus"></i>
                        برای فردا برنامه‌ای ثبت نشده.
                    </div>
                <?php else: ?>
                    <?php foreach ($tomorrow_items as $item):
                        $icon = match($item['type']) {
                            'event'    => 'calendar-event',
                            'todo'     => 'check2-square',
                            'reminder' => 'bell',
                            default    => 'circle',
                        };
                        $typeLabel = match($item['type']) {
                            'event'    => 'رویداد',
                            'todo'     => 'کار',
                            'reminder' => 'یادآور',
                            default    => '',
                        };
                    ?>
                        <a href="?jy=<?= $jy ?>&jm=<?= $jm ?>&<?= $item['type'] ?>=<?= $item['id'] ?>" class="cal-timeline-item">
                            <div class="cal-tl-icon <?= e($item['type']) ?>">
                                <i class="bi bi-<?= $icon ?>"></i>
                            </div>
                            <div class="flex-grow-1" style="min-width:0;">
                                <div class="cal-tl-title"><?= e($item['title']) ?></div>
                                <div class="cal-tl-meta"><?= $typeLabel ?></div>
                            </div>
                            <div class="cal-tl-time"><?= e($item['time']) ?></div>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- ─── عقب‌افتاده ─── -->
        <div class="cal-overdue-card">
            <div class="cal-panel-header">
                <h6>
                    <i class="bi bi-exclamation-circle text-danger"></i>
                    کارهای عقب‌افتاده
                </h6>
                <span class="badge bg-danger"><?= count($overdue_todos) ?></span>
            </div>
            <div class="cal-panel-body">
                <?php if (empty($overdue_todos)): ?>
                    <div class="cal-empty">
                        <i class="bi bi-check-circle text-success"></i>
                        هیچ کار عقب‌افتاده‌ای نداری!
                    </div>
                <?php else: ?>
                    <?php foreach ($overdue_todos as $todo):
                        $p = explode('-', $todo['due_date']);
                        list($oy, $om, $od) = gregorian_to_jalali((int)$p[0], (int)$p[1], (int)$p[2]);
                        $prioLabel = match($todo['priority']) {
                            'high'   => 'بالا',
                            'medium' => 'متوسط',
                            'low'    => 'پایین',
                            default  => 'معمولی',
                        };
                        $prioColor = match($todo['priority']) {
                            'high'   => 'danger',
                            'medium' => 'warning',
                            'low'    => 'success',
                            default  => 'secondary',
                        };
                    ?>
                        <div class="cal-overdue-item">
                            <div class="fw-semibold mb-1"><?= e($todo['title']) ?></div>
                            <div class="d-flex justify-content-between align-items-center">
                                <small class="text-danger">
                                    <i class="bi bi-calendar-x"></i> <?= sprintf('%04d/%02d/%02d', $oy, $om, $od) ?>
                                </small>
                                <span class="badge bg-<?= $prioColor ?>"><?= $prioLabel ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Modal: Event
═══════════════════════════════════════════════════════════ -->
<?php if ($canManageEvents): ?>
<div class="modal fade" id="eventModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="<?= $modal_event ? 'edit_event' : 'add_event' ?>">
                <?php if ($modal_event): ?><input type="hidden" name="id" value="<?= $modal_event['id'] ?>"><?php endif; ?>

                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="bi bi-<?= $modal_event ? 'pencil' : 'plus-lg' ?> me-1"></i>
                        <?= $modal_event ? 'ویرایش رویداد' : 'رویداد جدید' ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">عنوان *</label>
                        <input type="text" name="title" class="form-control form-control-lg" required
                               value="<?= e($modal_event['title'] ?? '') ?>"
                               placeholder="مثلاً: جلسه با تیم" autofocus>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">توضیحات</label>
                        <textarea name="description" class="form-control" rows="2"><?= e($modal_event['description'] ?? '') ?></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">تاریخ *</label>
                        <input type="text" name="event_date" class="form-control jalali-datepicker" required
                               placeholder="1403/08/15" autocomplete="off"
                               value="<?= e($modal_event['jalali'] ?? '') ?>">
                    </div>

                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label">ساعت شروع</label>
                            <input type="time" name="start_time" class="form-control" value="<?= e($modal_event['start_time'] ?? '') ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label">ساعت پایان</label>
                            <input type="time" name="end_time" class="form-control" value="<?= e($modal_event['end_time'] ?? '') ?>">
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <?php if ($modal_event): ?>
                        <button type="submit" name="action" value="delete_event" class="btn btn-outline-danger me-auto"
                                onclick="return confirm('رویداد حذف شود؟')">
                            <i class="bi bi-trash"></i> حذف
                        </button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check2"></i> ذخیره
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Modal: Day details
═══════════════════════════════════════════════════════════ -->
<div class="modal fade" id="dayDetailsModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="bi bi-calendar-date me-1"></i>
                    برنامه‌های روز <span id="detailsDayLabel" class="text-primary"></span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="dayDetailsContent">
                <div class="text-center text-muted py-3">در حال بارگذاری...</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
                <?php if ($canAddCalendarItems): ?>
                <button type="button" class="btn btn-primary" id="addFromDetailsBtn">
                    <i class="bi bi-plus-lg"></i> افزودن مورد جدید
                </button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Modal: Add from day
═══════════════════════════════════════════════════════════ -->
<?php if ($canAddCalendarItems): ?>
<div class="modal fade" id="addDayModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="bi bi-plus-circle me-1"></i>
                    افزودن برای <span id="selectedDayLabel" class="text-primary"></span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <ul class="nav nav-tabs mb-3" role="tablist">
                    <?php if ($canManageTodos): ?>
                    <li class="nav-item">
                        <button class="nav-link <?= ($canManageTodos ? 'active' : '') ?>" data-bs-toggle="tab" data-bs-target="#tab-todo" type="button">
                            <i class="bi bi-check2-square"></i> کار
                        </button>
                    </li>
                    <?php endif; ?>
                    <?php if ($canManageReminders): ?>
                    <li class="nav-item">
                        <button class="nav-link <?= (!$canManageTodos ? 'active' : '') ?>" data-bs-toggle="tab" data-bs-target="#tab-reminder" type="button">
                            <i class="bi bi-bell"></i> یادآور
                        </button>
                    </li>
                    <?php endif; ?>
                    <?php if ($canManageEvents): ?>
                    <li class="nav-item">
                        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-event" type="button">
                            <i class="bi bi-calendar-event"></i> رویداد
                        </button>
                    </li>
                    <?php endif; ?>
                </ul>
                <div class="tab-content">
                    <?php if ($canManageTodos): ?>
                    <div class="tab-pane fade <?= ($canManageTodos ? 'show active' : '') ?>" id="tab-todo">
                        <form method="POST">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="add_todo">
                            <input type="hidden" name="due_date" id="addTodoDate">
                            <div class="mb-3">
                                <label class="form-label">عنوان *</label>
                                <input type="text" name="title" class="form-control" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">اولویت</label>
                                <select name="priority" class="form-select">
                                    <option value="high">🔴 بالا</option>
                                    <option value="medium" selected>🟡 متوسط</option>
                                    <option value="low">🟢 پایین</option>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">افزودن کار</button>
                        </form>
                    </div>
                    <?php endif; ?>
                    <?php if ($canManageReminders): ?>
                    <div class="tab-pane fade <?= (!$canManageTodos && $canManageReminders ? 'show active' : '') ?>" id="tab-reminder">
                        <form method="POST">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="add_reminder">
                            <div class="mb-3">
                                <label class="form-label">عنوان *</label>
                                <input type="text" name="title" class="form-control" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">توضیحات</label>
                                <textarea name="description" class="form-control" rows="2"></textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">زمان *</label>
                                <input type="text" name="remind_at" id="addReminderDate" class="form-control jalali-datepicker-time" required>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">افزودن یادآور</button>
                        </form>
                    </div>
                    <?php endif; ?>
                    <?php if ($canManageEvents): ?>
                    <div class="tab-pane fade <?= (!$canManageTodos && !$canManageReminders ? 'show active' : '') ?>" id="tab-event">
                        <form method="POST">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="add_event">
                            <div class="mb-3">
                                <label class="form-label">عنوان *</label>
                                <input type="text" name="title" class="form-control" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">توضیحات</label>
                                <textarea name="description" class="form-control" rows="2"></textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">تاریخ *</label>
                                <input type="text" name="event_date" id="addEventDate2" class="form-control jalali-datepicker" required>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">افزودن رویداد</button>
                        </form>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

</div>
<?php endif; ?>

<?php if ($modal_event): ?>
<script>
document.addEventListener('DOMContentLoaded', function(){
    new bootstrap.Modal(document.getElementById('eventModal')).show();
});
</script>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>