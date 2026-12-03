<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();
requireModule('events');

$current_page = 'events';
$page_title = 'رویدادها';
$uid = (int) currentUserId();
$message = (string)($_SESSION['flash_message'] ?? '');
$error = (string)($_SESSION['flash_error'] ?? '');
unset($_SESSION['flash_message'], $_SESSION['flash_error']);

/** تبدیل تاریخ شمسی ورودی به تاریخ میلادی دیتابیس */
function eventJalaliToGregorian(string $value): ?string
{
    $value = trim($value);
    if (!preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $value, $m)) {
        return null;
    }

    $jy = (int)$m[1];
    $jm = (int)$m[2];
    $jd = (int)$m[3];
    if ($jy < 1300 || $jy > 1600 || $jm < 1 || $jm > 12 || $jd < 1 || $jd > 31) {
        return null;
    }

    [$gy, $gm, $gd] = jalali_to_gregorian($jy, $jm, $jd);
    if (!checkdate((int)$gm, (int)$gd, (int)$gy)) {
        return null;
    }

    [$ry, $rm, $rd] = gregorian_to_jalali((int)$gy, (int)$gm, (int)$gd);
    if ((int)$ry !== $jy || (int)$rm !== $jm || (int)$rd !== $jd) {
        return null;
    }

    return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
}

function eventGregorianToJalali(?string $value): string
{
    if (!$value) return '';
    $timestamp = strtotime($value);
    if ($timestamp === false) return '';
    [$jy, $jm, $jd] = gregorian_to_jalali((int)date('Y', $timestamp), (int)date('m', $timestamp), (int)date('d', $timestamp));
    return sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
}

function eventRedirect(string $filter, string $search = ''): never
{
    $params = ['filter' => $filter];
    if ($search !== '') $params['q'] = $search;
    header('Location: events.php?' . http_build_query($params));
    exit;
}

$filter = (string)($_GET['filter'] ?? 'upcoming');
$allowedFilters = ['upcoming', 'all', 'past', 'trash'];
if (!in_array($filter, $allowedFilters, true)) $filter = 'upcoming';
$search = trim((string)($_GET['q'] ?? ''));

// ─── عملیات ثبت، ویرایش، حذف و بازیابی ───
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $action = (string)$_POST['action'];
    $postFilter = (string)($_POST['return_filter'] ?? $filter);
    if (!in_array($postFilter, $allowedFilters, true)) $postFilter = 'upcoming';
    $postSearch = trim((string)($_POST['return_q'] ?? $search));

    try {
        if ($action === 'save_event') {
            $id = (int)($_POST['id'] ?? 0);
            $title = trim((string)($_POST['title'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $jalaliDate = trim((string)($_POST['event_date'] ?? ''));
            $startTime = trim((string)($_POST['start_time'] ?? ''));
            $endTime = trim((string)($_POST['end_time'] ?? ''));

            if ($title === '') {
                throw new RuntimeException('عنوان رویداد الزامی است.');
            }
            $titleLength = function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : (preg_match_all('/./us', $title, $unused) ?: strlen($title));
            if ($titleLength > 255) {
                throw new RuntimeException('عنوان رویداد نباید بیشتر از ۲۵۵ نویسه باشد.');
            }
            $eventDate = eventJalaliToGregorian($jalaliDate);
            if ($eventDate === null) {
                throw new RuntimeException('تاریخ رویداد معتبر نیست.');
            }
            foreach (['ساعت شروع' => $startTime, 'ساعت پایان' => $endTime] as $label => $time) {
                if ($time !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
                    throw new RuntimeException($label . ' معتبر نیست.');
                }
            }
            if ($startTime !== '' && $endTime !== '' && $endTime < $startTime) {
                throw new RuntimeException('ساعت پایان نمی‌تواند قبل از ساعت شروع باشد.');
            }

            $startAt = $eventDate . ' ' . ($startTime !== '' ? $startTime : '00:00') . ':00';
            $endAt = $endTime !== '' ? $eventDate . ' ' . $endTime . ':00' : null;

            if ($id > 0) {
                $stmt = $pdo->prepare("UPDATE items SET title = ?, content = ?, start_at = ?, end_at = ? WHERE id = ? AND user_id = ? AND item_type = 'event' AND deleted_at IS NULL");
                $stmt->execute([$title, $description, $startAt, $endAt, $id, $uid]);
                if ($stmt->rowCount() === 0) {
                    $check = $pdo->prepare("SELECT id FROM items WHERE id = ? AND user_id = ? AND item_type = 'event' AND deleted_at IS NULL");
                    $check->execute([$id, $uid]);
                    if (!$check->fetchColumn()) throw new RuntimeException('رویداد موردنظر پیدا نشد.');
                }
                $_SESSION['flash_message'] = 'رویداد با موفقیت ویرایش شد.';
            } else {
                $stmt = $pdo->prepare("INSERT INTO items (user_id, item_type, title, content, start_at, end_at) VALUES (?, 'event', ?, ?, ?, ?)");
                $stmt->execute([$uid, $title, $description, $startAt, $endAt]);
                $_SESSION['flash_message'] = 'رویداد جدید ثبت شد.';
            }
        } elseif ($action === 'delete_event') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('شناسه رویداد معتبر نیست.');
            $stmt = $pdo->prepare("UPDATE items SET deleted_at = NOW() WHERE id = ? AND user_id = ? AND item_type = 'event' AND deleted_at IS NULL");
            $stmt->execute([$id, $uid]);
            if ($stmt->rowCount() < 1) throw new RuntimeException('رویداد پیدا نشد یا قبلاً حذف شده است.');
            $_SESSION['flash_message'] = 'رویداد به زباله‌دان منتقل شد.';
        } elseif ($action === 'restore_event') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('شناسه رویداد معتبر نیست.');
            $stmt = $pdo->prepare("UPDATE items SET deleted_at = NULL WHERE id = ? AND user_id = ? AND item_type = 'event' AND deleted_at IS NOT NULL");
            $stmt->execute([$id, $uid]);
            if ($stmt->rowCount() < 1) throw new RuntimeException('رویداد حذف‌شده پیدا نشد.');
            $_SESSION['flash_message'] = 'رویداد بازیابی شد.';
        } elseif ($action === 'force_delete_event') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('شناسه رویداد معتبر نیست.');
            $stmt = $pdo->prepare("DELETE FROM items WHERE id = ? AND user_id = ? AND item_type = 'event' AND deleted_at IS NOT NULL");
            $stmt->execute([$id, $uid]);
            if ($stmt->rowCount() < 1) throw new RuntimeException('رویداد حذف‌شده پیدا نشد.');
            $_SESSION['flash_message'] = 'رویداد برای همیشه حذف شد.';
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e instanceof RuntimeException ? $e->getMessage() : 'عملیات انجام نشد. لطفاً دوباره تلاش کنید.';
        if (!($e instanceof RuntimeException)) error_log('Events module error: ' . $e->getMessage());
    }

    eventRedirect($postFilter, $postSearch);
}

// ─── آمار رویدادها ───
$stats = ['upcoming' => 0, 'past' => 0, 'trash' => 0];
$stmt = $pdo->prepare("SELECT
    SUM(CASE WHEN deleted_at IS NULL AND DATE(start_at) >= CURDATE() THEN 1 ELSE 0 END) AS upcoming_count,
    SUM(CASE WHEN deleted_at IS NULL AND DATE(start_at) < CURDATE() THEN 1 ELSE 0 END) AS past_count,
    SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END) AS trash_count
    FROM items WHERE user_id = ? AND item_type = 'event'");
$stmt->execute([$uid]);
$counts = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
$stats['upcoming'] = (int)($counts['upcoming_count'] ?? 0);
$stats['past'] = (int)($counts['past_count'] ?? 0);
$stats['trash'] = (int)($counts['trash_count'] ?? 0);

// ─── دریافت فهرست ───
$where = ["user_id = ?", "item_type = 'event'"];
$params = [$uid];
if ($filter === 'trash') {
    $where[] = 'deleted_at IS NOT NULL';
} else {
    $where[] = 'deleted_at IS NULL';
    if ($filter === 'upcoming') $where[] = 'DATE(start_at) >= CURDATE()';
    if ($filter === 'past') $where[] = 'DATE(start_at) < CURDATE()';
}
if ($search !== '') {
    $where[] = '(title LIKE ? OR content LIKE ?)';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
}
$order = $filter === 'trash' ? 'deleted_at DESC, id DESC' : ($filter === 'past' ? 'start_at DESC, id DESC' : 'start_at ASC, id ASC');
$sql = 'SELECT id, title, content, start_at, end_at, deleted_at, created_at FROM items WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $order . ' LIMIT 250';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$events = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ─── رویداد در حال ویرایش ───
$editEvent = null;
if (isset($_GET['edit']) && ctype_digit((string)$_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT id, title, content, start_at, end_at FROM items WHERE id = ? AND user_id = ? AND item_type = 'event' AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([(int)$_GET['edit'], $uid]);
    $editEvent = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
.ev-header{background:linear-gradient(135deg,#164e63 0%,#0891b2 100%);border-radius:20px;padding:1.6rem 1.8rem;color:#fff;margin-bottom:1.25rem}
.ev-header h3{color:#fff;font-weight:800;margin:0 0 .3rem}.ev-header p{color:rgba(255,255,255,.78);margin:0}
.ev-stat{border:1px solid var(--ds-border);background:var(--ds-surface);border-radius:15px;padding:1rem;height:100%;display:flex;align-items:center;gap:.85rem}
.ev-stat-icon{width:43px;height:43px;border-radius:12px;display:grid;place-items:center;font-size:1.2rem;flex-shrink:0}
.ev-stat strong{display:block;font-size:1.45rem;line-height:1.2}.ev-stat small{color:var(--ds-text-muted)}
.ev-toolbar{display:flex;gap:.6rem;align-items:center;flex-wrap:wrap}.ev-filter{display:inline-flex;align-items:center;gap:.35rem;padding:.48rem .85rem;border:1px solid var(--ds-border);border-radius:999px;text-decoration:none;color:var(--ds-text);font-size:.88rem;background:var(--ds-surface)}.ev-filter.active{background:var(--ds-primary);border-color:var(--ds-primary);color:#fff}
.ev-card{border:1px solid var(--ds-border);border-radius:15px;background:var(--ds-surface);padding:1rem;height:100%;transition:transform .18s,border-color .18s}.ev-card:hover{transform:translateY(-2px);border-color:var(--ds-primary)}
.ev-date{min-width:58px;text-align:center;border-radius:12px;padding:.55rem .35rem;background:rgba(8,145,178,.1);color:#0891b2}.ev-date strong{display:block;font-size:1.2rem;line-height:1.25}.ev-date small{font-size:.72rem}
.ev-title{font-weight:750;margin:0 0 .35rem;overflow-wrap:anywhere}.ev-description{font-size:.88rem;color:var(--ds-text-muted);white-space:pre-line;overflow-wrap:anywhere}.ev-meta{display:flex;gap:.8rem;flex-wrap:wrap;color:var(--ds-text-muted);font-size:.78rem;margin-top:.75rem}.ev-actions{display:flex;gap:.35rem;align-items:center}
.ev-empty{text-align:center;padding:3rem 1rem;color:var(--ds-text-muted)}.ev-empty i{font-size:2.7rem;opacity:.35;display:block;margin-bottom:.7rem}
@media(max-width:576px){.ev-header{padding:1.2rem}.ev-toolbar{align-items:stretch}.ev-toolbar form{width:100%}.ev-toolbar form input{min-width:0}}
</style>

<div class="ev-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div><h3><i class="bi bi-calendar-event me-2"></i>مدیریت رویدادها</h3><p>همه رویدادهای ثبت‌شده در تقویم، از همین‌جا مدیریت می‌شوند.</p></div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="calendar.php" class="btn btn-light"><i class="bi bi-calendar3 me-1"></i>تقویم</a>
            <button class="btn btn-warning fw-semibold" data-bs-toggle="modal" data-bs-target="#eventFormModal"><i class="bi bi-plus-lg me-1"></i>رویداد جدید</button>
        </div>
    </div>
</div>

<?php if ($message !== ''): ?><div class="alert alert-success alert-dismissible fade show" data-no-toast><?= e($message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="alert alert-danger alert-dismissible fade show" data-no-toast><?= e($error) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-4"><div class="ev-stat"><div class="ev-stat-icon bg-info bg-opacity-10 text-info"><i class="bi bi-calendar2-week"></i></div><div><strong><?= $stats['upcoming'] ?></strong><small>رویداد پیش‌رو</small></div></div></div>
    <div class="col-6 col-lg-4"><div class="ev-stat"><div class="ev-stat-icon bg-secondary bg-opacity-10 text-secondary"><i class="bi bi-calendar-check"></i></div><div><strong><?= $stats['past'] ?></strong><small>رویداد گذشته</small></div></div></div>
    <div class="col-6 col-lg-4"><div class="ev-stat"><div class="ev-stat-icon bg-danger bg-opacity-10 text-danger"><i class="bi bi-trash3"></i></div><div><strong><?= $stats['trash'] ?></strong><small>زباله‌دان</small></div></div></div>
</div>

<div class="card mb-3"><div class="card-body d-flex justify-content-between align-items-center flex-wrap gap-3">
    <div class="ev-toolbar">
        <a class="ev-filter <?= $filter === 'upcoming' ? 'active' : '' ?>" href="events.php?filter=upcoming"><i class="bi bi-calendar2-plus"></i> پیش‌رو</a>
        <a class="ev-filter <?= $filter === 'all' ? 'active' : '' ?>" href="events.php?filter=all">همه فعال‌ها</a>
        <a class="ev-filter <?= $filter === 'past' ? 'active' : '' ?>" href="events.php?filter=past">گذشته</a>
        <a class="ev-filter <?= $filter === 'trash' ? 'active' : '' ?>" href="events.php?filter=trash"><i class="bi bi-trash"></i> زباله‌دان</a>
    </div>
    <form method="GET" class="d-flex gap-2">
        <input type="hidden" name="filter" value="<?= e($filter) ?>">
        <input type="search" name="q" class="form-control" value="<?= e($search) ?>" placeholder="جست‌وجوی عنوان یا توضیحات..." aria-label="جست‌وجو">
        <button class="btn btn-outline-primary" type="submit"><i class="bi bi-search"></i></button>
        <?php if ($search !== ''): ?><a href="events.php?filter=<?= e($filter) ?>" class="btn btn-outline-secondary" title="پاک کردن جست‌وجو"><i class="bi bi-x-lg"></i></a><?php endif; ?>
    </form>
</div></div>

<?php if (!$events): ?>
    <div class="card"><div class="ev-empty"><i class="bi bi-calendar2-x"></i><h5>رویدادی برای نمایش وجود ندارد</h5><p class="mb-3"><?= $search !== '' ? 'عبارتی که جست‌وجو کردی نتیجه‌ای نداشت.' : ($filter === 'trash' ? 'زباله‌دان خالی است.' : 'می‌توانی اولین رویدادت را ثبت کنی.') ?></p><?php if ($filter !== 'trash'): ?><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#eventFormModal"><i class="bi bi-plus-lg me-1"></i>ثبت رویداد</button><?php endif; ?></div></div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($events as $event):
            $dateTs = strtotime($event['start_at']);
            $jalali = eventGregorianToJalali($event['start_at']);
            $jalaliParts = explode('/', $jalali);
            $timeStart = date('H:i', $dateTs);
            $hasTime = $timeStart !== '00:00';
            $timeEnd = !empty($event['end_at']) ? date('H:i', strtotime($event['end_at'])) : '';
        ?>
            <div class="col-12 col-xl-6"><div class="ev-card">
                <div class="d-flex gap-3">
                    <div class="ev-date"><strong><?= e($jalaliParts[2] ?? '') ?></strong><small><?= e(($jalaliParts[1] ?? '') . '/' . ($jalaliParts[0] ?? '')) ?></small></div>
                    <div class="flex-grow-1 min-w-0">
                        <div class="d-flex justify-content-between align-items-start gap-2"><h6 class="ev-title"><?= e($event['title']) ?></h6><div class="ev-actions flex-shrink-0">
                            <?php if ($filter === 'trash'): ?>
                                <form method="POST" class="d-inline"><?= csrfField() ?><input type="hidden" name="action" value="restore_event"><input type="hidden" name="id" value="<?= (int)$event['id'] ?>"><input type="hidden" name="return_filter" value="trash"><button class="btn btn-sm btn-outline-success" title="بازیابی"><i class="bi bi-arrow-counterclockwise"></i></button></form>
                            <?php else: ?>
                                <a class="btn btn-sm btn-outline-primary" href="events.php?filter=<?= e($filter) ?>&edit=<?= (int)$event['id'] ?><?= $search !== '' ? '&q=' . rawurlencode($search) : '' ?>" title="ویرایش"><i class="bi bi-pencil"></i></a>
                                <form method="POST" class="d-inline" onsubmit="return confirm('رویداد به زباله‌دان منتقل شود؟')"><?= csrfField() ?><input type="hidden" name="action" value="delete_event"><input type="hidden" name="id" value="<?= (int)$event['id'] ?>"><input type="hidden" name="return_filter" value="<?= e($filter) ?>"><input type="hidden" name="return_q" value="<?= e($search) ?>"><button class="btn btn-sm btn-outline-danger" title="حذف"><i class="bi bi-trash"></i></button></form>
                            <?php endif; ?>
                        </div></div>
                        <?php if (!empty($event['content'])): ?><div class="ev-description"><?= e($event['content']) ?></div><?php endif; ?>
                        <div class="ev-meta"><span><i class="bi bi-clock me-1"></i><?= $hasTime ? e($timeStart . ($timeEnd !== '' ? ' تا ' . $timeEnd : '')) : 'تمام روز' ?></span><?php if (!empty($event['end_at']) && date('Y-m-d', strtotime($event['start_at'])) !== date('Y-m-d', strtotime($event['end_at']))): ?><span><i class="bi bi-calendar-range me-1"></i>تا <?= e(eventGregorianToJalali($event['end_at'])) ?></span><?php endif; ?></div>
                    </div>
                </div>
            </div></div>
        <?php endforeach; ?>
    </div>
    <?php if (count($events) >= 250): ?><p class="text-muted small mt-3 text-center">حداکثر ۲۵۰ رویداد نمایش داده شده است؛ برای یافتن مورد خاص از جست‌وجو استفاده کن.</p><?php endif; ?>
<?php endif; ?>

<div class="modal fade" id="eventFormModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_event">
            <input type="hidden" name="id" value="<?= (int)($editEvent['id'] ?? 0) ?>">
            <input type="hidden" name="return_filter" value="<?= e($filter) ?>">
            <input type="hidden" name="return_q" value="<?= e($search) ?>">
            <div class="modal-header"><h5 class="modal-title"><i class="bi bi-calendar-event me-2"></i><?= $editEvent ? 'ویرایش رویداد' : 'ثبت رویداد جدید' ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button></div>
            <div class="modal-body">
                <div class="mb-3"><label class="form-label">عنوان رویداد *</label><input type="text" name="title" class="form-control" maxlength="255" required value="<?= e($editEvent['title'] ?? '') ?>" placeholder="مثلاً جلسه، تولد یا قرار ملاقات"></div>
                <div class="mb-3"><label class="form-label">توضیحات</label><textarea name="description" class="form-control" rows="3" placeholder="جزئیات رویداد..."><?= e($editEvent['content'] ?? '') ?></textarea></div>
                <div class="mb-3"><label class="form-label">تاریخ رویداد *</label><input type="text" name="event_date" class="form-control jalali-datepicker" required autocomplete="off" placeholder="1405/09/01" value="<?= e(eventGregorianToJalali($editEvent['start_at'] ?? null)) ?>"></div>
                <div class="row g-2"><div class="col-6"><label class="form-label">ساعت شروع</label><input type="time" name="start_time" class="form-control" value="<?= !empty($editEvent['start_at']) && date('H:i', strtotime($editEvent['start_at'])) !== '00:00' ? e(date('H:i', strtotime($editEvent['start_at']))) : '' ?>"></div><div class="col-6"><label class="form-label">ساعت پایان</label><input type="time" name="end_time" class="form-control" value="<?= !empty($editEvent['end_at']) ? e(date('H:i', strtotime($editEvent['end_at']))) : '' ?>"></div></div>
                <div class="form-text mt-2">اگر ساعت شروع و پایان را خالی بگذاری، رویداد تمام‌روز ثبت می‌شود.</div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2 me-1"></i>ذخیره رویداد</button></div>
        </form>
    </div></div>
</div>

<?php if (isset($_GET['new']) || $editEvent): ?><script>document.addEventListener('DOMContentLoaded',function(){var m=document.getElementById('eventFormModal');if(m&&window.bootstrap){bootstrap.Modal.getOrCreateInstance(m).show();}});</script><?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
