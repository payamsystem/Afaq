<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
requireLogin();

$current_page = 'search';
$page_title = 'جستجوی سراسری';
$uid = (int) currentUserId();

if (!isset($pdo) || !$pdo instanceof PDO) {
    throw new RuntimeException('اتصال پایگاه داده در دسترس نیست.');
}

/** جستجو فقط در ماژول‌های مجاز انجام می‌شود. */
$permissions = [
    'tasks'     => function_exists('canAccess') && canAccess('todos'),
    'notes'     => function_exists('canAccess') && canAccess('notes'),
    'reminders' => function_exists('canAccess') && canAccess('reminders'),
    'events'    => function_exists('canAccess') && canAccess('events'),
    'habits'    => function_exists('canAccess') && canAccess('habits'),
    // جستجو باید دقیقاً از همان مجوز ماژول مخاطبین پیروی کند.
    // Search must respect the same contacts-module permission as the contacts page.
    'contacts'  => function_exists('canAccess') && canAccess('contacts'),
];

function globalSearchLimitText(string $value, int $limit): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $limit, 'UTF-8');
    }
    if (preg_match_all('/./us', $value, $matches) !== false) {
        return implode('', array_slice($matches[0], 0, $limit));
    }
    return substr($value, 0, $limit * 4);
}

function globalSearchExcerpt(mixed $value, int $limit = 160): string
{
    $text = trim((string)($value ?? ''));
    if ($text === '') {
        return '';
    }
    return globalSearchLimitText($text, $limit);
}

function globalSearchHighlight(mixed $value, string $query): string
{
    $text = (string)($value ?? '');
    $safe = e($text);
    if ($query === '') {
        return $safe;
    }
    $pattern = '/' . preg_quote(e($query), '/') . '/iu';
    $highlighted = preg_replace($pattern, '<mark>$0</mark>', $safe);
    return is_string($highlighted) ? $highlighted : $safe;
}

function globalSearchDate(mixed $value, bool $withTime = false): string
{
    if (!$value) {
        return '';
    }
    if (function_exists('formatDate')) {
        return (string)formatDate((string)$value, $withTime);
    }
    return (string)$value;
}

$query = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$query = globalSearchLimitText($query, 150);

$results = [
    'tasks' => [],
    'notes' => [],
    'reminders' => [],
    'events' => [],
    'habits' => [],
    'contacts' => [],
];
$error = '';

if ($query !== '') {
    $like = '%' . $query . '%';

    try {
        // کارهای عادی
        if ($permissions['tasks']) {
            $stmt = $pdo->prepare("SELECT id, title, content, priority, due_at, is_done
                FROM items
                WHERE user_id = ? AND item_type = 'task' AND remind_at IS NULL
                  AND deleted_at IS NULL AND (title LIKE ? OR content LIKE ?)
                ORDER BY is_done ASC, due_at ASC, created_at DESC, id DESC LIMIT 20");
            $stmt->execute([$uid, $like, $like]);
            $results['tasks'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // یادداشت‌ها
        if ($permissions['notes']) {
            $stmt = $pdo->prepare("SELECT id, title, content, tags, updated_at, is_pinned
                FROM items
                WHERE user_id = ? AND item_type = 'note' AND deleted_at IS NULL
                  AND (title LIKE ? OR content LIKE ? OR tags LIKE ?)
                ORDER BY is_pinned DESC, updated_at DESC, id DESC LIMIT 20");
            $stmt->execute([$uid, $like, $like, $like]);
            $results['notes'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // یادآورها
        if ($permissions['reminders']) {
            $stmt = $pdo->prepare("SELECT id, title, content, remind_at, is_done
                FROM items
                WHERE user_id = ? AND item_type = 'task' AND remind_at IS NOT NULL
                  AND deleted_at IS NULL AND (title LIKE ? OR content LIKE ?)
                ORDER BY is_done ASC, remind_at ASC, id DESC LIMIT 20");
            $stmt->execute([$uid, $like, $like]);
            $results['reminders'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // رویدادها
        if ($permissions['events']) {
            $stmt = $pdo->prepare("SELECT id, title, content, start_at, end_at, is_all_day
                FROM items
                WHERE user_id = ? AND item_type = 'event' AND deleted_at IS NULL
                  AND (title LIKE ? OR content LIKE ?)
                ORDER BY start_at DESC, id DESC LIMIT 20");
            $stmt->execute([$uid, $like, $like]);
            $results['events'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // عادت‌ها
        if ($permissions['habits']) {
            $stmt = $pdo->prepare("SELECT id, title, content, color, target_days
                FROM items
                WHERE user_id = ? AND item_type = 'habit' AND deleted_at IS NULL
                  AND (title LIKE ? OR content LIKE ?)
                ORDER BY title ASC, id DESC LIMIT 20");
            $stmt->execute([$uid, $like, $like]);
            $results['habits'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // مخاطبین؛ جدول contacts مستقل از جدول items است.
        if ($permissions['contacts']) {
            $stmt = $pdo->prepare("SELECT id, name, phone, email, notes
                FROM contacts
                WHERE user_id = ? AND (name LIKE ? OR phone LIKE ? OR email LIKE ? OR notes LIKE ?)
                ORDER BY name ASC, id DESC LIMIT 20");
            $stmt->execute([$uid, $like, $like, $like, $like]);
            $results['contacts'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $ex) {
        error_log('FCS global search failed: ' . $ex->getMessage());
        $error = 'در اجرای جستجو خطایی رخ داد. دوباره تلاش کنید.';
        foreach ($results as &$group) {
            $group = [];
        }
        unset($group);
    }
}

$total = 0;
foreach ($results as $group) {
    $total += count($group);
}

$groups = [
    'tasks' => ['title' => 'کارها', 'icon' => 'bi-check2-square', 'class' => 'primary'],
    'notes' => ['title' => 'یادداشت‌ها', 'icon' => 'bi-journal-text', 'class' => 'warning'],
    'reminders' => ['title' => 'یادآورها', 'icon' => 'bi-bell', 'class' => 'info'],
    'events' => ['title' => 'رویدادها', 'icon' => 'bi-calendar3', 'class' => 'purple'],
    'habits' => ['title' => 'عادت‌ها', 'icon' => 'bi-check-circle', 'class' => 'success'],
    'contacts' => ['title' => 'مخاطبین', 'icon' => 'bi-people', 'class' => 'secondary'],
];

require_once __DIR__ . '/includes/header.php';
?>

<div class="sc-header">
    <h4><i class="bi bi-search me-2"></i> جستجوی سراسری</h4>
    <p>در کارها، یادداشت‌ها، یادآورها، رویدادها، عادت‌ها و مخاطبین جستجو کن.</p>
    <form method="GET" action="search.php" class="sc-search-box" role="search">
        <i class="bi bi-search search-icon"></i>
        <input type="search" name="q" value="<?= e($query) ?>"
               placeholder="چی رو می‌خوای پیدا کنی؟" autocomplete="off" maxlength="600" autofocus>
        <button type="submit" class="btn-search"><i class="bi bi-arrow-left"></i> جستجو</button>
    </form>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php elseif ($query === ''): ?>
    <div class="sc-welcome">
        <i class="bi bi-search"></i>
        <h4>چی رو دنبالش می‌گردی؟</h4>
        <p>یه کلمه یا عبارت بنویس تا در بخش‌های مختلف بگردیم.</p>
        <div class="sc-welcome-hints">
            <a href="?q=تست" class="sc-hint-chip"><i class="bi bi-fire"></i> تست</a>
            <a href="?q=خرید" class="sc-hint-chip"><i class="bi bi-cart"></i> خرید</a>
            <a href="?q=جلسه" class="sc-hint-chip"><i class="bi bi-people"></i> جلسه</a>
            <a href="?q=مهم" class="sc-hint-chip"><i class="bi bi-star"></i> مهم</a>
        </div>
    </div>
<?php else: ?>
    <div class="sc-stats">
        <span class="sc-stat-chip"><i class="bi bi-search"></i> <strong><?= number_format($total) ?></strong> نتیجه</span>
        <span class="sc-stat-chip">عبارت: <strong>«<?= e($query) ?>»</strong></span>
        <a href="search.php" class="sc-stat-chip" style="text-decoration:none;color:var(--ds-text-muted)">
            <i class="bi bi-x-circle"></i> پاک کردن
        </a>
    </div>

    <?php if ($total === 0): ?>
        <div class="sc-empty">
            <i class="bi bi-search-heart"></i>
            <h5>هیچ نتیجه‌ای پیدا نشد</h5>
            <p>برای «<strong><?= e($query) ?></strong>» چیزی پیدا نکردیم. کلمه‌ی دیگری امتحان کن.</p>
            <a href="everything.php" class="btn btn-primary"><i class="bi bi-collection"></i> مشاهده‌ی همه‌چیز</a>
        </div>
    <?php else: ?>
        <?php foreach ($groups as $key => $meta): ?>
            <?php if (!empty($results[$key])): ?>
                <section class="sc-group">
                    <div class="sc-group-header">
                        <h6 class="sc-group-title">
                            <span class="sc-group-icon <?= e($meta['class']) ?>"><i class="bi <?= e($meta['icon']) ?>"></i></span>
                            <?= e($meta['title']) ?>
                        </h6>
                        <span class="sc-group-count"><?= count($results[$key]) ?></span>
                    </div>

                    <?php foreach ($results[$key] as $item): ?>
                        <?php
                        $id = (int)($item['id'] ?? 0);
                        $title = (string)($item['title'] ?? $item['name'] ?? 'بدون عنوان');
                        $content = (string)($item['content'] ?? $item['notes'] ?? '');
                        $url = match ($key) {
                            'tasks' => 'todos.php?edit=' . $id,
                            'notes' => 'notes.php?edit=' . $id,
                            'reminders' => 'reminders.php?edit=' . $id,
                            'events' => 'calendar.php?event=' . $id,
                            'habits' => 'habits.php',
                            'contacts' => 'contacts.php?edit=' . $id,
                            default => 'search.php?q=' . rawurlencode($query),
                        };
                        ?>
                        <a href="<?= e($url) ?>" class="sc-item">
                            <div class="sc-item-title">
                                <?= globalSearchHighlight($title, $query) ?>
                                <?php if (in_array($key, ['tasks', 'reminders'], true) && !empty($item['is_done'])): ?>
                                    <i class="bi bi-check-circle-fill text-success" title="انجام‌شده"></i>
                                <?php endif; ?>
                                <?php if ($key === 'notes' && !empty($item['is_pinned'])): ?>
                                    <i class="bi bi-pin-angle-fill text-warning" title="سنجاق‌شده"></i>
                                <?php endif; ?>
                            </div>

                            <?php if ($content !== ''): ?>
                                <div class="sc-item-preview"><?= globalSearchHighlight(globalSearchExcerpt($content), $query) ?></div>
                            <?php endif; ?>

                            <div class="sc-item-meta">
                                <?php if ($key === 'tasks'): ?>
                                    <?php $priority = (string)($item['priority'] ?? 'low'); ?>
                                    <span class="badge bg-<?= $priority === 'high' ? 'danger' : ($priority === 'medium' ? 'warning' : 'success') ?>">
                                        <?= $priority === 'high' ? 'بالا' : ($priority === 'medium' ? 'متوسط' : 'پایین') ?>
                                    </span>
                                    <?php if (!empty($item['due_at'])): ?><span><i class="bi bi-calendar"></i> <?= e(globalSearchDate($item['due_at'])) ?></span><?php endif; ?>
                                <?php elseif ($key === 'notes' && !empty($item['tags'])): ?>
                                    <?php foreach (array_slice(array_filter(array_map('trim', explode(',', (string)$item['tags']))), 0, 4) as $tag): ?>
                                        <span class="badge bg-light text-dark"><i class="bi bi-tag"></i> <?= e($tag) ?></span>
                                    <?php endforeach; ?>
                                <?php elseif ($key === 'reminders' && !empty($item['remind_at'])): ?>
                                    <span><i class="bi bi-clock"></i> <?= e(globalSearchDate($item['remind_at'], true)) ?></span>
                                <?php elseif ($key === 'events' && !empty($item['start_at'])): ?>
                                    <span><i class="bi bi-calendar"></i> <?= e(globalSearchDate($item['start_at'], empty($item['is_all_day']))) ?></span>
                                    <?php if (!empty($item['is_all_day'])): ?><span class="badge bg-light text-dark">تمام روز</span><?php endif; ?>
                                <?php elseif ($key === 'habits'): ?>
                                    <span><i class="bi bi-bullseye"></i> هدف: <?= (int)($item['target_days'] ?? 0) ?> روز</span>
                                <?php elseif ($key === 'contacts'): ?>
                                    <?php if (!empty($item['phone'])): ?><span><i class="bi bi-telephone"></i> <?= globalSearchHighlight($item['phone'], $query) ?></span><?php endif; ?>
                                    <?php if (!empty($item['email'])): ?><span><i class="bi bi-envelope"></i> <?= globalSearchHighlight($item['email'], $query) ?></span><?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </section>
            <?php endif; ?>
        <?php endforeach; ?>
    <?php endif; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
