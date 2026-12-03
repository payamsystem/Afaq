<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();
requireModule('backup');

$current_page = 'backup';
$page_title = 'پشتیبان‌گیری';
$uid = (int) currentUserId();
$message = '';
$error = '';

/** UTF-8 safe truncation without requiring mbstring. */
function backupLimitText($value, int $max): string
{
    $value = (string)($value ?? '');
    if (function_exists('mb_substr')) return mb_substr($value, 0, $max, 'UTF-8');
    if (preg_match_all('/./us', $value, $matches)) return implode('', array_slice($matches[0], 0, $max));
    return substr($value, 0, $max);
}

/** Accept the original FCS format, the previous segmented format, and the current canonical format. */
function backupDetectFormat(array $data): ?string
{
    if (isset($data['format']) && $data['format'] !== 'FCS_BACKUP') return null;

    if (isset($data['items']) && is_array($data['items']) && isset($data['item_logs']) && is_array($data['item_logs'])) {
        foreach (['items', 'item_logs', 'categories', 'contacts'] as $key) {
            if (!isset($data[$key]) || !is_array($data[$key])) return null;
            foreach ($data[$key] as $row) if (!is_array($row)) return null;
        }
        return 'legacy';
    }

    $required = ['todos', 'notes', 'contacts', 'reminders', 'events', 'habits', 'habit_logs', 'categories'];
    foreach ($required as $key) {
        if (!isset($data[$key]) || !is_array($data[$key])) return null;
        foreach ($data[$key] as $row) if (!is_array($row)) return null;
    }
    return 'segmented';
}

/** Convert the previous segmented backup into the common items representation. */
function backupNormalizeSegmented(array $data): array
{
    $items = [];
    foreach ($data['todos'] as $row) {
        $row['item_type'] = 'task';
        $row['remind_at'] = null;
        $row['due_at'] = $row['due_at'] ?? $row['due_date'] ?? null;
        $row['content'] = $row['content'] ?? $row['description'] ?? null;
        $items[] = $row;
    }
    foreach ($data['reminders'] as $row) {
        $row['item_type'] = 'task';
        $row['remind_at'] = $row['remind_at'] ?? date('Y-m-d H:i:s');
        $row['content'] = $row['content'] ?? $row['description'] ?? null;
        $items[] = $row;
    }
    foreach ($data['notes'] as $row) {
        $row['item_type'] = 'note';
        $items[] = $row;
    }
    foreach ($data['events'] as $row) {
        $row['item_type'] = 'event';
        $date = $row['event_date'] ?? date('Y-m-d');
        $row['start_at'] = $row['start_at'] ?? ($date . ' ' . ($row['start_time'] ?? '00:00:00'));
        $row['end_at'] = $row['end_at'] ?? (!empty($row['end_time']) ? $date . ' ' . $row['end_time'] : null);
        $row['content'] = $row['content'] ?? $row['description'] ?? null;
        $items[] = $row;
    }
    foreach ($data['habits'] as $row) {
        $row['item_type'] = 'habit';
        $row['content'] = $row['content'] ?? $row['description'] ?? null;
        $items[] = $row;
    }
    return ['items' => $items, 'item_logs' => $data['habit_logs'], 'categories' => $data['categories'], 'contacts' => $data['contacts']];
}

// خروجی پشتیبان؛ اطلاعات تمام آیتم‌ها و لاگ‌ها، از جمله موارد حذف‌شده، حفظ می‌شود.
if (isset($_GET['download']) && $_GET['download'] === 'json') {
    try {
        $stmt = $pdo->prepare('SELECT * FROM items WHERE user_id = ? ORDER BY id');
        $stmt->execute([$uid]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $itemIds = array_values(array_filter(array_map(static fn($row) => (int)$row['id'], $items)));
        $itemLogs = [];
        if ($itemIds) {
            foreach (array_chunk($itemIds, 500) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare("SELECT il.* FROM item_logs il INNER JOIN items i ON i.id = il.item_id WHERE i.user_id = ? AND il.item_id IN ($marks) ORDER BY il.item_id, il.log_date");
                $stmt->execute(array_merge([$uid], $chunk));
                $itemLogs = array_merge($itemLogs, $stmt->fetchAll(PDO::FETCH_ASSOC));
            }
        }

        $stmt = $pdo->prepare('SELECT * FROM categories WHERE user_id = ? ORDER BY id');
        $stmt->execute([$uid]);
        $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare('SELECT * FROM contacts WHERE user_id = ? ORDER BY id');
        $stmt->execute([$uid]);
        $contacts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $payload = [
            'format' => 'FCS_BACKUP',
            'version' => 3,
            'exported_at' => date('Y-m-d H:i:s'),
            'site' => function_exists('siteName') ? siteName() : '',
            'items' => $items,
            'item_logs' => $itemLogs,
            'categories' => $categories,
            'contacts' => $contacts,
            'notice' => 'فایل‌های فیزیکی پیوست‌ها جداگانه باید پشتیبان‌گیری شوند.'
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) throw new RuntimeException('JSON encoding failed.');
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="fcs-backup-' . date('Y-m-d') . '.json"');
        header('Content-Length: ' . strlen($json));
        echo $json;
        exit;
    } catch (Throwable $ex) {
        error_log('FCS backup export failed: ' . $ex->getMessage());
        http_response_code(500);
        exit('تهیه فایل پشتیبان با خطا مواجه شد.');
    }
}

// بازیابی
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'restore') {
    if (!verifyCsrf()) {
        $error = 'درخواست نامعتبر است.';
    } elseif (!isset($_FILES['backup_file']) || !is_array($_FILES['backup_file'])) {
        $error = 'فایل پشتیبان را انتخاب کنید.';
    } elseif ((int)($_FILES['backup_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $error = 'آپلود فایل کامل نشد. دوباره تلاش کنید.';
    } elseif (empty($_FILES['backup_file']['tmp_name']) || !is_uploaded_file($_FILES['backup_file']['tmp_name'])) {
        $error = 'فایل آپلودشده معتبر نیست.';
    } elseif ((int)($_FILES['backup_file']['size'] ?? 0) <= 0 || (int)$_FILES['backup_file']['size'] > 10 * 1024 * 1024) {
        $error = 'حجم فایل باید بیشتر از صفر و حداکثر ۱۰ مگابایت باشد.';
    } else {
        $raw = @file_get_contents($_FILES['backup_file']['tmp_name']);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $format = (is_array($decoded) && json_last_error() === JSON_ERROR_NONE) ? backupDetectFormat($decoded) : null;
        $version = is_array($decoded) ? ($decoded['version'] ?? null) : null;
        if ($format === null || ($version !== null && (!is_numeric($version) || (float)$version < 1 || (float)$version > 3))) {
            $error = 'فایل JSON معتبر نیست یا ساختار آن پشتیبانی نمی‌شود؛ هیچ اطلاعاتی تغییر نکرد.';
        } else {
            $normalized = $format === 'segmented' ? backupNormalizeSegmented($decoded) : $decoded;
            $validTypes = ['task', 'note', 'event', 'habit'];
            foreach ($normalized['items'] as $row) {
                if (!isset($row['item_type']) || !in_array($row['item_type'], $validTypes, true) || !is_array($row)) {
                    $error = 'یکی از آیتم‌های فایل ساختار یا نوع نامعتبر دارد؛ هیچ اطلاعاتی تغییر نکرد.';
                    break;
                }
            }

            if ($error === '') {
                try {
                    $pdo->beginTransaction();

                    // نگاشت دسته‌ها و آیتم‌های قدیمی به شناسه‌های جدید همین کاربر
                    if (!empty($_POST['clear_existing'])) {
                        $pdo->prepare('DELETE FROM item_logs WHERE item_id IN (SELECT id FROM items WHERE user_id = ?)')->execute([$uid]);
                        $pdo->prepare('DELETE FROM items WHERE user_id = ?')->execute([$uid]);
                        $pdo->prepare('DELETE FROM contacts WHERE user_id = ?')->execute([$uid]);
                        $pdo->prepare('DELETE FROM categories WHERE user_id = ?')->execute([$uid]);
                    }

                    $categoryMap = [];
                    $insertCategory = $pdo->prepare('INSERT INTO categories (user_id, name, color) VALUES (?, ?, ?)');
                    foreach ($normalized['categories'] as $category) {
                        $name = trim((string)($category['name'] ?? 'بدون نام'));
                        if ($name === '') $name = 'بدون نام';
                        $insertCategory->execute([$uid, backupLimitText($name, 100), $category['color'] ?? '#0d6efd']);
                        if (isset($category['id'])) $categoryMap[(int)$category['id']] = (int)$pdo->lastInsertId();
                    }

                    $insertContact = $pdo->prepare('INSERT INTO contacts (user_id, name, phone, email, notes, created_at) VALUES (?, ?, ?, ?, ?, COALESCE(?, NOW()))');
                    foreach ($normalized['contacts'] as $contact) {
                        $name = trim((string)($contact['name'] ?? ''));
                        if ($name === '') continue;
                        $insertContact->execute([
                            $uid,
                            backupLimitText($name, 100),
                            isset($contact['phone']) ? backupLimitText($contact['phone'], 30) : null,
                            isset($contact['email']) ? backupLimitText($contact['email'], 100) : null,
                            $contact['notes'] ?? null,
                            $contact['created_at'] ?? null
                        ]);
                    }

                    $insertItem = $pdo->prepare('INSERT INTO items (
                        user_id, item_type, title, content, start_at, end_at, due_at, remind_at,
                        is_all_day, is_done, priority, repeat_type, repeat_interval, repeat_until,
                        target_days, color, category_id, tags, attachment, is_pinned,
                        legacy_source, legacy_id, deleted_at, repeat_end_type, repeat_end_count, repeat_count
                    ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');

                    $itemMap = [];
                    foreach ($normalized['items'] as $item) {
                        $oldCategoryId = (int)($item['category_id'] ?? 0);
                        $newCategoryId = $oldCategoryId > 0 ? ($categoryMap[$oldCategoryId] ?? null) : null;
                        $itemType = (string)$item['item_type'];
                        $remindAt = $item['remind_at'] ?? null;
                        if ($format === 'segmented' && $itemType === 'task' && $remindAt === null && !empty($item['_is_reminder'])) {
                            $remindAt = date('Y-m-d H:i:s');
                        }
                        $insertItem->execute([
                            $uid,
                            $itemType,
                            backupLimitText($item['title'] ?? '', 255),
                            $item['content'] ?? $item['description'] ?? null,
                            $item['start_at'] ?? null,
                            $item['end_at'] ?? null,
                            $item['due_at'] ?? $item['due_date'] ?? null,
                            $remindAt,
                            (int)($item['is_all_day'] ?? 0),
                            (int)($item['is_done'] ?? 0),
                            in_array(($item['priority'] ?? 'medium'), ['low','medium','high','urgent'], true) ? $item['priority'] : 'medium',
                            $item['repeat_type'] ?? 'none',
                            max(1, (int)($item['repeat_interval'] ?? 1)),
                            $item['repeat_until'] ?? $item['repeat_end_date'] ?? null,
                            isset($item['target_days']) ? (int)$item['target_days'] : null,
                            $item['color'] ?? '#0d6efd',
                            $newCategoryId,
                            $item['tags'] ?? null,
                            $item['attachment'] ?? null,
                            (int)($item['is_pinned'] ?? 0),
                            $item['legacy_source'] ?? null,
                            isset($item['legacy_id']) ? (int)$item['legacy_id'] : null,
                            $item['deleted_at'] ?? null,
                            $item['repeat_end_type'] ?? 'never',
                            isset($item['repeat_end_count']) ? (int)$item['repeat_end_count'] : null,
                            (int)($item['repeat_count'] ?? 0)
                        ]);
                        if (isset($item['id'])) $itemMap[(int)$item['id']] = (int)$pdo->lastInsertId();
                    }

                    $insertLog = $pdo->prepare('INSERT IGNORE INTO item_logs (item_id, log_date) VALUES (?, ?)');
                    foreach ($normalized['item_logs'] as $log) {
                        $oldId = (int)($log['item_id'] ?? $log['habit_id'] ?? 0);
                        $logDate = $log['log_date'] ?? null;
                        if ($oldId > 0 && isset($itemMap[$oldId]) && is_string($logDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $logDate)) {
                            $insertLog->execute([$itemMap[$oldId], $logDate]);
                        }
                    }

                    $pdo->commit();
                    $message = 'بازیابی با موفقیت انجام شد. ساختار فایل: ' . ($format === 'legacy' ? 'قدیمی' : 'جدید') . '؛ فایل‌های پیوست فیزیکی جداگانه منتقل می‌شوند.';
                } catch (Throwable $ex) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('FCS backup restore failed: ' . $ex->getMessage());
                    $error = 'بازیابی انجام نشد؛ تراکنش برگشت داده شد. فایل با ساختار دیتابیس سازگار نیست.';
                }
            }
        }
    }
}

// آمار صفحه
$stmt = $pdo->prepare('SELECT COUNT(*) FROM items WHERE user_id = ?');
$stmt->execute([$uid]);
$countItems = (int)$stmt->fetchColumn();
$stmt = $pdo->prepare('SELECT COUNT(*) FROM items WHERE user_id = ? AND attachment IS NOT NULL AND attachment <> ?');
$stmt->execute([$uid, '']);
$countAttachments = (int)$stmt->fetchColumn();
$stmt = $pdo->prepare('SELECT COUNT(*) FROM contacts WHERE user_id = ?');
$stmt->execute([$uid]);
$countContacts = (int)$stmt->fetchColumn();
$stmt = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE user_id = ?');
$stmt->execute([$uid]);
$countCategories = (int)$stmt->fetchColumn();
$stmt = $pdo->prepare('SELECT COUNT(*) FROM item_logs il INNER JOIN items i ON i.id = il.item_id WHERE i.user_id = ?');
$stmt->execute([$uid]);
$countLogs = (int)$stmt->fetchColumn();
$totalRows = $countItems + $countContacts + $countCategories + $countLogs;
$estimatedSize = $totalRows * 200;

require_once __DIR__ . '/includes/header.php';
?>

<div class="bk-header">
    <h4><i class="bi bi-shield-check me-2"></i> پشتیبان‌گیری</h4>
    <p>از داده‌هایت نسخه‌ی پشتیبان بگیر — ایمن و قابل بازیابی</p>
</div>

<?php if ($message): ?>
    <div class="alert alert-success alert-dismissible fade show"><i class="bi bi-check-circle-fill me-2"></i><?= e($message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($error) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>

<div class="row g-2 mb-4">
    <div class="col-6 col-md-3"><div class="bk-stat"><div class="card h-100"><div class="card-body text-center py-3"><div class="stat-icon primary mx-auto"><i class="bi bi-collection"></i></div><div class="stat-number text-primary"><?= number_format($countItems) ?></div><small class="text-muted">آیتم‌ها</small></div></div></div></div>
    <div class="col-6 col-md-3"><div class="bk-stat"><div class="card h-100"><div class="card-body text-center py-3"><div class="stat-icon success mx-auto"><i class="bi bi-people"></i></div><div class="stat-number text-success"><?= number_format($countContacts) ?></div><small class="text-muted">مخاطبین</small></div></div></div></div>
    <div class="col-6 col-md-3"><div class="bk-stat"><div class="card h-100"><div class="card-body text-center py-3"><div class="stat-icon info mx-auto"><i class="bi bi-paperclip"></i></div><div class="stat-number text-info"><?= number_format($countAttachments) ?></div><small class="text-muted">پیوست‌ها</small></div></div></div></div>
    <div class="col-6 col-md-3"><div class="bk-stat"><div class="card h-100"><div class="card-body text-center py-3"><div class="stat-icon warning mx-auto"><i class="bi bi-hdd"></i></div><div class="stat-number text-warning"><?= $estimatedSize < 1048576 ? round($estimatedSize / 1024) . 'KB' : round($estimatedSize / 1048576, 1) . 'MB' ?></div><small class="text-muted">حجم تقریبی</small></div></div></div></div>
</div>

<div class="row g-4 mb-4">
    <div class="col-lg-6"><div class="bk-action-card bk-export-card"><div class="card-body">
        <div class="bk-action-icon"><i class="bi bi-download"></i></div><h5 class="bk-action-title">دانلود پشتیبان</h5>
        <p class="bk-action-desc">تمام آیتم‌ها، تاریخچه عادت‌ها، دسته‌ها و مخاطبین در یک فایل JSON ذخیره می‌شوند.</p>
        <div class="bk-summary">
            <div class="bk-summary-row"><span><i class="bi bi-check2-square"></i> آیتم‌ها</span><strong><?= number_format($countItems) ?></strong></div>
            <div class="bk-summary-row"><span><i class="bi bi-people"></i> مخاطبین</span><strong><?= number_format($countContacts) ?></strong></div>
            <div class="bk-summary-row"><span><i class="bi bi-folder"></i> دسته‌ها</span><strong><?= number_format($countCategories) ?></strong></div>
            <div class="bk-summary-row"><span><i class="bi bi-calendar-check"></i> تمام لاگ‌ها</span><strong><?= number_format($countLogs) ?></strong></div>
        </div>
        <a href="?download=json" class="bk-action-btn"><i class="bi bi-cloud-arrow-down"></i> دانلود فایل (JSON)</a>
    </div></div></div>

    <div class="col-lg-6"><div class="bk-action-card bk-import-card"><div class="card-body">
        <div class="bk-action-icon"><i class="bi bi-upload"></i></div><h5 class="bk-action-title">بازیابی از فایل</h5>
        <p class="bk-action-desc">فایل‌های پشتیبان قدیمی و جدید FCS پشتیبانی می‌شوند.</p>
        <form method="POST" enctype="multipart/form-data" id="restoreForm">
            <?= csrfField() ?><input type="hidden" name="action" value="restore">
            <div class="bk-upload-zone" id="uploadZone" onclick="document.getElementById('backupFile').click();">
                <i class="bi bi-cloud-arrow-up icon"></i><div class="text" id="uploadText">کلیک کن یا فایل رو اینجا بکش</div><div class="file-name" id="fileName"></div>
                <input type="file" name="backup_file" id="backupFile" accept=".json,application/json" required>
            </div>
            <label class="bk-checkbox"><input type="checkbox" name="clear_existing" value="1" id="clearExisting"><span><span class="warning-text">⚠️</span> پاک کردن داده‌های فعلی قبل از بازیابی</span></label>
            <button type="submit" class="bk-action-btn" onclick="return confirm('آیا از بازیابی مطمئن هستید؟ پیش از ادامه، از اطلاعات فعلی پشتیبان بگیرید.')"><i class="bi bi-cloud-arrow-up"></i> بازیابی داده‌ها</button>
        </form>
    </div></div></div>
</div>

<div class="row g-4">
    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><i class="bi bi-lightbulb text-warning me-1"></i> نکات مهم</div><div class="card-body">
        <div class="bk-tip"><div class="bk-tip-icon primary"><i class="bi bi-shield-lock"></i></div><div><div class="bk-tip-title">حریم خصوصی</div><div class="bk-tip-desc">فایل پشتیبان شامل اطلاعات حساب شماست؛ آن را در محل امن نگهداری کنید.</div></div></div>
        <div class="bk-tip"><div class="bk-tip-icon warning"><i class="bi bi-paperclip"></i></div><div><div class="bk-tip-title">فایل‌های پیوست</div><div class="bk-tip-desc">JSON مسیر پیوست‌ها را نگه می‌دارد، اما خود فایل‌ها در پوشه uploads هستند و باید جداگانه پشتیبان گرفته شوند.</div></div></div>
        <div class="bk-tip"><div class="bk-tip-icon success"><i class="bi bi-calendar-week"></i></div><div><div class="bk-tip-title">پشتیبان منظم</div><div class="bk-tip-desc">توصیه می‌شود هفته‌ای یک‌بار پشتیبان بگیرید.</div></div></div>
    </div></div></div>
    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><i class="bi bi-exclamation-triangle text-danger me-1"></i> هشدارهای بازیابی</div><div class="card-body">
        <div class="bk-tip"><div class="bk-tip-icon danger"><i class="bi bi-trash"></i></div><div><div class="bk-tip-title">پاک کردن اطلاعات فعلی</div><div class="bk-tip-desc">با فعال‌کردن این گزینه، رکوردهای فعلی حساب حذف و سپس اطلاعات فایل وارد می‌شوند.</div></div></div>
        <div class="bk-tip"><div class="bk-tip-icon warning"><i class="bi bi-file-earmark-code"></i></div><div><div class="bk-tip-title">سازگاری نسخه‌ها</div><div class="bk-tip-desc">فرمت قدیمی شامل items و item_logs و فرمت‌های جدیدتر FCS قابل بازیابی هستند.</div></div></div>
        <div class="bk-tip"><div class="bk-tip-icon primary"><i class="bi bi-clock-history"></i></div><div><div class="bk-tip-title">محدودیت فایل</div><div class="bk-tip-desc">حداکثر حجم فایل JSON برای بازیابی ۱۰ مگابایت است.</div></div></div>
    </div></div></div>
</div>

<script>
(function () {
    const input = document.getElementById('backupFile');
    const zone = document.getElementById('uploadZone');
    const name = document.getElementById('fileName');
    if (!input || !zone || !name) return;
    input.addEventListener('change', function () { name.textContent = this.files && this.files[0] ? this.files[0].name : ''; });
    ['dragenter', 'dragover'].forEach(function (eventName) {
        zone.addEventListener(eventName, function (event) { event.preventDefault(); zone.classList.add('dragover'); });
    });
    ['dragleave', 'drop'].forEach(function (eventName) {
        zone.addEventListener(eventName, function (event) { event.preventDefault(); zone.classList.remove('dragover'); });
    });
    zone.addEventListener('drop', function (event) {
        if (event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files.length) {
            input.files = event.dataTransfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }
    });
    document.getElementById('restoreForm')?.addEventListener('submit', function (event) {
        const file = input.files && input.files[0];
        if (!file) { event.preventDefault(); alert('ابتدا فایل پشتیبان را انتخاب کنید.'); return; }
        if (file.size > 10 * 1024 * 1024) { event.preventDefault(); alert('حداکثر حجم فایل ۱۰ مگابایت است.'); }
    });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
