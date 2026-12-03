<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();
requireModule('notes');

$current_page = 'notes';
$page_title = 'یادداشت‌ها';
$uid = (int) currentUserId();

if (!isset($pdo) || !$pdo instanceof PDO) {
    throw new RuntimeException('اتصال پایگاه داده در دسترس نیست.');
}

function noteRedirect(array $params = []): never
{
    $url = 'notes.php';
    if ($params) {
        $url .= '?' . http_build_query($params);
    }
    header('Location: ' . $url);
    exit;
}

function noteText(mixed $value, int $max = 20000): string
{
    if (!is_string($value)) {
        return '';
    }
    $value = trim($value);
    return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
}

function noteValidDate(mixed $value): ?string
{
    if (!is_string($value) || trim($value) === '') {
        return null;
    }
    $value = trim($value);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        return null;
    }
    return $date->format('Y-m-d 00:00:00');
}

function noteAttachmentIcon(string $filename): array
{
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    return match ($ext) {
        'pdf' => ['bi-file-earmark-pdf', 'danger', 'PDF'],
        'doc', 'docx' => ['bi-file-earmark-word', 'primary', 'Word'],
        'xls', 'xlsx' => ['bi-file-earmark-excel', 'success', 'Excel'],
        'jpg', 'jpeg', 'png', 'gif', 'webp' => ['bi-file-earmark-image', 'info', 'تصویر'],
        'zip' => ['bi-file-earmark-zip', 'warning', 'ZIP'],
        'txt' => ['bi-file-earmark-text', 'secondary', 'متن'],
        default => ['bi-file-earmark', 'secondary', 'فایل'],
    };
}

function noteUpload(): ?string
{
    if (!isset($_FILES['attachment']) || !is_array($_FILES['attachment'])) {
        return null;
    }
    $file = $_FILES['attachment'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('آپلود فایل با خطا روبه‌رو شد.');
    }
    if (!is_uploaded_file($file['tmp_name'] ?? '')) {
        throw new RuntimeException('فایل ارسالی معتبر نیست.');
    }
    $maxSize = defined('MAX_FILE_SIZE') ? (int) MAX_FILE_SIZE : 5 * 1024 * 1024;
    if ((int) ($file['size'] ?? 0) > $maxSize) {
        throw new RuntimeException('حجم فایل بیشتر از حد مجاز است.');
    }
    $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'zip'];
    if (!in_array($ext, $allowed, true)) {
        throw new RuntimeException('نوع فایل مجاز نیست.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $allowedMimes = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp',
        'application/pdf', 'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'text/plain', 'application/zip', 'application/x-zip-compressed',
    ];
    if (!in_array($mime, $allowedMimes, true)) {
        throw new RuntimeException('محتوای فایل با پسوند آن مطابقت ندارد.');
    }
    if (!defined('UPLOAD_DIR')) {
        throw new RuntimeException('مسیر آپلود فایل تعریف نشده است.');
    }
    $directory = rtrim((string) UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت پوشه آپلود امکان‌پذیر نیست.');
    }
    $newName = 'note_' . bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $directory . $newName)) {
        throw new RuntimeException('ذخیره فایل ناموفق بود.');
    }
    @chmod($directory . $newName, 0644);
    return $newName;
}

function noteDeleteAttachment(?string $filename): void
{
    if (!$filename || !defined('UPLOAD_DIR')) {
        return;
    }
    $filename = basename($filename);
    $path = rtrim((string) UPLOAD_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
    if (is_file($path)) {
        @unlink($path);
    }
}

function noteOwnedCategory(PDO $pdo, int $categoryId, int $uid): ?int
{
    if ($categoryId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT id FROM categories WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$categoryId, $uid]);
    $id = $stmt->fetchColumn();
    if (!$id) {
        throw new RuntimeException('دسته‌بندی انتخاب‌شده معتبر نیست.');
    }
    return (int) $id;
}

function noteFlash(string $type, string $message): void
{
    $_SESSION[$type === 'error' ? 'flash_error' : 'flash_message'] = $message;
}

// POST/Redirect/GET: removes stale ?edit=... after every successful or failed action.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $action = noteText($_POST['action'], 40);
    $redirectParams = [];
    $postedFilter = noteText($_POST['return_filter'] ?? 'active', 20);
    if (in_array($postedFilter, ['active', 'all', 'pinned', 'trash'], true)) {
        $redirectParams['filter'] = $postedFilter;
    }
    $postedSearch = noteText($_POST['return_q'] ?? '', 200);
    if ($postedSearch !== '') {
        $redirectParams['q'] = $postedSearch;
    }
    $postedCategory = filter_var($_POST['return_category'] ?? null, FILTER_VALIDATE_INT);
    if ($postedCategory && $postedCategory > 0) {
        $redirectParams['category'] = $postedCategory;
    }

    $newAttachment = null;
    $attachmentToDelete = null;

    try {
        if ($action === 'add' || $action === 'edit') {
            $title = noteText($_POST['title'] ?? '', 255);
            $content = noteText($_POST['content'] ?? '', 20000);
            $tags = noteText($_POST['tags'] ?? '', 1000);
            $isPinned = isset($_POST['is_pinned']) ? 1 : 0;
            $priority = noteText($_POST['priority'] ?? 'medium', 20);
            if (!in_array($priority, ['low', 'medium', 'high'], true)) {
                $priority = 'medium';
            }
            $categoryId = noteOwnedCategory($pdo, (int) ($_POST['category_id'] ?? 0), $uid);
            $dueAtRaw = noteText($_POST['due_date'] ?? '', 20);
            $dueAt = noteValidDate($dueAtRaw);

            if ($title === '') {
                throw new RuntimeException('عنوان یادداشت الزامی است.');
            }
            if ($dueAtRaw !== '' && $dueAt === null) {
                throw new RuntimeException('تاریخ یادداشت معتبر نیست.');
            }

            $newAttachment = noteUpload();
            $pdo->beginTransaction();
            if ($action === 'add') {
                $stmt = $pdo->prepare("INSERT INTO items
                    (user_id, item_type, title, content, tags, is_pinned, attachment, category_id, priority, due_at)
                    VALUES (?, 'note', ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$uid, $title, $content, $tags, $isPinned, $newAttachment, $categoryId, $priority, $dueAt]);
                $pdo->commit();
                noteFlash('message', 'یادداشت با موفقیت ثبت شد.');
            } else {
                $id = (int) ($_POST['id'] ?? 0);
                if ($id <= 0) throw new RuntimeException('شناسه یادداشت معتبر نیست.');
                $stmt = $pdo->prepare("SELECT attachment FROM items
                    WHERE id = ? AND user_id = ? AND item_type = 'note' AND deleted_at IS NULL LIMIT 1 FOR UPDATE");
                $stmt->execute([$id, $uid]);
                $oldAttachment = $stmt->fetchColumn();
                if ($oldAttachment === false) {
                    throw new RuntimeException('یادداشت برای ویرایش پیدا نشد.');
                }
                if ($newAttachment !== null) {
                    $stmt = $pdo->prepare("UPDATE items SET title=?, content=?, tags=?, is_pinned=?, attachment=?,
                        category_id=?, priority=?, due_at=?
                        WHERE id=? AND user_id=? AND item_type='note' AND deleted_at IS NULL");
                    $stmt->execute([$title, $content, $tags, $isPinned, $newAttachment, $categoryId, $priority, $dueAt, $id, $uid]);
                    if ($oldAttachment && $oldAttachment !== $newAttachment) {
                        $attachmentToDelete = (string) $oldAttachment;
                    }
                } else {
                    $stmt = $pdo->prepare("UPDATE items SET title=?, content=?, tags=?, is_pinned=?,
                        category_id=?, priority=?, due_at=?
                        WHERE id=? AND user_id=? AND item_type='note' AND deleted_at IS NULL");
                    $stmt->execute([$title, $content, $tags, $isPinned, $categoryId, $priority, $dueAt, $id, $uid]);
                }
                $pdo->commit();
                if ($attachmentToDelete !== null) noteDeleteAttachment($attachmentToDelete);
                noteFlash('message', 'یادداشت ویرایش شد.');
            }
        } elseif ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('شناسه یادداشت معتبر نیست.');
            $stmt = $pdo->prepare("UPDATE items SET deleted_at = NOW()
                WHERE id = ? AND user_id = ? AND item_type = 'note' AND deleted_at IS NULL");
            $stmt->execute([$id, $uid]);
            noteFlash('message', $stmt->rowCount() ? 'یادداشت به سطل زباله منتقل شد.' : 'یادداشت پیدا نشد.');
        } elseif ($action === 'restore') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('شناسه یادداشت معتبر نیست.');
            $stmt = $pdo->prepare("UPDATE items SET deleted_at = NULL
                WHERE id = ? AND user_id = ? AND item_type = 'note' AND deleted_at IS NOT NULL");
            $stmt->execute([$id, $uid]);
            noteFlash('message', $stmt->rowCount() ? 'یادداشت بازیابی شد.' : 'یادداشت قابل بازیابی پیدا نشد.');
        } elseif ($action === 'permanent_delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('شناسه یادداشت معتبر نیست.');
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT attachment FROM items
                WHERE id = ? AND user_id = ? AND item_type = 'note' AND deleted_at IS NOT NULL FOR UPDATE");
            $stmt->execute([$id, $uid]);
            $attachment = $stmt->fetchColumn();
            if ($attachment === false) {
                throw new RuntimeException('یادداشت حذف‌شده پیدا نشد.');
            }
            $stmt = $pdo->prepare("DELETE FROM items
                WHERE id = ? AND user_id = ? AND item_type = 'note' AND deleted_at IS NOT NULL");
            $stmt->execute([$id, $uid]);
            $pdo->commit();
            noteDeleteAttachment($attachment ? (string) $attachment : null);
            noteFlash('message', 'یادداشت برای همیشه حذف شد.');
        } elseif ($action === 'toggle_pin') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) throw new RuntimeException('شناسه یادداشت معتبر نیست.');
            $stmt = $pdo->prepare("UPDATE items SET is_pinned = IF(is_pinned = 1, 0, 1)
                WHERE id = ? AND user_id = ? AND item_type = 'note' AND deleted_at IS NULL");
            $stmt->execute([$id, $uid]);
            noteFlash('message', 'وضعیت سنجاق یادداشت تغییر کرد.');
        } elseif ($action === 'category_add' || $action === 'category_edit') {
            $name = noteText($_POST['category_name'] ?? '', 100);
            $color = noteText($_POST['category_color'] ?? '#64748b', 7);
            if ($name === '') throw new RuntimeException('نام دسته‌بندی را وارد کن.');
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#64748b';

            $categoryIdForCheck = (int) ($_POST['category_id'] ?? 0);
            $stmt = $pdo->prepare('SELECT id FROM categories WHERE user_id = ? AND LOWER(name) = LOWER(?) AND id <> ? LIMIT 1');
            $stmt->execute([$uid, $name, $categoryIdForCheck]);
            if ($stmt->fetchColumn()) throw new RuntimeException('این نام دسته‌بندی قبلاً ثبت شده است.');

            if ($action === 'category_add') {
                $stmt = $pdo->prepare('INSERT INTO categories (user_id, name, color) VALUES (?, ?, ?)');
                $stmt->execute([$uid, $name, $color]);
                noteFlash('message', 'دسته‌بندی اضافه شد.');
            } else {
                if ($categoryIdForCheck <= 0) throw new RuntimeException('شناسه دسته‌بندی معتبر نیست.');
                $check = $pdo->prepare('SELECT id FROM categories WHERE id = ? AND user_id = ? LIMIT 1');
                $check->execute([$categoryIdForCheck, $uid]);
                if (!$check->fetchColumn()) throw new RuntimeException('دسته‌بندی پیدا نشد.');
                $stmt = $pdo->prepare('UPDATE categories SET name = ?, color = ? WHERE id = ? AND user_id = ?');
                $stmt->execute([$name, $color, $categoryIdForCheck, $uid]);
                noteFlash('message', 'دسته‌بندی ویرایش شد.');
            }
        } elseif ($action === 'category_delete') {
            $categoryId = (int) ($_POST['category_id'] ?? 0);
            if ($categoryId <= 0) throw new RuntimeException('شناسه دسته‌بندی معتبر نیست.');
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("UPDATE items SET category_id = NULL WHERE category_id = ? AND user_id = ? AND item_type = 'note'");
            $stmt->execute([$categoryId, $uid]);
            $stmt = $pdo->prepare('DELETE FROM categories WHERE id = ? AND user_id = ?');
            $stmt->execute([$categoryId, $uid]);
            $pdo->commit();
            noteFlash('message', 'دسته‌بندی حذف شد؛ یادداشت‌ها باقی ماندند.');
        } else {
            throw new RuntimeException('عملیات درخواستی شناخته‌شده نیست.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($newAttachment !== null) noteDeleteAttachment($newAttachment);
        error_log('Notes module error: ' . $e->getMessage());
        noteFlash('error', $e instanceof RuntimeException ? $e->getMessage() : 'عملیات انجام نشد. دوباره تلاش کن.');
    }

    noteRedirect($redirectParams);
}

$message = $_SESSION['flash_message'] ?? '';
$error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_message'], $_SESSION['flash_error']);

$filter = noteText($_GET['filter'] ?? 'active', 20);
if (!in_array($filter, ['active', 'all', 'pinned', 'trash'], true)) $filter = 'active';
$search = noteText($_GET['q'] ?? '', 200);
$categoryFilter = (int) ($_GET['category'] ?? 0);

$stmt = $pdo->prepare('SELECT id, name, color FROM categories WHERE user_id = ? ORDER BY name ASC');
$stmt->execute([$uid]);
$categories = $stmt->fetchAll(PDO::FETCH_ASSOC);

$where = ["i.user_id = ?", "i.item_type = 'note'"];
$params = [$uid];
if ($filter === 'trash') {
    $where[] = 'i.deleted_at IS NOT NULL';
} else {
    $where[] = 'i.deleted_at IS NULL';
    if ($filter === 'pinned') $where[] = 'i.is_pinned = 1';
}
if ($categoryFilter > 0 && $filter !== 'trash') {
    $where[] = 'i.category_id = ?';
    $params[] = $categoryFilter;
}
if ($search !== '') {
    $where[] = '(i.title LIKE ? OR i.content LIKE ? OR i.tags LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}

$sql = "SELECT i.*, c.name AS category_name, c.color AS category_color
    FROM items i
    LEFT JOIN categories c ON c.id = i.category_id AND c.user_id = i.user_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY i.is_pinned DESC, i.created_at DESC, i.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$notes = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("SELECT
    SUM(CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END) AS total_active,
    SUM(CASE WHEN deleted_at IS NULL AND is_pinned = 1 THEN 1 ELSE 0 END) AS total_pinned,
    SUM(CASE WHEN deleted_at IS NULL AND attachment IS NOT NULL AND attachment <> '' THEN 1 ELSE 0 END) AS total_attached,
    SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END) AS total_trash
    FROM items WHERE user_id = ? AND item_type = 'note'");
$stmt->execute([$uid]);
$stats = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
$countAll = (int) ($stats['total_active'] ?? 0);
$countPinned = (int) ($stats['total_pinned'] ?? 0);
$countAttached = (int) ($stats['total_attached'] ?? 0);
$countTrash = (int) ($stats['total_trash'] ?? 0);

$editNote = null;
if (isset($_GET['edit']) && ctype_digit((string) $_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM items WHERE id = ? AND user_id = ? AND item_type = 'note' AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([(int) $_GET['edit'], $uid]);
    $editNote = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$priorityLabels = ['high' => 'زیاد', 'medium' => 'متوسط', 'low' => 'کم'];
$priorityClasses = ['high' => 'danger', 'medium' => 'warning', 'low' => 'secondary'];

require_once __DIR__ . '/includes/header.php';
?>

<div class="nt-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h4><i class="bi bi-journal-text me-2"></i> یادداشت‌ها</h4>
            <p>افکار، ایده‌ها و نکته‌هایت را ثبت و مرتب کن</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#categoryModal"><i class="bi bi-tags"></i> دسته‌بندی‌ها</button>
            <button class="nt-add-btn" data-bs-toggle="modal" data-bs-target="#noteModal"><i class="bi bi-plus-lg"></i> یادداشت جدید</button>
        </div>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success alert-dismissible fade show"><?= e($message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show"><?= e($error) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>

<div class="row g-2 mb-4">
    <div class="col-6 col-md-3"><a href="notes.php?filter=active" class="nt-stat text-decoration-none"><div class="card h-100 <?= $filter === 'active' ? 'active' : '' ?>"><div class="card-body text-center py-3"><div class="stat-icon primary mx-auto"><i class="bi bi-journal-text"></i></div><div class="stat-number text-primary"><?= $countAll ?></div><small class="text-muted">یادداشت‌های فعال</small></div></div></a></div>
    <div class="col-6 col-md-3"><a href="notes.php?filter=pinned" class="nt-stat text-decoration-none"><div class="card h-100 <?= $filter === 'pinned' ? 'active' : '' ?>"><div class="card-body text-center py-3"><div class="stat-icon warning mx-auto"><i class="bi bi-pin-angle-fill"></i></div><div class="stat-number text-warning"><?= $countPinned ?></div><small class="text-muted">سنجاق‌شده</small></div></div></a></div>
    <div class="col-6 col-md-3"><div class="nt-stat"><div class="card h-100"><div class="card-body text-center py-3"><div class="stat-icon info mx-auto"><i class="bi bi-paperclip"></i></div><div class="stat-number text-info"><?= $countAttached ?></div><small class="text-muted">دارای پیوست</small></div></div></div></div>
    <div class="col-6 col-md-3"><a href="notes.php?filter=trash" class="nt-stat text-decoration-none"><div class="card h-100 <?= $filter === 'trash' ? 'active' : '' ?>"><div class="card-body text-center py-3"><div class="stat-icon danger mx-auto"><i class="bi bi-trash"></i></div><div class="stat-number text-danger"><?= $countTrash ?></div><small class="text-muted">سطل زباله</small></div></div></a></div>
</div>

<div class="nt-filter d-flex flex-wrap align-items-center gap-2 mb-3">
    <a href="notes.php?filter=active" class="nt-chip <?= $filter === 'active' ? 'active' : '' ?>"><i class="bi bi-journal-text"></i> فعال <span class="count"><?= $countAll ?></span></a>
    <a href="notes.php?filter=all" class="nt-chip <?= $filter === 'all' ? 'active' : '' ?>"><i class="bi bi-collection"></i> همه</a>
    <a href="notes.php?filter=pinned" class="nt-chip <?= $filter === 'pinned' ? 'active' : '' ?>"><i class="bi bi-pin-angle-fill"></i> سنجاق‌شده <span class="count"><?= $countPinned ?></span></a>
    <a href="notes.php?filter=trash" class="nt-chip danger <?= $filter === 'trash' ? 'active' : '' ?>"><i class="bi bi-trash"></i> سطل زباله <span class="count"><?= $countTrash ?></span></a>
    <form class="d-flex flex-wrap ms-auto gap-2" method="GET">
        <input type="hidden" name="filter" value="<?= e($filter) ?>">
        <?php if ($categoryFilter > 0): ?><input type="hidden" name="category" value="<?= $categoryFilter ?>"><?php endif; ?>
        <input type="search" name="q" class="form-control form-control-sm" style="min-width:200px" placeholder="جستجو در عنوان، متن و تگ‌ها..." value="<?= e($search) ?>">
        <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-search"></i></button>
    </form>
</div>

<?php if ($filter !== 'trash' && $categories): ?>
<div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
    <span class="text-muted small">دسته‌بندی:</span>
    <a class="nt-chip <?= $categoryFilter === 0 ? 'active' : '' ?>" href="<?= e('notes.php?' . http_build_query(array_filter(['filter' => $filter, 'q' => $search]))) ?>">همه دسته‌ها</a>
    <?php foreach ($categories as $category): ?>
        <a class="nt-chip <?= $categoryFilter === (int) $category['id'] ? 'active' : '' ?>" href="<?= e('notes.php?' . http_build_query(array_filter(['filter' => $filter, 'q' => $search, 'category' => (int) $category['id']]))) ?>">
            <span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?= e($category['color']) ?>"></span> <?= e($category['name']) ?>
        </a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!$notes): ?>
    <?php if ($filter === 'trash'): ?>
        <?= renderEmptyState('notes', 'سطل زباله خالی است', 'یادداشت‌های حذف‌شده اینجا نمایش داده می‌شوند.', '', '', 'secondary') ?>
    <?php elseif ($filter === 'pinned'): ?>
        <?= renderEmptyState('notes', 'یادداشت سنجاق‌شده‌ای نداری', 'یادداشت‌های مهمت را سنجاق کن.', '', '', 'warning') ?>
    <?php elseif ($search !== ''): ?>
        <?= renderEmptyState('search', 'نتیجه‌ای پیدا نشد', 'با عبارت دیگری جستجو کن.', '', '', 'info') ?>
    <?php else: ?>
        <?= renderEmptyState('notes', 'هنوز یادداشتی ثبت نکرده‌ای', 'اولین یادداشتت را بنویس.', '', '', 'warning') ?>
        <div class="text-center mt-3"><button class="btn btn-warning" data-bs-toggle="modal" data-bs-target="#noteModal"><i class="bi bi-plus-lg"></i> یادداشت جدید</button></div>
    <?php endif; ?>
<?php else: ?>
<div class="row g-3">
<?php foreach ($notes as $note):
    $isPinned = (bool) $note['is_pinned'];
    $tags = !empty($note['tags']) ? array_filter(array_map('trim', explode(',', (string) $note['tags']))) : [];
    $hasAttachment = !empty($note['attachment']);
    $priority = (string) ($note['priority'] ?? 'medium');
    if (!isset($priorityLabels[$priority])) $priority = 'medium';
?>
    <div class="col-md-6 col-lg-4">
        <div class="nt-card <?= $isPinned && $filter !== 'trash' ? 'pinned' : '' ?>">
            <?php if ($isPinned && $filter !== 'trash'): ?><div class="nt-pin-badge"><i class="bi bi-pin-angle-fill"></i></div><?php endif; ?>
            <div class="d-flex flex-wrap gap-2 mb-2">
                <span class="badge bg-<?= $priorityClasses[$priority] ?>-subtle text-<?= $priorityClasses[$priority] ?>">اولویت: <?= e($priorityLabels[$priority]) ?></span>
                <?php if (!empty($note['category_name'])): ?><span class="badge text-dark" style="background:<?= e($note['category_color'] ?: '#e2e8f0') ?>"><?= e($note['category_name']) ?></span><?php endif; ?>
            </div>
            <h5 class="nt-card-title"><?= e($note['title']) ?></h5>
            <?php if (!empty($note['content'])): ?><div class="nt-card-content"><?= nl2br(e(noteText((string) $note['content'], 500))) ?></div><?php endif; ?>
            <?php if ($tags): ?><div class="nt-tags"><?php foreach (array_slice($tags, 0, 5) as $tag): ?><span class="nt-tag"><i class="bi bi-tag-fill"></i> <?= e($tag) ?></span><?php endforeach; ?><?php if (count($tags) > 5): ?><span class="nt-tag">+<?= count($tags) - 5 ?></span><?php endif; ?></div><?php endif; ?>
            <?php if ($hasAttachment): [$attIcon, $attColor, $attLabel] = noteAttachmentIcon((string) $note['attachment']); ?>
                <a href="<?= e('uploads/' . rawurlencode((string) $note['attachment'])) ?>" target="_blank" rel="noopener" class="nt-attachment bg-<?= $attColor ?> bg-opacity-10 text-<?= $attColor ?>"><i class="bi <?= $attIcon ?>"></i> <?= e($attLabel) ?></a>
            <?php endif; ?>
            <div class="nt-card-footer">
                <div class="d-flex flex-column gap-1">
                    <span class="nt-date"><i class="bi bi-clock"></i> ثبت: <?= e(formatDate($note['created_at'], true)) ?></span>
                    <?php if (!empty($note['due_at'])): ?><span class="nt-date"><i class="bi bi-calendar-event"></i> تاریخ مرتبط: <?= e(formatDate($note['due_at'], false)) ?></span><?php endif; ?>
                </div>
                <div class="nt-actions">
                <?php if ($filter === 'trash'): ?>
                    <form method="POST" class="d-inline"><?= csrfField() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int) $note['id'] ?>"><input type="hidden" name="return_filter" value="trash"><button class="btn btn-sm btn-outline-success" title="بازیابی"><i class="bi bi-arrow-counterclockwise"></i></button></form>
                    <form method="POST" class="d-inline" onsubmit="return confirm('این یادداشت برای همیشه حذف شود؟')"><?= csrfField() ?><input type="hidden" name="action" value="permanent_delete"><input type="hidden" name="id" value="<?= (int) $note['id'] ?>"><input type="hidden" name="return_filter" value="trash"><button class="btn btn-sm btn-outline-danger" title="حذف دائمی"><i class="bi bi-trash"></i></button></form>
                <?php else: ?>
                    <a href="<?= e('notes.php?' . http_build_query(array_filter(['filter' => $filter, 'q' => $search, 'category' => $categoryFilter ?: null, 'edit' => (int) $note['id']]))) ?>" class="btn btn-sm btn-outline-primary" title="ویرایش"><i class="bi bi-pencil"></i></a>
                    <form method="POST" class="d-inline"><?= csrfField() ?><input type="hidden" name="action" value="toggle_pin"><input type="hidden" name="id" value="<?= (int) $note['id'] ?>"><input type="hidden" name="return_filter" value="<?= e($filter) ?>"><input type="hidden" name="return_q" value="<?= e($search) ?>"><input type="hidden" name="return_category" value="<?= $categoryFilter ?>"><button class="btn btn-sm btn-outline-warning" title="<?= $isPinned ? 'برداشتن سنجاق' : 'سنجاق کردن' ?>"><i class="bi bi-pin<?= $isPinned ? '-angle-fill' : '' ?>"></i></button></form>
                    <form method="POST" class="d-inline" onsubmit="return confirm('یادداشت به سطل زباله منتقل شود؟')"><?= csrfField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $note['id'] ?>"><input type="hidden" name="return_filter" value="<?= e($filter) ?>"><input type="hidden" name="return_q" value="<?= e($search) ?>"><input type="hidden" name="return_category" value="<?= $categoryFilter ?>"><button class="btn btn-sm btn-outline-danger" title="حذف"><i class="bi bi-trash"></i></button></form>
                <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Note form modal -->
<div class="modal fade" id="noteModal" tabindex="-1" aria-hidden="true">
<div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
<form method="POST" enctype="multipart/form-data">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="<?= $editNote ? 'edit' : 'add' ?>">
    <input type="hidden" name="id" value="<?= (int) ($editNote['id'] ?? 0) ?>">
    <input type="hidden" name="return_filter" value="<?= e($filter) ?>">
    <input type="hidden" name="return_q" value="<?= e($search) ?>">
    <input type="hidden" name="return_category" value="<?= $categoryFilter ?>">
    <div class="modal-header"><h5 class="modal-title"><i class="bi bi-<?= $editNote ? 'pencil' : 'plus-lg' ?> me-1"></i> <?= $editNote ? 'ویرایش یادداشت' : 'یادداشت جدید' ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
        <div class="mb-3"><label class="form-label">عنوان *</label><input type="text" name="title" class="form-control form-control-lg" required maxlength="255" value="<?= e($editNote['title'] ?? '') ?>" placeholder="عنوان یادداشت"></div>
        <div class="mb-3"><label class="form-label">متن یادداشت</label><textarea name="content" class="form-control" rows="7" maxlength="20000" placeholder="اینجا بنویس..."><?= e($editNote['content'] ?? '') ?></textarea></div>
        <div class="row g-3">
            <div class="col-md-6"><label class="form-label">دسته‌بندی</label><select name="category_id" class="form-select"><option value="0">بدون دسته‌بندی</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= (int) ($editNote['category_id'] ?? 0) === (int) $category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-6"><label class="form-label">اولویت</label><select name="priority" class="form-select"><option value="low" <?= ($editNote['priority'] ?? 'medium') === 'low' ? 'selected' : '' ?>>کم</option><option value="medium" <?= ($editNote['priority'] ?? 'medium') === 'medium' ? 'selected' : '' ?>>متوسط</option><option value="high" <?= ($editNote['priority'] ?? 'medium') === 'high' ? 'selected' : '' ?>>زیاد</option></select></div>
            <div class="col-md-6"><label class="form-label">تاریخ مرتبط با یادداشت</label><input type="date" name="due_date" class="form-control" value="<?= !empty($editNote['due_at']) ? e(date('Y-m-d', strtotime($editNote['due_at']))) : '' ?>"><small class="text-muted">اختیاری؛ گذشته، امروز یا آینده. تاریخ ثبت خودکار جداگانه نگهداری می‌شود.</small></div>
            <div class="col-md-6"><label class="form-label">تگ‌ها</label><input type="text" name="tags" class="form-control" maxlength="1000" value="<?= e($editNote['tags'] ?? '') ?>" placeholder="مثلاً: ایده، مهم، کاری"><small class="text-muted">تگ‌ها را با کاما جدا کن.</small></div>
        </div>
        <div class="mt-3 mb-3"><label class="form-label">پیوست</label><input type="file" name="attachment" class="form-control" accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.doc,.docx,.xls,.xlsx,.txt,.zip"><small class="text-muted">حداکثر ۵ مگابایت؛ تصویر، PDF، Word، Excel، TXT و ZIP.</small>
        <?php if (!empty($editNote['attachment'])): [$attIcon, $attColor, $attLabel] = noteAttachmentIcon((string) $editNote['attachment']); ?><div class="mt-2"><span class="badge bg-<?= $attColor ?>-subtle text-<?= $attColor ?> p-2"><i class="bi <?= $attIcon ?>"></i> پیوست فعلی: <?= e($editNote['attachment']) ?></span></div><?php endif; ?></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="is_pinned" id="note_is_pinned" <?= !empty($editNote['is_pinned']) ? 'checked' : '' ?>><label class="form-check-label" for="note_is_pinned"><i class="bi bi-pin-angle me-1"></i> سنجاق‌کردن در بالای فهرست</label></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> ذخیره</button></div>
</form>
</div></div></div>

<!-- Category manager modal -->
<div class="modal fade" id="categoryModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header"><h5 class="modal-title"><i class="bi bi-tags me-2"></i>مدیریت دسته‌بندی‌ها</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
        <form method="POST" class="border rounded p-3 mb-3"><?= csrfField() ?><input type="hidden" name="action" value="category_add"><input type="hidden" name="return_filter" value="<?= e($filter) ?>"><div class="row g-2 align-items-end"><div class="col"><label class="form-label">نام دسته‌بندی جدید</label><input type="text" name="category_name" class="form-control" maxlength="100" required placeholder="مثلاً شخصی، کاری، ایده"></div><div class="col-auto"><label class="form-label">رنگ</label><input type="color" name="category_color" class="form-control form-control-color" value="#64748b"></div><div class="col-auto"><button class="btn btn-primary"><i class="bi bi-plus-lg"></i> افزودن</button></div></div></form>
        <?php if (!$categories): ?><p class="text-muted text-center mb-0">هنوز دسته‌بندی‌ای نساخته‌ای.</p><?php else: ?><div class="list-group"><?php foreach ($categories as $category): ?><div class="list-group-item"><form method="POST" class="d-flex flex-wrap gap-2 align-items-center"><?= csrfField() ?><input type="hidden" name="action" value="category_edit"><input type="hidden" name="category_id" value="<?= (int) $category['id'] ?>"><input type="hidden" name="return_filter" value="<?= e($filter) ?>"><span class="rounded-circle" style="width:14px;height:14px;background:<?= e($category['color']) ?>"></span><input type="text" name="category_name" class="form-control form-control-sm flex-grow-1" maxlength="100" required value="<?= e($category['name']) ?>" style="max-width:260px"><input type="color" name="category_color" class="form-control form-control-color form-control-sm" value="<?= e($category['color']) ?>"><button class="btn btn-sm btn-outline-primary" title="ذخیره"><i class="bi bi-check-lg"></i></button></form><form method="POST" class="mt-2" onsubmit="return confirm('دسته‌بندی حذف شود؟ یادداشت‌ها حذف نمی‌شوند.')"><?= csrfField() ?><input type="hidden" name="action" value="category_delete"><input type="hidden" name="category_id" value="<?= (int) $category['id'] ?>"><input type="hidden" name="return_filter" value="<?= e($filter) ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> حذف دسته‌بندی</button></form></div><?php endforeach; ?></div><?php endif; ?>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button></div>
</div></div></div>

<?php if ($editNote): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const modalElement = document.getElementById('noteModal');
    if (modalElement && window.bootstrap) {
        bootstrap.Modal.getOrCreateInstance(modalElement).show();
    }
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
