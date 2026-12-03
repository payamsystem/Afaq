<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();

$current_page = 'trash';
$page_title = 'سطل زباله';
$uid = (int) currentUserId();

if (!isset($pdo) || !$pdo instanceof PDO) {
    throw new RuntimeException('اتصال پایگاه داده در دسترس نیست.');
}

$moduleMap = [
    'todos' => ['label' => 'کار', 'condition' => "(item_type = 'task' AND remind_at IS NULL)"],
    'reminders' => ['label' => 'یادآور', 'condition' => "(item_type = 'task' AND remind_at IS NOT NULL)"],
    'events' => ['label' => 'رویداد', 'condition' => "item_type = 'event'"],
    'notes' => ['label' => 'یادداشت', 'condition' => "item_type = 'note'"],
    'habits' => ['label' => 'عادت', 'condition' => "item_type = 'habit'"],
];

$allowedModules = [];
foreach ($moduleMap as $module => $meta) {
    if (function_exists('canAccess') && canAccess($module)) {
        $allowedModules[$module] = $meta;
    }
}

function trashRedirect(): never
{
    header('Location: trash.php');
    exit;
}

function trashModuleForRow(array $row): ?string
{
    return match (true) {
        ($row['item_type'] ?? '') === 'task' && empty($row['remind_at']) => 'todos',
        ($row['item_type'] ?? '') === 'task' && !empty($row['remind_at']) => 'reminders',
        ($row['item_type'] ?? '') === 'event' => 'events',
        ($row['item_type'] ?? '') === 'note' => 'notes',
        ($row['item_type'] ?? '') === 'habit' => 'habits',
        default => null,
    };
}

function trashDeleteAttachment(?string $filename): void
{
    if (!$filename || !defined('UPLOAD_DIR')) return;
    $filename = basename($filename);
    if ($filename === '' || $filename === '.' || $filename === '..') return;
    $directory = rtrim((string) UPLOAD_DIR, DIRECTORY_SEPARATOR);
    $path = $directory . DIRECTORY_SEPARATOR . $filename;
    if (is_file($path) && !is_link($path)) @unlink($path);
}

$message = (string)($_SESSION['flash_message'] ?? '');
$error = (string)($_SESSION['flash_error'] ?? '');
unset($_SESSION['flash_message'], $_SESSION['flash_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $action = (string)($_POST['action'] ?? '');
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
    try {
        if (!in_array($action, ['restore', 'permanent_delete'], true) || !$id || $id <= 0) {
            throw new RuntimeException('درخواست معتبر نیست.');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, item_type, remind_at, attachment
            FROM items
            WHERE id = ? AND user_id = ? AND deleted_at IS NOT NULL
            FOR UPDATE");
        $stmt->execute([(int)$id, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('مورد حذف‌شده پیدا نشد.');

        $module = trashModuleForRow($row);
        if ($module === null || !isset($allowedModules[$module])) {
            throw new RuntimeException('اجازه دسترسی به این مورد را نداری.');
        }

        $typeCondition = $allowedModules[$module]['condition'];
        if ($action === 'restore') {
            $sql = "UPDATE items SET deleted_at = NULL
                WHERE id = ? AND user_id = ? AND deleted_at IS NOT NULL AND {$typeCondition}";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([(int)$id, $uid]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('بازیابی مورد انجام نشد.');
            $pdo->commit();
            $_SESSION['flash_message'] = 'مورد با موفقیت بازیابی شد.';
        } else {
            if ($module === 'habits') {
                $stmt = $pdo->prepare('DELETE FROM item_logs WHERE item_id = ?');
                $stmt->execute([(int)$id]);
            }

            $sql = "DELETE FROM items
                WHERE id = ? AND user_id = ? AND deleted_at IS NOT NULL AND {$typeCondition}";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([(int)$id, $uid]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('حذف دائمی مورد انجام نشد.');
            $attachment = $module === 'notes' ? (string)($row['attachment'] ?? '') : '';
            $pdo->commit();
            if ($attachment !== '') trashDeleteAttachment($attachment);
            $_SESSION['flash_message'] = 'مورد برای همیشه حذف شد.';
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['flash_error'] = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'عملیات انجام نشد. دوباره تلاش کن.';
        if (!($e instanceof RuntimeException)) error_log('Trash module error: ' . $e->getMessage());
    }
    trashRedirect();
}

$items = [];
if ($allowedModules) {
    $conditions = [];
    foreach ($allowedModules as $meta) $conditions[] = $meta['condition'];
    $sql = "SELECT id, item_type, title, content, remind_at, start_at, due_at, deleted_at, attachment
        FROM items
        WHERE user_id = ? AND deleted_at IS NOT NULL
          AND (" . implode(' OR ', $conditions) . ")
        ORDER BY deleted_at DESC, id DESC
        LIMIT 500";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$uid]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
.trash-header{background:linear-gradient(135deg,#7f1d1d,#dc2626);color:#fff;border-radius:18px;padding:1.4rem 1.6rem;margin-bottom:1.25rem}
.trash-row{border:1px solid var(--ds-border);background:var(--ds-surface);border-radius:14px;padding:1rem;height:100%}
.trash-title{font-weight:750;overflow-wrap:anywhere}.trash-meta{font-size:.82rem;color:var(--ds-text-muted)}
.trash-actions{display:flex;gap:.4rem;flex-shrink:0}
</style>

<div class="trash-header d-flex justify-content-between align-items-center flex-wrap gap-3">
    <div><h4 class="mb-1"><i class="bi bi-trash3 me-2"></i>سطل زباله یکپارچه</h4><p class="mb-0 opacity-75">موارد حذف‌شده از همه بخش‌های مجاز در یکجا</p></div>
    <span class="badge bg-light text-danger fs-6"><?= count($items) ?> مورد</span>
</div>

<?php if ($message !== ''): ?><div class="alert alert-success alert-dismissible fade show"><?= e($message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="alert alert-danger alert-dismissible fade show"><?= e($error) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div class="text-muted small">بازیابی، مورد را به بخش اصلی برمی‌گرداند. حذف دائمی قابل بازگشت نیست.</div>
    <a href="index.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-right me-1"></i>بازگشت به داشبورد</a>
</div>

<?php if (!$items): ?>
    <div class="card"><div class="card-body text-center py-5">
        <i class="bi bi-trash3 text-muted" style="font-size:3rem;opacity:.4"></i>
        <h5 class="mt-3">سطل زباله خالی است</h5>
        <p class="text-muted mb-0">مورد حذف‌شده‌ای برای نمایش وجود ندارد.</p>
    </div></div>
<?php else: ?>
    <div class="row g-3">
    <?php foreach ($items as $item):
        $module = trashModuleForRow($item);
        $label = $allowedModules[$module]['label'] ?? 'مورد';
        $dateSource = $item['deleted_at'] ?? '';
        $deletedLabel = $dateSource ? date('Y/m/d H:i', strtotime($dateSource)) : '—';
        $description = trim((string)($item['content'] ?? ''));
        if (function_exists('mb_substr')) $description = mb_substr($description, 0, 160);
        else $description = substr($description, 0, 160);
    ?>
        <div class="col-12 col-lg-6"><div class="trash-row">
            <div class="d-flex justify-content-between align-items-start gap-3">
                <div class="flex-grow-1 min-w-0">
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <span class="badge bg-secondary"><?= e($label) ?></span>
                        <span class="trash-meta">#<?= (int)$item['id'] ?></span>
                    </div>
                    <div class="trash-title mb-1"><?= e((string)$item['title']) ?></div>
                    <?php if ($description !== ''): ?><div class="trash-meta mb-2"><?= e($description) ?><?= strlen((string)($item['content'] ?? '')) > 160 ? '…' : '' ?></div><?php endif; ?>
                    <div class="trash-meta"><i class="bi bi-clock-history me-1"></i>حذف‌شده در: <?= e($deletedLabel) ?></div>
                </div>
                <div class="trash-actions">
                    <form method="POST" class="d-inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="restore">
                        <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-success" title="بازیابی"><i class="bi bi-arrow-counterclockwise"></i></button>
                    </form>
                    <form method="POST" class="d-inline" onsubmit="return confirm('این مورد برای همیشه حذف شود؟ این عملیات قابل بازگشت نیست.')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="permanent_delete">
                        <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف دائمی"><i class="bi bi-trash3"></i></button>
                    </form>
                </div>
            </div>
        </div></div>
    <?php endforeach; ?>
    </div>
    <?php if (count($items) >= 500): ?><p class="text-muted small text-center mt-3">حداکثر ۵۰۰ مورد نمایش داده شده است.</p><?php endif; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
