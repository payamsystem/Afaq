<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();
requireModule('todos');

$current_page = 'todos';
$page_title = 'کارها';
$uid = (int) currentUserId();
$message = (string)($_SESSION['flash_message'] ?? '');
$error = (string)($_SESSION['flash_error'] ?? '');
unset($_SESSION['flash_message'], $_SESSION['flash_error']);

/** Read a scalar POST value safely. */
function todoPostString(string $key, int $max = 10000): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value) && !is_numeric($value)) return '';
    $value = trim((string)$value);
    if (function_exists('mb_substr')) return mb_substr($value, 0, $max, 'UTF-8');
    return substr($value, 0, $max);
}

/** Convert YYYY/M/D Jalali date to Gregorian YYYY-MM-DD. */
function todoJalaliToGregorian(?string $value): ?string
{
    $value = trim((string)$value);
    if ($value === '') return null;
    if (!preg_match('~^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$~', $value, $m)) {
        throw new InvalidArgumentException('قالب تاریخ واردشده معتبر نیست.');
    }
    $jy = (int)$m[1]; $jm = (int)$m[2]; $jd = (int)$m[3];
    if ($jm < 1 || $jm > 12 || $jd < 1 || $jd > 31) {
        throw new InvalidArgumentException('تاریخ واردشده معتبر نیست.');
    }
    if (!function_exists('jalali_to_gregorian')) {
        throw new RuntimeException('تابع تبدیل تاریخ شمسی در دسترس نیست.');
    }
    // Reject impossible Jalali dates instead of accepting normalized overflow values.
    if (function_exists('gregorian_to_jalali')) {
        [$gy, $gm, $gd] = jalali_to_gregorian($jy, $jm, $jd);
        $gy = (int)$gy; $gm = (int)$gm; $gd = (int)$gd;
        if (!checkdate($gm, $gd, $gy)) throw new InvalidArgumentException('تاریخ واردشده معتبر نیست.');
        [$ry, $rm, $rd] = gregorian_to_jalali($gy, $gm, $gd);
        if ((int)$ry !== $jy || (int)$rm !== $jm || (int)$rd !== $jd) {
            throw new InvalidArgumentException('تاریخ شمسی واردشده معتبر نیست.');
        }
    } else {
        // Validate month lengths when no reverse converter is available.
        $maxDay = $jm <= 6 ? 31 : ($jm <= 11 ? 30 : 30);
        if ($jd > $maxDay) throw new InvalidArgumentException('تاریخ شمسی واردشده معتبر نیست.');
        [$gy, $gm, $gd] = jalali_to_gregorian($jy, $jm, $jd);
        $gy = (int)$gy; $gm = (int)$gm; $gd = (int)$gd;
        if (!checkdate($gm, $gd, $gy)) throw new InvalidArgumentException('تاریخ واردشده معتبر نیست.');
    }
    return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
}

function todoValidateCategory(PDO $pdo, int $categoryId, int $uid): ?int
{
    if ($categoryId <= 0) return null;
    $stmt = $pdo->prepare('SELECT id FROM categories WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$categoryId, $uid]);
    if (!$stmt->fetchColumn()) {
        throw new InvalidArgumentException('دسته‌بندی انتخاب‌شده معتبر نیست.');
    }
    return $categoryId;
}

function todoTextSlice(string $value, int $length): string
{
    return function_exists('mb_substr')
        ? mb_substr($value, 0, $length, 'UTF-8')
        : substr($value, 0, $length);
}

function todoPostInt(string $key, int $default = 0): int
{
    $value = $_POST[$key] ?? null;
    if (!is_scalar($value) || !preg_match('/^-?\d+$/', (string)$value)) return $default;
    return (int)$value;
}

function todoNormalizeConfig(PDO $pdo, int $uid): array
{
    $title = todoPostString('title', 250);
    if ($title === '') throw new InvalidArgumentException('عنوان کار را وارد کنید.');
    $priority = todoPostString('priority', 20);
    if (!in_array($priority, ['low', 'medium', 'high'], true)) $priority = 'medium';
    $categoryId = todoValidateCategory($pdo, todoPostInt('category_id'), $uid);
    $dueDate = todoJalaliToGregorian(todoPostString('due_date', 20));
    $repeatType = todoPostString('repeat_type', 20);
    if (!in_array($repeatType, ['none', 'daily', 'weekly', 'monthly', 'yearly', 'custom'], true)) $repeatType = 'none';
    $interval = max(1, min(365, todoPostInt('repeat_interval', 1)));
    $endType = todoPostString('repeat_end_type', 20);
    if (!in_array($endType, ['never', 'after_count', 'on_date'], true)) $endType = 'never';
    $endCount = $endType === 'after_count' ? max(2, min(10000, todoPostInt('repeat_end_count', 2))) : null;
    $until = $endType === 'on_date' ? todoJalaliToGregorian(todoPostString('repeat_until', 20)) : null;
    if ($endType === 'on_date' && !$until) throw new InvalidArgumentException('تاریخ پایان تکرار را وارد کنید.');
    if ($endType === 'on_date' && $dueDate && $until < $dueDate) {
        throw new InvalidArgumentException('تاریخ پایان تکرار نمی‌تواند قبل از موعد اولین کار باشد.');
    }
    $weekdays = null;
    if ($repeatType === 'custom') {
        $raw = $_POST['repeat_weekdays'] ?? [];
        if (!is_array($raw)) $raw = [];
        $days = [];
        foreach ($raw as $day) {
            if (is_scalar($day) && preg_match('/^[0-6]$/', (string)$day)) $days[] = (int)$day;
        }
        $days = array_values(array_unique($days));
        if (!$days) throw new InvalidArgumentException('برای تکرار سفارشی حداقل یک روز هفته انتخاب کنید.');
        sort($days);
        $weekdays = implode(',', $days);
    }
    if ($repeatType === 'none') {
        $interval = 1; $endType = 'never'; $endCount = null; $until = null; $weekdays = null;
    }
    return [
        'title' => $title,
        'content' => todoPostString('description', 10000),
        'priority' => $priority,
        'due_at' => $dueDate ? $dueDate . ' 00:00:00' : null,
        'category_id' => $categoryId,
        'repeat_type' => $repeatType,
        'repeat_interval' => $interval,
        'repeat_end_type' => $endType,
        'repeat_end_count' => $endCount,
        'repeat_until' => $until,
        'repeat_weekdays' => $weekdays,
    ];
}

/** Calculate the next occurrence without relying on fragile month-end overflow. */
function todoNextRepeatDate(array $task): ?string
{
    if (empty($task['due_at'])) return null;
    try { $date = new DateTimeImmutable((string)$task['due_at']); }
    catch (Throwable) { return null; }
    $interval = max(1, (int)($task['repeat_interval'] ?? 1));
    switch ((string)($task['repeat_type'] ?? 'none')) {
        case 'daily': return $date->modify('+' . $interval . ' days')->format('Y-m-d');
        case 'weekly': return $date->modify('+' . $interval . ' weeks')->format('Y-m-d');
        case 'yearly':
            $year = (int)$date->format('Y') + $interval;
            $month = (int)$date->format('m');
            $day = (int)$date->format('d');
            return sprintf('%04d-%02d-%02d', $year, $month, min($day, cal_days_in_month(CAL_GREGORIAN, $month, $year)));
        case 'monthly':
            $year = (int)$date->format('Y'); $month = (int)$date->format('m') + $interval;
            $year += intdiv($month - 1, 12); $month = (($month - 1) % 12) + 1;
            $day = min((int)$date->format('d'), cal_days_in_month(CAL_GREGORIAN, $month, $year));
            return sprintf('%04d-%02d-%02d', $year, $month, $day);
        case 'custom':
            $days = array_filter(array_map('intval', explode(',', (string)($task['repeat_weekdays'] ?? ''))), fn($d) => $d >= 0 && $d <= 6);
            if (!$days) return null;
            for ($i = 1; $i <= 7; $i++) {
                $candidate = $date->modify('+' . $i . ' days');
                if (in_array((int)$candidate->format('w'), $days, true)) return $candidate->format('Y-m-d');
            }
            return null;
    }
    return null;
}

function todoCanCreateNext(array $task, string $nextDate): bool
{
    $nextCount = (int)($task['repeat_count'] ?? 0) + 1;
    if (($task['repeat_end_type'] ?? 'never') === 'after_count' && !empty($task['repeat_end_count']) && $nextCount >= (int)$task['repeat_end_count']) return false;
    if (($task['repeat_end_type'] ?? 'never') === 'on_date' && !empty($task['repeat_until']) && $nextDate > substr((string)$task['repeat_until'], 0, 10)) return false;
    return true;
}

function todoInsertOccurrence(PDO $pdo, int $uid, array $parent, string $date): int
{
    $stmt = $pdo->prepare("INSERT INTO items
        (parent_task_id, user_id, item_type, title, content, priority, due_at, category_id,
         repeat_type, repeat_interval, repeat_end_type, repeat_end_count, repeat_until,
         repeat_weekdays, repeat_count, remind_at)
        VALUES (?, ?, 'task', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)");
    $stmt->execute([
        (int)$parent['id'], $uid, $parent['title'], $parent['content'] ?? '', $parent['priority'] ?? 'medium',
        $date . ' 00:00:00', $parent['category_id'] ?? null, $parent['repeat_type'] ?? 'none',
        max(1, (int)($parent['repeat_interval'] ?? 1)), $parent['repeat_end_type'] ?? 'never',
        $parent['repeat_end_count'] ?? null, $parent['repeat_until'] ?? null,
        $parent['repeat_weekdays'] ?? null, (int)($parent['repeat_count'] ?? 0) + 1
    ]);
    return (int)$pdo->lastInsertId();
}

/**
 * Synchronize active future occurrences after editing an occurrence.
 * Completed or deleted occurrences are never overwritten or resurrected.
 */
function todoSyncFutureOccurrences(PDO $pdo, int $uid, array $root, array $config): void
{
    $visited = [(int)$root['id'] => true];
    $current = $root;
    $limit = 500;
    while ($limit-- > 0) {
        $stmt = $pdo->prepare('SELECT * FROM items WHERE parent_task_id = ? AND user_id = ? AND item_type = \'task\' AND remind_at IS NULL ORDER BY id ASC FOR UPDATE');
        $stmt->execute([(int)$current['id'], $uid]);
        $children = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($children) > 1) throw new RuntimeException('زنجیره تکرار این کار ناسازگار است؛ برای جلوگیری از تغییر اشتباه، ویرایش متوقف شد.');
        if (!$children) break;
        $child = $children[0];
        $childId = (int)$child['id'];
        if (isset($visited[$childId])) throw new RuntimeException('در زنجیره تکرار، حلقه شناسایی شد.');
        $visited[$childId] = true;
        $isDeleted = !empty($child['deleted_at']);
        $isDone = (int)$child['is_done'] === 1;
        if (!$isDeleted && !$isDone) {
            if (($config['repeat_type'] ?? 'none') === 'none') {
                $pdo->prepare('UPDATE items SET deleted_at = NOW() WHERE id = ? AND user_id = ? AND deleted_at IS NULL AND is_done = 0')->execute([$childId, $uid]);
            } else {
                $fields = $config;
                $fields['due_at'] = $child['due_at']; // preserve occurrence date
                $sql = 'UPDATE items SET title=?, content=?, priority=?, category_id=?, repeat_type=?, repeat_interval=?, repeat_end_type=?, repeat_end_count=?, repeat_until=?, repeat_weekdays=? WHERE id=? AND user_id=? AND deleted_at IS NULL AND is_done=0';
                $pdo->prepare($sql)->execute([
                    $fields['title'], $fields['content'], $fields['priority'], $fields['category_id'],
                    $fields['repeat_type'], $fields['repeat_interval'], $fields['repeat_end_type'],
                    $fields['repeat_end_count'], $fields['repeat_until'], $fields['repeat_weekdays'], $childId, $uid
                ]);
            }
        }
        $current = $child;
    }
    if ($limit <= 0) throw new RuntimeException('تعداد رخدادهای تکرار بیش از حد مجاز است.');
}

function todoRedirect(array $query = []): never
{
    $url = 'todos.php';
    if ($query) $url .= '?' . http_build_query($query);
    redirect($url);
}

// ----------------------------- POST actions -----------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!verifyCsrf()) throw new RuntimeException('نشست شما منقضی شده است. صفحه را تازه‌سازی کنید.');
        $action = todoPostString('action', 40);
        $id = todoPostInt('id');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        if ($action === 'bulk_tasks') {
            $bulkAction = todoPostString('bulk_action', 30);
            $rawIds = $_POST['selected_ids'] ?? [];
            if (!is_array($rawIds)) $rawIds = [];
            $selectedIds = [];
            foreach ($rawIds as $rawId) {
                if (is_scalar($rawId) && ctype_digit((string)$rawId) && (int)$rawId > 0) {
                    $selectedIds[] = (int)$rawId;
                }
            }
            $selectedIds = array_values(array_unique($selectedIds));
            if (!$selectedIds) throw new InvalidArgumentException('حداقل یک کار را انتخاب کنید.');
            if (count($selectedIds) > 100) throw new InvalidArgumentException('در هر بار حداکثر ۱۰۰ کار را می‌توانید انتخاب کنید.');
            if (!in_array($bulkAction, ['delete', 'priority', 'category'], true)) {
                throw new InvalidArgumentException('نوع عملیات گروهی معتبر نیست.');
            }

            $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
            $pdo->beginTransaction();
            $lock = $pdo->prepare("SELECT id FROM items WHERE id IN ($placeholders) AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL FOR UPDATE");
            $lock->execute(array_merge($selectedIds, [$uid]));
            $validIds = array_map('intval', $lock->fetchAll(PDO::FETCH_COLUMN));
            if (!$validIds) throw new RuntimeException('هیچ‌کدام از کارهای انتخاب‌شده قابل تغییر نیستند.');
            $validPlaceholders = implode(',', array_fill(0, count($validIds), '?'));

            if ($bulkAction === 'delete') {
                $stmt = $pdo->prepare("UPDATE items SET deleted_at=NOW() WHERE id IN ($validPlaceholders) AND user_id=? AND item_type='task' AND deleted_at IS NULL");
                $stmt->execute(array_merge($validIds, [$uid]));
                $message = count($validIds) . ' کار به سطل زباله منتقل شد.';
            } elseif ($bulkAction === 'priority') {
                $priority = todoPostString('bulk_priority', 20);
                if (!in_array($priority, ['low', 'medium', 'high'], true)) throw new InvalidArgumentException('اولویت انتخاب‌شده معتبر نیست.');
                $stmt = $pdo->prepare("UPDATE items SET priority=? WHERE id IN ($validPlaceholders) AND user_id=? AND item_type='task' AND deleted_at IS NULL");
                $stmt->execute(array_merge([$priority], $validIds, [$uid]));
                $message = 'اولویت ' . count($validIds) . ' کار تغییر کرد.';
            } else {
                $categoryRaw = todoPostString('bulk_category', 20);
                $categoryId = (int)$categoryRaw;
                if ($categoryId > 0 && !todoValidateCategory($pdo, $categoryId, $uid)) {
                    throw new InvalidArgumentException('دسته‌بندی انتخاب‌شده معتبر نیست.');
                }
                $stmt = $pdo->prepare("UPDATE items SET category_id=? WHERE id IN ($validPlaceholders) AND user_id=? AND item_type='task' AND deleted_at IS NULL");
                $stmt->execute(array_merge([$categoryId > 0 ? $categoryId : null], $validIds, [$uid]));
                $message = 'دسته‌بندی ' . count($validIds) . ' کار تغییر کرد.';
            }
            $pdo->commit();
        } elseif ($action === 'add' || $action === 'edit') {
            $config = todoNormalizeConfig($pdo, $uid);
            if ($action === 'add') {
                $stmt = $pdo->prepare("INSERT INTO items
                    (user_id, item_type, title, content, priority, due_at, category_id,
                     repeat_type, repeat_interval, repeat_end_type, repeat_end_count, repeat_until, repeat_weekdays, remind_at)
                    VALUES (?, 'task', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)");
                $stmt->execute([$uid, $config['title'], $config['content'], $config['priority'], $config['due_at'], $config['category_id'], $config['repeat_type'], $config['repeat_interval'], $config['repeat_end_type'], $config['repeat_end_count'], $config['repeat_until'], $config['repeat_weekdays']]);
                $message = 'کار با موفقیت اضافه شد.';
            } else {
                if ($id <= 0) throw new InvalidArgumentException('شناسه کار معتبر نیست.');
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT * FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL FOR UPDATE");
                $stmt->execute([$id, $uid]);
                $root = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$root) throw new RuntimeException('کار موردنظر پیدا نشد یا قابل ویرایش نیست.');
                $stmt = $pdo->prepare("UPDATE items SET title=?, content=?, priority=?, due_at=?, category_id=?, repeat_type=?, repeat_interval=?, repeat_end_type=?, repeat_end_count=?, repeat_until=?, repeat_weekdays=? WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL");
                $stmt->execute([$config['title'], $config['content'], $config['priority'], $config['due_at'], $config['category_id'], $config['repeat_type'], $config['repeat_interval'], $config['repeat_end_type'], $config['repeat_end_count'], $config['repeat_until'], $config['repeat_weekdays'], $id, $uid]);
                $root = array_merge($root, $config);
                todoSyncFutureOccurrences($pdo, $uid, $root, $config);
                $pdo->commit();
                $message = 'کار ویرایش شد.';
            }
        } elseif ($action === 'toggle') {
            if ($id <= 0) throw new InvalidArgumentException('شناسه کار معتبر نیست.');
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT * FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL FOR UPDATE");
            $stmt->execute([$id, $uid]);
            $task = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$task) throw new RuntimeException('کار پیدا نشد.');
            $newStatus = (int)$task['is_done'] === 1 ? 0 : 1;
            $stmt = $pdo->prepare("UPDATE items SET is_done=? WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL");
            $stmt->execute([$newStatus, $id, $uid]);
            if ($newStatus === 1 && ($task['repeat_type'] ?? 'none') !== 'none' && !empty($task['due_at'])) {
                $nextDate = todoNextRepeatDate($task);
                if ($nextDate && todoCanCreateNext($task, $nextDate)) {
                    $check = $pdo->prepare("SELECT id FROM items WHERE parent_task_id=? AND user_id=? AND item_type='task' AND remind_at IS NULL LIMIT 1 FOR UPDATE");
                    $check->execute([$id, $uid]);
                    if (!$check->fetchColumn()) todoInsertOccurrence($pdo, $uid, $task, $nextDate);
                }
            }
            $pdo->commit();
            $message = $newStatus ? 'کار انجام‌شده ثبت شد.' : 'وضعیت کار به فعال تغییر کرد.';
        } elseif ($action === 'delete') {
            if ($id <= 0) throw new InvalidArgumentException('شناسه کار معتبر نیست.');
            $stmt = $pdo->prepare("UPDATE items SET deleted_at=NOW() WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL");
            $stmt->execute([$id, $uid]);
            if (!$stmt->rowCount()) throw new RuntimeException('کار پیدا نشد یا قبلاً حذف شده است.');
            $message = 'کار به سطل زباله منتقل شد.';
        } elseif ($action === 'restore') {
            if ($id <= 0) throw new InvalidArgumentException('شناسه کار معتبر نیست.');
            $stmt = $pdo->prepare("UPDATE items SET deleted_at=NULL WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NOT NULL");
            $stmt->execute([$id, $uid]);
            if (!$stmt->rowCount()) throw new RuntimeException('کار قابل بازیابی پیدا نشد.');
            $message = 'کار بازیابی شد.';
        } elseif ($action === 'permanent_delete') {
            if ($id <= 0) throw new InvalidArgumentException('شناسه کار معتبر نیست.');
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT * FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NOT NULL FOR UPDATE");
            $stmt->execute([$id, $uid]);
            $parent = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$parent) throw new RuntimeException('کار حذف‌شده پیدا نشد.');
            $stmt = $pdo->prepare("SELECT id FROM items WHERE parent_task_id=? AND user_id=? AND item_type='task' AND remind_at IS NULL ORDER BY id ASC FOR UPDATE");
            $stmt->execute([$id, $uid]);
            $children = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (count($children) > 1) throw new RuntimeException('به‌دلیل ناسازگاری زنجیره، حذف دائمی انجام نشد.');
            if ($children) {
                $pdo->prepare('UPDATE items SET parent_task_id=? WHERE id=? AND user_id=?')->execute([$parent['parent_task_id'] ?: null, (int)$children[0], $uid]);
            }
            $pdo->prepare("DELETE FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NOT NULL")->execute([$id, $uid]);
            $pdo->commit();
            $message = 'کار برای همیشه حذف شد.';
        } elseif ($action === 'add_category' || $action === 'edit_category') {
            $name = todoPostString('cat_name', 100);
            $color = todoPostString('cat_color', 7);
            if ($name === '') throw new InvalidArgumentException('نام دسته را وارد کنید.');
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) throw new InvalidArgumentException('رنگ دسته معتبر نیست.');
            if ($action === 'add_category') {
                $stmt = $pdo->prepare('SELECT id FROM categories WHERE user_id=? AND LOWER(name)=LOWER(?) LIMIT 1');
                $stmt->execute([$uid, $name]);
                if ($stmt->fetchColumn()) throw new RuntimeException('این نام دسته‌بندی قبلاً ثبت شده است.');
                $pdo->prepare('INSERT INTO categories (user_id,name,color) VALUES (?,?,?)')->execute([$uid, $name, $color]);
                $message = 'دسته‌بندی جدید اضافه شد.';
                $_SESSION['reopen_modal'] = 'catModal';
            } else {
                if ($id <= 0) throw new InvalidArgumentException('شناسه دسته معتبر نیست.');
                $stmt = $pdo->prepare('SELECT id FROM categories WHERE user_id=? AND LOWER(name)=LOWER(?) AND id<>? LIMIT 1');
                $stmt->execute([$uid, $name, $id]);
                if ($stmt->fetchColumn()) throw new RuntimeException('این نام دسته‌بندی قبلاً ثبت شده است.');
                $stmt = $pdo->prepare('UPDATE categories SET name=?, color=? WHERE id=? AND user_id=?');
                $stmt->execute([$name, $color, $id, $uid]);
                if (!$stmt->rowCount()) {
                    $check = $pdo->prepare('SELECT id FROM categories WHERE id=? AND user_id=?'); $check->execute([$id,$uid]);
                    if (!$check->fetchColumn()) throw new RuntimeException('دسته‌بندی پیدا نشد.');
                }
                $message = 'دسته‌بندی ویرایش شد.';
                $_SESSION['reopen_modal'] = 'catModal';
            }
        } elseif ($action === 'delete_category') {
            if ($id <= 0) throw new InvalidArgumentException('شناسه دسته معتبر نیست.');
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT id FROM categories WHERE id=? AND user_id=? FOR UPDATE');
            $stmt->execute([$id, $uid]);
            if (!$stmt->fetchColumn()) throw new RuntimeException('دسته‌بندی پیدا نشد.');
            $pdo->prepare("UPDATE items SET category_id=NULL WHERE category_id=? AND user_id=? AND item_type='task'")->execute([$id, $uid]);
            $pdo->prepare('DELETE FROM categories WHERE id=? AND user_id=?')->execute([$id, $uid]);
            $pdo->commit();
            $message = 'دسته‌بندی حذف شد.';
            $_SESSION['reopen_modal'] = 'catModal';
        } else {
            throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
        }

        if ($pdo->inTransaction()) $pdo->commit();
        $_SESSION['flash_message'] = $message;
        todoRedirect();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Todos action error: ' . $ex->getMessage());
        $_SESSION['flash_error'] = $ex instanceof InvalidArgumentException || $ex instanceof RuntimeException ? $ex->getMessage() : 'خطایی هنگام ذخیره اطلاعات رخ داد.';
        if (in_array(todoPostString('action', 40), ['add_category','edit_category','delete_category'], true)) $_SESSION['reopen_modal'] = 'catModal';
        todoRedirect();
    }
}

// ----------------------------- Page data -----------------------------
$stmt = $pdo->prepare('SELECT * FROM categories WHERE user_id=? ORDER BY name');
$stmt->execute([$uid]);
$categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
$catMap = [];
foreach ($categories as $category) $catMap[(int)$category['id']] = $category;

// Fetch all category task counts in one query (avoids one COUNT query per category).
$categoryCounts = [];
$countStmt = $pdo->prepare("SELECT category_id, COUNT(*) AS task_count
    FROM items
    WHERE user_id = ? AND item_type = 'task' AND remind_at IS NULL
      AND deleted_at IS NULL AND category_id IS NOT NULL
    GROUP BY category_id");
$countStmt->execute([$uid]);
foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $countRow) {
    $categoryCounts[(int)$countRow['category_id']] = (int)$countRow['task_count'];
}

$filter = (string)($_GET['filter'] ?? 'active');
if (!in_array($filter, ['all','active','done','trash'], true)) $filter = 'active';
$categoryFilter = max(0, (int)($_GET['category'] ?? 0));
$search = trim(is_string($_GET['q'] ?? null) ? (string)$_GET['q'] : '');
$where = "user_id=? AND item_type='task' AND remind_at IS NULL";
$params = [$uid];
$where .= $filter === 'trash' ? ' AND deleted_at IS NOT NULL' : ' AND deleted_at IS NULL';
if ($filter === 'active') $where .= ' AND is_done=0';
if ($filter === 'done') $where .= ' AND is_done=1';
if ($categoryFilter > 0 && $filter !== 'trash') {
    if (isset($catMap[$categoryFilter])) { $where .= ' AND category_id=?'; $params[] = $categoryFilter; }
    else $categoryFilter = 0;
}
if ($search !== '') { $where .= ' AND (title LIKE ? OR content LIKE ?)'; $params[] = '%' . $search . '%'; $params[] = '%' . $search . '%'; }

$statsStmt = $pdo->prepare("SELECT COUNT(*) total,
    COALESCE(SUM(is_done=0),0) active, COALESCE(SUM(is_done=1),0) done,
    COALESCE(SUM(is_done=0 AND due_at IS NOT NULL AND DATE(due_at)<CURDATE()),0) overdue
    FROM items WHERE user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL");
$statsStmt->execute([$uid]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: ['total'=>0,'active'=>0,'done'=>0,'overdue'=>0];
$totalTasks = (int)$stats['total']; $doneTasks = (int)$stats['done'];
$progressPercent = $totalTasks > 0 ? (int)round($doneTasks * 100 / $totalTasks) : 0;

$sort = (string)($_GET['sort'] ?? 'default');
$sortOptions = [
    'default' => "CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END, (due_at IS NULL) ASC, due_at ASC, created_at DESC, id DESC",
    'newest' => 'created_at DESC, id DESC',
    'oldest' => 'created_at ASC, id ASC',
    'priority' => "CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END, created_at DESC, id DESC",
    'due' => '(due_at IS NULL) ASC, due_at ASC, created_at DESC, id DESC'
];
if (!isset($sortOptions[$sort])) $sort = 'default';

// Load a bounded page instead of fetching the user's entire task history.
$pageSize = 50;
$page = max(1, min(1000000, (int)($_GET['page'] ?? 1)));
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM items WHERE $where");
$countStmt->execute($params);
$filteredTaskCount = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($filteredTaskCount / $pageSize));
$page = min($page, $totalPages);
$pageOffset = ($page - 1) * $pageSize;

$stmt = $pdo->prepare("SELECT * FROM items WHERE $where ORDER BY {$sortOptions[$sort]} LIMIT ? OFFSET ?");
foreach ($params as $index => $value) {
    $stmt->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$stmt->bindValue(count($params) + 1, $pageSize, PDO::PARAM_INT);
$stmt->bindValue(count($params) + 2, $pageOffset, PDO::PARAM_INT);
$stmt->execute();
$todos = $stmt->fetchAll(PDO::FETCH_ASSOC);

$paginationParams = ['filter' => $filter, 'sort' => $sort];
if ($categoryFilter > 0) $paginationParams['category'] = $categoryFilter;
if ($search !== '') $paginationParams['q'] = $search;

$edit_todo = null;
if (isset($_GET['edit']) && ctype_digit((string)$_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([(int)$_GET['edit'], $uid]);
    $edit_todo = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
$selectedCategory = $categoryFilter > 0 ? ($catMap[$categoryFilter] ?? null) : null;

function repeatLabel(array $task): string
{
    $type = (string)($task['repeat_type'] ?? 'none');
    if ($type === 'none') return '';
    $interval = max(1, (int)($task['repeat_interval'] ?? 1));
    if ($type === 'custom') {
        $days = array_map('intval', explode(',', (string)($task['repeat_weekdays'] ?? '')));
        $labels = [6=>'شنبه',0=>'یکشنبه',1=>'دوشنبه',2=>'سه‌شنبه',3=>'چهارشنبه',4=>'پنج‌شنبه',5=>'جمعه'];
        $names = [];
        foreach ([6,0,1,2,3,4,5] as $day) if (in_array($day, $days, true)) $names[] = $labels[$day];
        return implode('، ', $names) ?: 'سفارشی';
    }
    $units = ['daily'=>'روز','weekly'=>'هفته','monthly'=>'ماه','yearly'=>'سال'];
    $unit = $units[$type] ?? '';
    return $interval === 1 ? "هر $unit" : "هر $interval $unit";
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
:root { --td-progress: <?= (int)$progressPercent ?>%; }
</style>

<!-- ═══════════════════════════════════════════════════════════
     Header
═══════════════════════════════════════════════════════════ -->
<div class="td-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h4><i class="bi bi-check2-square me-2"></i> کارها</h4>
            <p>مدیریت کارهای روزانه با اولویت و دسته‌بندی</p>
        </div>
        <div class="td-actions">
            <button class="td-btn" data-bs-toggle="modal" data-bs-target="#catModal">
                <i class="bi bi-tags"></i> دسته‌ها
            </button>
            <button class="td-btn" data-bs-toggle="modal" data-bs-target="#todoModal">
                <i class="bi bi-plus-lg"></i> کار جدید
            </button>
        </div>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success alert-dismissible fade show" data-no-toast>
        <?= e($message) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show" data-no-toast>
        <?= e($error) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- Stat cards -->
<div class="row g-2 mb-4">
    <div class="col-6 col-md-3">
        <a href="?filter=all" class="td-stat">
            <div class="card h-100 <?= $filter === 'all' ? 'active' : '' ?>">
                <div class="card-body text-center py-3">
                    <div class="stat-icon primary mx-auto"><i class="bi bi-list-task"></i></div>
                    <div class="stat-number text-primary"><?= (int)$stats['total'] ?></div>
                    <small class="text-muted">کل کارها</small>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="?filter=active" class="td-stat">
            <div class="card h-100 <?= $filter === 'active' ? 'active' : '' ?>">
                <div class="card-body text-center py-3">
                    <div class="stat-icon warning mx-auto"><i class="bi bi-hourglass-split"></i></div>
                    <div class="stat-number text-warning"><?= (int)$stats['active'] ?></div>
                    <small class="text-muted">فعال</small>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="?filter=done" class="td-stat">
            <div class="card h-100 <?= $filter === 'done' ? 'active' : '' ?>">
                <div class="card-body text-center py-3">
                    <div class="stat-icon success mx-auto"><i class="bi bi-check-circle"></i></div>
                    <div class="stat-number text-success"><?= (int)$stats['done'] ?></div>
                    <small class="text-muted">انجام‌شده</small>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <div class="card h-100">
            <div class="card-body text-center py-3">
                <div class="stat-icon danger mx-auto"><i class="bi bi-exclamation-triangle"></i></div>
                <div class="stat-number text-danger"><?= (int)$stats['overdue'] ?></div>
                <small class="text-muted">عقب‌افتاده</small>
            </div>
        </div>
    </div>
</div>

<!-- Progress -->
<?php if ($totalTasks > 0): ?>
<div class="td-progress">
    <div class="td-progress-circle">
        <span><?= $progressPercent ?>%</span>
    </div>
    <div class="td-progress-body">
        <h6><i class="bi bi-graph-up-arrow text-success me-1"></i> پیشرفت کارها</h6>
        <div class="progress">
            <div class="progress-bar" role="progressbar"
                 style="width: <?= $progressPercent ?>%;"
                 aria-valuenow="<?= $progressPercent ?>"
                 aria-valuemin="0" aria-valuemax="100"></div>
        </div>
        <small class="d-block mt-2">
            <?= $doneTasks ?> کار از <?= $totalTasks ?> کار انجام شده
        </small>
    </div>
</div>
<?php endif; ?>

<!-- Filter chips -->
<div class="td-filter-row">
    <a href="?filter=all<?= $categoryFilter > 0 ? '&category=' . $categoryFilter : '' ?>&sort=<?= urlencode($sort) ?>"
       class="td-chip <?= $filter === 'all' ? 'active' : '' ?>">
        <i class="bi bi-list-ul"></i> همه
        <span class="count"><?= (int)$stats['total'] ?></span>
    </a>
    <a href="?filter=active<?= $categoryFilter > 0 ? '&category=' . $categoryFilter : '' ?>&sort=<?= urlencode($sort) ?>"
       class="td-chip <?= $filter === 'active' ? 'active' : '' ?>">
        <i class="bi bi-hourglass-split"></i> فعال
        <span class="count"><?= (int)$stats['active'] ?></span>
    </a>
    <a href="?filter=done<?= $categoryFilter > 0 ? '&category=' . $categoryFilter : '' ?>&sort=<?= urlencode($sort) ?>"
       class="td-chip <?= $filter === 'done' ? 'active' : '' ?>">
        <i class="bi bi-check2-all"></i> انجام‌شده
        <span class="count"><?= (int)$stats['done'] ?></span>
    </a>
    <a href="?filter=trash&sort=<?= urlencode($sort) ?>"
       class="td-chip danger <?= $filter === 'trash' ? 'active' : '' ?>">
        <i class="bi bi-trash"></i> سطل زباله
    </a>

    <form class="d-inline-flex ms-auto gap-2" method="GET">
        <input type="hidden" name="filter" value="<?= e($filter) ?>">
        <input type="hidden" name="sort" value="<?= e($sort) ?>">
        <?php if ($categoryFilter > 0): ?>
            <input type="hidden" name="category" value="<?= (int)$categoryFilter ?>">
        <?php endif; ?>
        <input type="text" name="q" class="form-control form-control-sm" style="min-width: 150px;"
               placeholder="جستجو..." value="<?= e($search) ?>">
        <select name="sort" class="form-select form-select-sm" style="min-width: 130px;" onchange="this.form.submit()">
            <option value="default"  <?= $sort === 'default'  ? 'selected' : '' ?>>مرتب‌سازی</option>
            <option value="newest"   <?= $sort === 'newest'   ? 'selected' : '' ?>>جدیدترین</option>
            <option value="oldest"   <?= $sort === 'oldest'   ? 'selected' : '' ?>>قدیمی‌ترین</option>
            <option value="priority" <?= $sort === 'priority' ? 'selected' : '' ?>>اولویت بالا</option>
            <option value="due"      <?= $sort === 'due'      ? 'selected' : '' ?>>نزدیک‌ترین موعد</option>
        </select>
        <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-search"></i></button>
    </form>
</div>

<?php if ($selectedCategory): ?>
    <div class="alert alert-info d-flex justify-content-between align-items-center mb-3" style="border-radius:12px;">
        <span>
            <i class="bi bi-folder-fill me-1"></i>
            دسته: <strong><?= e($selectedCategory['name']) ?></strong>
        </span>
        <a href="?filter=all" class="btn btn-sm btn-outline-primary">
            <i class="bi bi-x-circle me-1"></i> حذف فیلتر
        </a>
    </div>
<?php endif; ?>

<!-- Bulk actions -->
<?php if (!empty($todos) && $filter !== 'trash'): ?>
    <form id="bulkTasksForm" method="POST" class="d-flex flex-wrap align-items-center gap-2 p-3 mb-3 border rounded-3 bg-light">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="bulk_tasks">
        <strong class="me-2">عملیات گروهی</strong>
        <label class="d-inline-flex align-items-center gap-1 small mb-0">
            <input type="checkbox" id="selectAllTasks" class="form-check-input mt-0"> انتخاب همه
        </label>
        <select name="bulk_action" id="bulkAction" class="form-select form-select-sm" style="width:auto;min-width:165px" required>
            <option value="">انتخاب عملیات...</option>
            <option value="delete">انتقال به سطل زباله</option>
            <option value="priority">تغییر اولویت</option>
            <option value="category">تغییر دسته‌بندی</option>
        </select>
        <select name="bulk_priority" id="bulkPriority" class="form-select form-select-sm" style="width:auto;display:none">
            <option value="">اولویت جدید...</option>
            <option value="high">بالا</option>
            <option value="medium">متوسط</option>
            <option value="low">پایین</option>
        </select>
        <select name="bulk_category" id="bulkCategory" class="form-select form-select-sm" style="width:auto;display:none">
            <option value="0">بدون دسته‌بندی</option>
            <?php foreach ($categories as $category): ?>
                <option value="<?= (int)$category['id'] ?>"><?= e($category['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-sm btn-primary">اجرا</button>
        <small class="text-muted">حداکثر ۱۰۰ کار در هر بار</small>
    </form>
<?php endif; ?>

<!-- Todo list -->
<?php if (empty($todos)): ?>

    <?php if ($filter === 'trash'): ?>
        <?= renderEmptyState('todos', 'سطل زباله خالی است', 'کارهای حذف‌شده اینجا نمایش داده می‌شن.', '', '', 'secondary') ?>
    <?php elseif ($filter === 'done'): ?>
        <?= renderEmptyState('todos', 'هنوز کاری انجام نشده', 'وقتی کاری رو تموم کنی، اینجا لیست می‌شه.', '', '', 'success') ?>
    <?php elseif ($filter === 'active'): ?>
        <?= renderEmptyState('todos', 'همه‌ی کارها انجام شده!', 'وقت استراحته 🎉', '', '', 'success') ?>
    <?php else: ?>
        <?= renderEmptyState('todos', 'هنوز کاری نداری', 'اولین کارت رو ایجاد کن تا شروع کنیم.', '', '', 'primary') ?>
        <div class="text-center" style="margin-top: -1rem; margin-bottom: 2rem;">
            <button class="empty-btn accent-primary" data-bs-toggle="modal" data-bs-target="#todoModal">
                <i class="bi bi-plus-lg"></i> کار جدید
            </button>
        </div>
    <?php endif; ?>

<?php else: ?>
    <?php foreach ($todos as $todo):
        $cat = $todo['category_id'] && isset($catMap[$todo['category_id']]) ? $catMap[$todo['category_id']] : null;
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
        $rLabel = repeatLabel($todo);
    ?>
        <div class="td-item priority-<?= e($todo['priority']) ?> <?= $todo['is_done'] ? 'is-done' : '' ?>">
            <?php if ($filter !== 'trash'): ?>
                <input type="checkbox" class="form-check-input td-bulk-checkbox" form="bulkTasksForm"
                       name="selected_ids[]" value="<?= (int)$todo['id'] ?>" aria-label="انتخاب <?= e($todo['title']) ?>">
            <?php endif; ?>
            <?php if ($filter !== 'trash'): ?>
                <form method="POST" class="d-inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="id" value="<?= (int)$todo['id'] ?>">
                    <button type="submit" class="td-check <?= $todo['is_done'] ? 'checked' : '' ?>" title="تغییر وضعیت">
                        <i class="bi bi-<?= $todo['is_done'] ? 'check-circle-fill' : 'circle' ?>"></i>
                    </button>
                </form>
            <?php endif; ?>

            <div class="td-item-body">
                <div class="td-item-title"><?= e($todo['title']) ?></div>
                <?php if ($todo['content']): ?>
                    <div class="td-item-desc"><?= e(todoTextSlice((string)$todo['content'], 150)) ?></div>
                <?php endif; ?>

                <div class="td-item-meta">
                    <span class="badge bg-<?= $prioColor ?>"><?= $prioLabel ?></span>
                    <?php if ($todo['due_at']): ?>
                        <span><i class="bi bi-calendar"></i> <?= formatDate($todo['due_at']) ?></span>
                    <?php endif; ?>
                    <?php if ($cat): ?>
                        <span class="badge" style="background:<?= e($cat['color']) ?>">
                            <i class="bi bi-folder"></i> <?= e($cat['name']) ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($rLabel): ?>
                        <span class="badge bg-info text-dark">
                            <i class="bi bi-arrow-repeat"></i> <?= e($rLabel) ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="td-item-actions">
                <?php if ($filter === 'trash'): ?>
                    <form method="POST" class="d-inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="restore">
                        <input type="hidden" name="id" value="<?= $todo['id'] ?>">
                        <button class="btn btn-sm btn-outline-success" title="بازیابی">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </button>
                    </form>
                    <form method="POST" class="d-inline" onsubmit="return confirm('حذف دائمی؟')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="permanent_delete">
                        <input type="hidden" name="id" value="<?= $todo['id'] ?>">
                        <button class="btn btn-sm btn-outline-danger" title="حذف دائمی">
                            <i class="bi bi-trash"></i>
                        </button>
                    </form>
                <?php else: ?>
                    <a href="?edit=<?= $todo['id'] ?>" class="btn btn-sm btn-outline-primary" title="ویرایش">
                        <i class="bi bi-pencil"></i>
                    </a>
                    <form method="POST" class="d-inline" onsubmit="return confirm('به سطل زباله منتقل شود؟')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= $todo['id'] ?>">
                        <button class="btn btn-sm btn-outline-danger" title="حذف">
                            <i class="bi bi-trash"></i>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php if ($filteredTaskCount > 0): ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 my-3">
        <small class="text-muted">
            نمایش <?= number_format($pageOffset + 1) ?> تا <?= number_format(min($pageOffset + count($todos), $filteredTaskCount)) ?>
            از <?= number_format($filteredTaskCount) ?> کار
        </small>
        <?php if ($totalPages > 1): ?>
            <nav aria-label="صفحه‌بندی کارها">
                <ul class="pagination pagination-sm mb-0">
                    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link" href="?<?= e(http_build_query($paginationParams + ['page' => max(1, $page - 1)])) ?>" aria-label="صفحه قبل">قبلی</a>
                    </li>
                    <li class="page-item disabled">
                        <span class="page-link"><?= number_format($page) ?> / <?= number_format($totalPages) ?></span>
                    </li>
                    <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                        <a class="page-link" href="?<?= e(http_build_query($paginationParams + ['page' => min($totalPages, $page + 1)])) ?>" aria-label="صفحه بعد">بعدی</a>
                    </li>
                </ul>
            </nav>
        <?php endif; ?>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Modal: Todo
═══════════════════════════════════════════════════════════ -->
<div class="modal fade" id="todoModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="todos.php">
                <?= csrfField() ?>
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="bi bi-<?= $edit_todo ? 'pencil' : 'plus-lg' ?> me-1"></i>
                        <?= $edit_todo ? 'ویرایش کار' : 'کار جدید' ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="action" value="<?= $edit_todo ? 'edit' : 'add' ?>">
                    <input type="hidden" name="id" value="<?= $edit_todo['id'] ?? 0 ?>">

                    <div class="mb-3">
                        <label class="form-label">عنوان *</label>
                        <input type="text" name="title" class="form-control form-control-lg" required
                               value="<?= e($edit_todo['title'] ?? '') ?>"
                               placeholder="مثلاً: تماس با علی" autofocus>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">توضیحات</label>
                        <textarea name="description" class="form-control" rows="2"
                                  placeholder="جزئیات بیشتر..."><?= e($edit_todo['content'] ?? '') ?></textarea>
                    </div>

                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label">اولویت</label>
                            <select name="priority" class="form-select">
                                <option value="high"   <?= ($edit_todo['priority'] ?? '') === 'high'   ? 'selected' : '' ?>>🔴 بالا</option>
                                <option value="medium" <?= ($edit_todo['priority'] ?? 'medium') === 'medium' ? 'selected' : '' ?>>🟡 متوسط</option>
                                <option value="low"    <?= ($edit_todo['priority'] ?? '') === 'low'    ? 'selected' : '' ?>>🟢 پایین</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label">دسته</label>
                            <select name="category_id" class="form-select">
                                <option value="">—</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= $cat['id'] ?>"
                                        <?= ($edit_todo['category_id'] ?? '') == $cat['id'] ? 'selected' : '' ?>>
                                        <?= e($cat['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label">تاریخ سررسید</label>
                            <input type="text" name="due_date" class="form-control jalali-datepicker"
                                   placeholder="1403/08/15" autocomplete="off"
                                   value="<?php
                                       if (!empty($edit_todo['due_at'])) {
                                           echo jdate('Y/m/d', strtotime($edit_todo['due_at']));
                                       }
                                   ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label">تکرار</label>
                            <select name="repeat_type" id="repeatType" class="form-select" onchange="updateRepeatUI()">
                                <option value="none">ندارد</option>
                                <option value="daily">هر روز</option>
                                <option value="weekly">هر هفته</option>
                                <option value="monthly">هر ماه</option>
                                <option value="yearly">هر سال</option>
                                <option value="custom">روزهای خاص هفته</option>
                            </select>
                        </div>
                    </div>

                    <!-- Repeat Options -->
                    <div id="repeatOptions" class="repeat-options" style="display:none;">
                        <div id="intervalGroup" class="mb-3">
                            <label class="form-label">هر</label>
                            <div class="input-group">
                                <input type="number" name="repeat_interval" id="repeatInterval"
                                       class="form-control" value="<?= (int)($edit_todo['repeat_interval'] ?? 1) ?>"
                                       min="1" max="99">
                                <span class="input-group-text" id="intervalUnit">روز</span>
                            </div>
                        </div>

                        <div id="weekdaysGroup" class="mb-3" style="display:none;">
                            <label class="form-label">روزهای هفته</label>
                            <div class="weekday-group">
                                <?php
                                $weekdays_labels = [
                                    6 => 'شنبه', 0 => 'یکشنبه', 1 => 'دوشنبه',
                                    2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنج‌شنبه', 5 => 'جمعه'
                                ];
                                $edit_weekdays = [];
                                if (!empty($edit_todo['repeat_weekdays'])) {
                                    $edit_weekdays = array_map('intval', explode(',', $edit_todo['repeat_weekdays']));
                                }
                                foreach ($weekdays_labels as $num => $label):
                                ?>
                                    <input type="checkbox" name="repeat_weekdays[]" value="<?= $num ?>"
                                           id="wd<?= $num ?>" class="weekday-checkbox"
                                           <?= in_array($num, $edit_weekdays, true) ? 'checked' : '' ?>>
                                    <label for="wd<?= $num ?>" class="weekday-label"><?= $label ?></label>
                                <?php endforeach; ?>
                            </div>
                            <small class="text-muted d-block mt-2">
                                حداقل یک روز را انتخاب کنید
                            </small>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">پایان تکرار</label>
                            <select name="repeat_end_type" id="repeatEndType" class="form-select" onchange="updateEndUI()">
                                <option value="never">هرگز</option>
                                <option value="after_count">بعد از تعداد مشخص</option>
                                <option value="on_date">در تاریخ مشخص</option>
                            </select>
                        </div>

                        <div id="endCountGroup" class="mb-0" style="display:none;">
                            <label class="form-label">تعداد کل تکرارها</label>
                            <input type="number" name="repeat_end_count" class="form-control"
                                   value="<?= (int)($edit_todo['repeat_end_count'] ?? 10) ?>"
                                   min="2" max="365">
                            <small class="text-muted">شامل همین کار فعلی</small>
                        </div>

                        <div id="endDateGroup" class="mb-0" style="display:none;">
                            <label class="form-label">تا تاریخ</label>
                            <input type="text" name="repeat_until" class="form-control jalali-datepicker"
                                   placeholder="1403/12/29" autocomplete="off"
                                   value="<?php
                                       if (!empty($edit_todo['repeat_until'])) {
                                           echo jdate('Y/m/d', strtotime($edit_todo['repeat_until']));
                                       }
                                   ?>">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeTodoModal()">انصراف</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check2"></i> ذخیره
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Modal: Categories
═══════════════════════════════════════════════════════════ -->
<div class="modal fade" id="catModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-tags me-1"></i> مدیریت دسته‌ها</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <?php if (empty($categories)): ?>
                    <p class="text-muted text-center py-3">هنوز دسته‌ای نساختی.</p>
                <?php else: ?>
                    <?php foreach ($categories as $cat):
                        $cnt = $categoryCounts[(int)$cat['id']] ?? 0;
                    ?>
                        <div class="td-cat-item">
                            <div class="td-cat-dot" style="background:<?= e($cat['color']) ?>"></div>
                            <a href="?filter=all&category=<?= (int)$cat['id'] ?>" class="td-cat-name text-decoration-none">
                                <?= e($cat['name']) ?>
                            </a>
                            <span class="td-cat-count"><?= $cnt ?></span>
                            <button type="button" class="btn btn-sm btn-outline-primary"
                                    data-bs-toggle="modal"
                                    data-bs-target="#editCat<?= (int)$cat['id'] ?>">
                                <i class="bi bi-pencil"></i>
                            </button>
                            <form method="POST" class="d-inline"
                                  onsubmit="return confirm('دسته حذف شود؟ کارهای مرتبط بدون دسته می‌شن.')">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete_category">
                                <input type="hidden" name="id" value="<?= (int)$cat['id'] ?>">
                                <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <hr>

                <h6 class="mb-3"><i class="bi bi-plus-lg me-1"></i> افزودن دسته</h6>
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="add_category">
                    <div class="row g-2">
                        <div class="col-7">
                            <input type="text" name="cat_name" class="form-control" placeholder="نام دسته" required>
                        </div>
                        <div class="col-3">
                            <input type="color" name="cat_color" class="form-control form-control-color w-100" value="#0d6efd">
                        </div>
                        <div class="col-2">
                            <button type="submit" class="btn btn-primary w-100">+</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- مودال‌های ویرایش دسته -->
<?php foreach ($categories as $cat): ?>
    <div class="modal fade" id="editCat<?= (int)$cat['id'] ?>" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <?= csrfField() ?>
                    <div class="modal-header">
                        <h5 class="modal-title">ویرایش دسته</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="edit_category">
                        <input type="hidden" name="id" value="<?= (int)$cat['id'] ?>">
                        <div class="mb-3">
                            <label class="form-label">نام</label>
                            <input type="text" name="cat_name" class="form-control" value="<?= e($cat['name']) ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">رنگ</label>
                            <input type="color" name="cat_color" class="form-control form-control-color" value="<?= e($cat['color']) ?>">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                        <button type="submit" class="btn btn-primary">ذخیره</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<!-- ═══════════════════════════════════════════════════════════
     Repeat UI JavaScript
═══════════════════════════════════════════════════════════ -->
<script>
function updateRepeatUI() {
    var type = document.getElementById('repeatType').value;
    var options = document.getElementById('repeatOptions');
    var intervalGroup = document.getElementById('intervalGroup');
    var weekdaysGroup = document.getElementById('weekdaysGroup');
    var intervalUnit = document.getElementById('intervalUnit');
    var intervalInput = document.getElementById('repeatInterval');

    if (type === 'none') {
        options.style.display = 'none';
        return;
    }

    options.style.display = 'block';

    if (type === 'custom') {
        intervalGroup.style.display = 'none';
        weekdaysGroup.style.display = 'block';
    } else {
        intervalGroup.style.display = 'block';
        weekdaysGroup.style.display = 'none';

        var units = { daily: 'روز', weekly: 'هفته', monthly: 'ماه', yearly: 'سال' };
        intervalUnit.textContent = units[type] || 'روز';

        if (!intervalInput.dataset.touched) {
            intervalInput.value = 1;
        }
    }
}

function updateEndUI() {
    var type = document.getElementById('repeatEndType').value;
    document.getElementById('endCountGroup').style.display = (type === 'after_count') ? 'block' : 'none';
    document.getElementById('endDateGroup').style.display = (type === 'on_date') ? 'block' : 'none';
}

function closeTodoModal() {
    var modalEl = document.getElementById('todoModal');
    var modal = bootstrap.Modal.getInstance(modalEl);
    if (modal) modal.hide();

    // پاک کردن ?edit از URL
    var url = new URL(window.location.href);
    if (url.searchParams.has('edit')) {
        url.searchParams.delete('edit');
        window.history.replaceState({}, '', url.toString());
    }
}

document.addEventListener('DOMContentLoaded', function() {
    var repeatType = document.getElementById('repeatType');
    var endType = document.getElementById('repeatEndType');

    <?php if ($edit_todo): ?>
    repeatType.value = <?= json_encode($edit_todo['repeat_type'] ?? 'none') ?>;
    endType.value = <?= json_encode($edit_todo['repeat_end_type'] ?? 'never') ?>;
    document.getElementById('repeatInterval').dataset.touched = '1';
    <?php endif; ?>

    updateRepeatUI();
    updateEndUI();

    var selectAll = document.getElementById('selectAllTasks');
    var bulkChecks = document.querySelectorAll('.td-bulk-checkbox');
    if (selectAll) {
        selectAll.addEventListener('change', function() {
            bulkChecks.forEach(function(check) { check.checked = selectAll.checked; });
        });
        bulkChecks.forEach(function(check) {
            check.addEventListener('change', function() {
                selectAll.checked = Array.from(bulkChecks).length > 0 && Array.from(bulkChecks).every(function(item) { return item.checked; });
            });
        });
    }

    var bulkAction = document.getElementById('bulkAction');
    var bulkPriority = document.getElementById('bulkPriority');
    var bulkCategory = document.getElementById('bulkCategory');
    if (bulkAction) {
        bulkAction.addEventListener('change', function() {
            bulkPriority.style.display = bulkAction.value === 'priority' ? '' : 'none';
            bulkCategory.style.display = bulkAction.value === 'category' ? '' : 'none';
        });
    }
    var bulkForm = document.getElementById('bulkTasksForm');
    if (bulkForm) {
        bulkForm.addEventListener('submit', function(event) {
            var selected = document.querySelectorAll('.td-bulk-checkbox:checked').length;
            if (!selected) { event.preventDefault(); alert('ابتدا حداقل یک کار را انتخاب کنید.'); return; }
            if (bulkAction.value === 'delete' && !confirm('کارهای انتخاب‌شده به سطل زباله منتقل شوند؟')) event.preventDefault();
            if (bulkAction.value === 'priority' && !bulkPriority.value) { event.preventDefault(); alert('اولویت جدید را انتخاب کنید.'); }
        });
    }
});
</script>

<?php if ($edit_todo): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    new bootstrap.Modal(document.getElementById('todoModal')).show();
});
</script>
<?php endif; ?>

<?php if (!empty($_SESSION['reopen_modal'])): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    var modalId = <?= json_encode($_SESSION['reopen_modal']) ?>;
    var modalEl = document.getElementById(modalId);
    if (modalEl && typeof bootstrap !== 'undefined') {
        new bootstrap.Modal(modalEl).show();
    }
});
</script>
<?php unset($_SESSION['reopen_modal']); ?>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
