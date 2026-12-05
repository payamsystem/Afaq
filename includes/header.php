<?php
if (!isset($page_title)) $page_title = SITE_NAME;

$lang = function_exists('currentLang') ? currentLang() : 'fa';
$dir  = function_exists('currentDirection') ? currentDirection() : 'rtl';
$isAdminPath = (strpos($_SERVER['PHP_SELF'] ?? '', '/admin/') !== false);
$base = $isAdminPath ? '../' : '';
$adminBase = $isAdminPath ? '' : 'admin/';

$can = function($m) {
    return function_exists('canAccess') ? canAccess($m) : true;
};
$t = function($k, $f = null) {
    return function_exists('__') ? __($k, $f ?? $k) : ($f ?? $k);
};

$activeLanguages = [];
if (function_exists('isLoggedIn') && isLoggedIn()) {
    try {
        global $pdo;
        $activeLanguages = $pdo->query("SELECT code, native_name, direction FROM languages WHERE is_active = 1 ORDER BY is_default DESC, name")->fetchAll();
    } catch (Exception $e) {}
}

if (isset($_GET['set_lang']) && function_exists('setUserLanguage')) {
    $newLang = preg_replace('/[^a-z]/', '', strtolower($_GET['set_lang']));
    if ($newLang) {
        setUserLanguage($newLang);
        $redirect = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
        header('Location: ' . ($redirect ?: 'index.php'));
        exit;
    }
}

$userInitial = mb_strtoupper(mb_substr($_SESSION['username'] ?? '?', 0, 1));
$isAdminUser = function_exists('isAdmin') && isAdmin();

// ═══════════════════════════════════════════════════════════
// Cache CSS versions (filemtime) for 1 hour
// ═══════════════════════════════════════════════════════════
$cssVersions = $_SESSION['__css_versions'] ?? null;
$cssVersionsTime = $_SESSION['__css_versions_time'] ?? 0;

if ($cssVersions === null || (time() - $cssVersionsTime) > 3600) {
    $cssVersions = [
        'design-system' => @filemtime(__DIR__ . '/../assets/css/design-system.css') ?: time(),
        'ui'            => @filemtime(__DIR__ . '/../assets/css/ui.css') ?: time(),
        'sidebar'       => @filemtime(__DIR__ . '/../assets/css/sidebar.css') ?: time(),
        'topbar'        => @filemtime(__DIR__ . '/../assets/css/topbar.css') ?: time(),
        'empty-states'  => @filemtime(__DIR__ . '/../assets/css/empty-states.css') ?: time(),
        'transitions'   => @filemtime(__DIR__ . '/../assets/css/transitions.css') ?: time(),
        'page-tabs'     => @filemtime(__DIR__ . '/../assets/css/page-tabs.css') ?: time(),
    ];
    $_SESSION['__css_versions'] = $cssVersions;
    $_SESSION['__css_versions_time'] = time();
}

$pageCssVersion = 0;
if (!empty($current_page)) {
    $pageCssFile = __DIR__ . '/../assets/css/pages/' . $current_page . '.css';
    if (file_exists($pageCssFile)) {
        $pageCssVersion = @filemtime($pageCssFile) ?: time();
    }
}
?>
<!DOCTYPE html>
<html lang="<?= e($lang) ?>" dir="<?= e($dir) ?>" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($page_title) ?> | <?= e(function_exists('siteName') ? siteName() : SITE_NAME) ?></title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Crect width='100' height='100' rx='20' fill='%230d6efd'/%3E%3Ctext x='50' y='68' font-size='55' text-anchor='middle' fill='white' font-family='sans-serif'%3E%D8%AF%3C/text%3E%3C/svg%3E">

    <!-- Local Vendor CSS -->
<?php if ($dir === 'rtl'): ?>
<link rel="stylesheet" href="<?= $base ?>assets/vendor/bootstrap.rtl.min.css?v=5.3.3">
<?php else: ?>
<link rel="stylesheet" href="<?= $base ?>assets/vendor/bootstrap.min.css?v=5.3.3">
<?php endif; ?>
<link rel="stylesheet" href="<?= $base ?>assets/vendor/bootstrap-icons.min.css?v=1.11.3">
<link rel="stylesheet" href="<?= $base ?>assets/vendor/vazirmatn.css?v=33.003">

    <!-- Local CSS -->
    <link rel="stylesheet" href="<?= $base ?>assets/css/design-system.css?v=<?= $cssVersions['design-system'] ?>">
    <link rel="stylesheet" href="<?= $base ?>assets/css/ui.css?v=<?= $cssVersions['ui'] ?>">
    <link rel="stylesheet" href="<?= $base ?>assets/css/sidebar.css?v=<?= $cssVersions['sidebar'] ?>">
    <link rel="stylesheet" href="<?= $base ?>assets/css/topbar.css?v=<?= $cssVersions['topbar'] ?>">
    <link rel="stylesheet" href="<?= $base ?>assets/css/empty-states.css?v=<?= $cssVersions['empty-states'] ?>">
    <link rel="stylesheet" href="<?= $base ?>assets/css/transitions.css?v=<?= $cssVersions['transitions'] ?>">
    <link rel="stylesheet" href="<?= $base ?>assets/css/page-tabs.css?v=<?= $cssVersions['page-tabs'] ?>">

    <!-- Page-specific CSS -->
    <?php if ($pageCssVersion > 0): ?>
    <link rel="stylesheet" href="<?= $base ?>assets/css/pages/<?= e($current_page) ?>.css?v=<?= $pageCssVersion ?>">
    <?php endif; ?>

    <!-- Global Afaq glass/network theme -->
    <link rel="stylesheet" href="<?= $base ?>assets/css/afaq-global-theme.css?v=<?= @filemtime(__DIR__ . '/../assets/css/afaq-global-theme.css') ?: time() ?>">

    <style>
        body {
            font-family: Vazirmatn, Tahoma, sans-serif;
            background-color: var(--bs-body-bg);
        }
    </style>
</head>
<body>
<canvas id="network-bg" aria-hidden="true"></canvas>
<?php if (function_exists('isLoggedIn') && isLoggedIn()): ?>

<div class="sb-backdrop" id="sbBackdrop"></div>

<!-- ═══════════════════════════════════════════════════════════
     Sidebar
═══════════════════════════════════════════════════════════ -->
<aside class="sidebar" id="mainSidebar">
    <div class="sb-brand">
        <div class="sb-brand-logo">
            <i class="bi bi-journal-bookmark-fill"></i>
        </div>
        <div class="sb-brand-text">
            <span class="sb-brand-name"><?= e(function_exists('siteName') ? siteName() : SITE_NAME) ?></span>
        </div>
        <button type="button" class="sb-toggle" id="sbToggle" title="جمع کردن">
            <i class="bi bi-chevron-right"></i>
        </button>
    </div>

    <nav class="sb-nav">
        <div class="sb-group">
            <div class="sb-group-label">اصلی</div>
            <a class="sb-link <?= ($current_page ?? '') === 'dashboard' ? 'active' : '' ?>" href="<?= $base ?>index.php">
                <i class="bi bi-house-door"></i>
                <span><?= $t('dashboard', 'داشبورد') ?></span>
            </a>
            <?php if ($can('calendar')): ?>
            <a class="sb-link <?= ($current_page ?? '') === 'calendar' ? 'active' : '' ?>" href="<?= $base ?>calendar.php">
                <i class="bi bi-calendar3"></i>
                <span><?= $t('calendar', 'تقویم') ?></span>
            </a>
            <?php endif; ?>
            <?php if ($can('events')): ?>
            <a class="sb-link <?= ($current_page ?? '') === 'events' ? 'active' : '' ?>" href="<?= $base ?>events.php">
                <i class="bi bi-calendar-event"></i>
                <span>رویدادها</span>
            </a>
            <?php endif; ?>
            <a class="sb-link <?= ($current_page ?? '') === 'everything' ? 'active' : '' ?>" href="<?= $base ?>everything.php">
                <i class="bi bi-collection"></i>
                <span>همه‌چیز</span>
            </a>
        </div>

        <div class="sb-group">
            <div class="sb-group-label">روزانه</div>
            <?php if ($can('todos')): ?>
            <a class="sb-link <?= ($current_page ?? '') === 'todos' ? 'active' : '' ?>" href="<?= $base ?>todos.php">
                <i class="bi bi-check2-square"></i>
                <span><?= $t('todos', 'کارها') ?></span>
            </a>
            <?php endif; ?>
            <?php if ($can('notes')): ?>
            <a class="sb-link <?= ($current_page ?? '') === 'notes' ? 'active' : '' ?>" href="<?= $base ?>notes.php">
                <i class="bi bi-journal-text"></i>
                <span><?= $t('notes', 'یادداشت‌ها') ?></span>
            </a>
            <?php endif; ?>
            <?php if ($can('reminders')): ?>
            <a class="sb-link <?= ($current_page ?? '') === 'reminders' ? 'active' : '' ?>" href="<?= $base ?>reminders.php">
                <i class="bi bi-bell"></i>
                <span><?= $t('reminders', 'یادآورها') ?></span>
            </a>
            <?php endif; ?>
            <?php if ($can('habits')): ?>
            <a class="sb-link <?= ($current_page ?? '') === 'habits' ? 'active' : '' ?>" href="<?= $base ?>habits.php">
                <i class="bi bi-check-circle"></i>
                <span><?= $t('habits', 'عادت‌ها') ?></span>
            </a>
            <?php endif; ?>
            <?php if ($can('todos') || $can('reminders') || $can('events') || $can('notes') || $can('habits')): ?>
            <a class="sb-link <?= ($current_page ?? '') === 'trash' ? 'active' : '' ?>" href="<?= $base ?>trash.php">
                <i class="bi bi-trash3"></i>
                <span>سطل زباله</span>
            </a>
            <?php endif; ?>
        </div>
    </nav>

    <div class="sb-footer">
        <span class="sb-footer-info">© <?= jdate('Y') ?></span>
    </div>
</aside>

<!-- ═══════════════════════════════════════════════════════════
     Main wrapper
═══════════════════════════════════════════════════════════ -->
<main class="main-wrapper" id="mainWrapper">

    <!-- Topbar -->
    <div class="topbar">
        <button type="button" class="topbar-menu-toggle" id="sbMobileToggle">
            <i class="bi bi-list"></i>
        </button>

        <a href="<?= $base ?>search.php" class="topbar-search">
            <i class="bi bi-search"></i>
            <span>جستجو...</span>
            <kbd>Ctrl+K</kbd>
        </a>

        <div class="topbar-actions">
            <button type="button" class="topbar-icon-btn" id="themeToggle" title="تغییر تم">
                <i class="bi bi-moon-stars"></i>
            </button>

            <?php if (!empty($activeLanguages) && count($activeLanguages) > 1): ?>
            <div class="dropdown">
                <button type="button" class="topbar-icon-btn" data-bs-toggle="dropdown" title="تغییر زبان">
                    <i class="bi bi-globe2"></i>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <?php foreach ($activeLanguages as $l): ?>
                        <li>
                            <a class="dropdown-item <?= $lang === $l['code'] ? 'active' : '' ?>"
                               href="?set_lang=<?= e($l['code']) ?>">
                                <?= e($l['native_name']) ?>
                                <?php if ($lang === $l['code']): ?>
                                    <i class="bi bi-check2 ms-1"></i>
                                <?php endif; ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <div class="dropdown">
                <button type="button" class="topbar-user" data-bs-toggle="dropdown">
                    <div class="topbar-avatar"><?= e($userInitial) ?></div>
                    <span class="topbar-username"><?= e($_SESSION['username'] ?? '') ?></span>
                    <i class="bi bi-chevron-down topbar-caret"></i>
                </button>
                <ul class="dropdown-menu dropdown-menu-end topbar-user-menu">
                    <li class="topbar-user-header">
                        <div class="topbar-avatar"><?= e($userInitial) ?></div>
                        <div class="topbar-user-header-info">
                            <div class="topbar-user-header-name"><?= e($_SESSION['username'] ?? '') ?></div>
                            <div class="topbar-user-header-role">
                                <?php if ($isAdminUser): ?>
                                    <i class="bi bi-shield-fill"></i> ادمین
                                <?php else: ?>
                                    <i class="bi bi-person-fill"></i> کاربر
                                <?php endif; ?>
                            </div>
                        </div>
                    </li>
                    <li><a class="dropdown-item" href="<?= $base ?>profile.php"><i class="bi bi-person-circle me-2"></i> پروفایل</a></li>
                    <li><a class="dropdown-item" href="<?= $base ?>settings.php"><i class="bi bi-gear me-2"></i> تنظیمات من</a></li>
                    <li><a class="dropdown-item" href="<?= $base ?>contacts.php"><i class="bi bi-people me-2"></i> مخاطبین</a></li>
                    <li><a class="dropdown-item" href="<?= $base ?>backup.php"><i class="bi bi-download me-2"></i> پشتیبان‌گیری</a></li>
                    <?php if ($isAdminUser): ?>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item" href="<?= $adminBase ?>index.php"><i class="bi bi-speedometer2 me-2"></i> پنل مدیریت</a></li>
                    <?php endif; ?>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <form method="post" action="<?= $base ?>logout.php" class="m-0">
                            <?= csrfField() ?>
                            <button type="submit" class="dropdown-item text-danger w-100 text-start border-0 bg-transparent">
                                <i class="bi bi-box-arrow-right me-2"></i> خروج
                            </button>
                        </form>
                    </li>
                </ul>
            </div>
        </div>
    </div>

    <!-- Content -->
    <div class="container-fluid p-4 flex-grow-1">
<?php endif; ?>

<script>
document.addEventListener('keydown', function(e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        var searchLink = document.querySelector('.topbar-search');
        if (searchLink) searchLink.click();
    }
});
</script>