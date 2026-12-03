<?php
require_once __DIR__ . '/../config.php';
requireAdmin();

$current_page = 'admin_dashboard';
$page_title = 'پنل مدیریت';

// ═══════════════════════════════════════════════════════════
// آمار
// ═══════════════════════════════════════════════════════════
$stats = [];
$stats['users_total']   = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
$stats['users_active']  = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE is_active = 1")->fetchColumn();
$stats['users_pending'] = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE is_active = 0")->fetchColumn();
$stats['users_admin']   = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
$stats['groups']        = (int)$pdo->query("SELECT COUNT(*) FROM `groups`")->fetchColumn();
$stats['languages']     = (int)$pdo->query("SELECT COUNT(*) FROM languages WHERE is_active = 1")->fetchColumn();

// آمار محتوا
$stats['items_total'] = (int)$pdo->query("SELECT COUNT(*) FROM items")->fetchColumn();
$stats['items_tasks'] = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE item_type='task'")->fetchColumn();
$stats['items_notes'] = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE item_type='note'")->fetchColumn();
$stats['items_events'] = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE item_type='event'")->fetchColumn();
$stats['items_habits'] = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE item_type='habit'")->fetchColumn();
$stats['contacts'] = (int)$pdo->query("SELECT COUNT(*) FROM contacts")->fetchColumn();

// کاربران اخیر
$recent_users = $pdo->query("
    SELECT id, username, email, full_name, is_active, role, created_at
    FROM users
    ORDER BY id DESC
    LIMIT 8
")->fetchAll();

// ─── وضعیت سیستم ───
$systemInfo = [
    'php_version' => PHP_VERSION,
    'db_version'  => 'MariaDB ' . $pdo->query("SELECT VERSION()")->fetchColumn(),
    'server'      => $_SERVER['SERVER_SOFTWARE'] ?? 'نامشخص',
    'disk_free'   => null,
    'disk_total'  => null,
];

if (function_exists('disk_free_space')) {
    $free = @disk_free_space(__DIR__);
    $total = @disk_total_space(__DIR__);
    if ($free !== false && $total !== false && $total > 0) {
        $systemInfo['disk_free'] = $free;
        $systemInfo['disk_total'] = $total;
    }
}

function formatBytes(int $bytes): string {
    if ($bytes >= 1073741824) return round($bytes / 1073741824, 1) . ' GB';
    if ($bytes >= 1048576)    return round($bytes / 1048576, 1) . ' MB';
    if ($bytes >= 1024)       return round($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
}

function userInitial(string $name): string {
    $name = trim($name);
    return $name === '' ? '?' : mb_strtoupper(mb_substr($name, 0, 1));
}

function avatarColor(string $name): string {
    $colors = ['primary', 'success', 'warning', 'info', 'danger', 'secondary', 'purple', 'pink', 'teal', 'orange'];
    return $colors[abs(crc32($name)) % count($colors)];
}

require_once __DIR__ . '/../includes/header.php';
?>

<!-- ═══════════════════════════════════════════════════════════
     Header
═══════════════════════════════════════════════════════════ -->
<div class="ad-header">
    <h4><i class="bi bi-speedometer2 me-2"></i> پنل مدیریت</h4>
    <p>مدیریت کاربران، گروه‌ها، زبان‌ها و تنظیمات سیستم</p>
    <div class="badge-admin">
        <i class="bi bi-shield-check"></i>
        خوش آمدی، <?= e($_SESSION['username'] ?? '') ?>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     User stats
═══════════════════════════════════════════════════════════ -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <a href="users.php" class="text-decoration-none text-body">
            <div class="ad-stat">
                <div class="card">
                    <div class="card-body text-center py-3">
                        <div class="stat-icon primary mx-auto">
                            <i class="bi bi-people-fill"></i>
                        </div>
                        <div class="stat-number text-primary"><?= $stats['users_total'] ?></div>
                        <div class="stat-label">کل کاربران</div>
                    </div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="users.php" class="text-decoration-none text-body">
            <div class="ad-stat">
                <div class="card">
                    <div class="card-body text-center py-3">
                        <div class="stat-icon success mx-auto">
                            <i class="bi bi-person-check"></i>
                        </div>
                        <div class="stat-number text-success"><?= $stats['users_active'] ?></div>
                        <div class="stat-label">فعال</div>
                    </div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <a href="users.php" class="text-decoration-none text-body">
            <div class="ad-stat">
                <div class="card">
                    <div class="card-body text-center py-3">
                        <div class="stat-icon warning mx-auto">
                            <i class="bi bi-person-dash"></i>
                        </div>
                        <div class="stat-number text-warning"><?= $stats['users_pending'] ?></div>
                        <div class="stat-label">در انتظار تأیید</div>
                    </div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-3">
        <div class="ad-stat">
            <div class="card">
                <div class="card-body text-center py-3">
                    <div class="stat-icon danger mx-auto">
                        <i class="bi bi-shield-check"></i>
                    </div>
                    <div class="stat-number text-danger"><?= $stats['users_admin'] ?></div>
                    <div class="stat-label">ادمین‌ها</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Main grid
═══════════════════════════════════════════════════════════ -->
<div class="row g-4">

    <!-- کاربران اخیر -->
    <div class="col-lg-7">
        <div class="ad-card">
            <div class="ad-card-header">
                <h6><i class="bi bi-people text-primary"></i> کاربران اخیر</h6>
                <a href="users.php" class="btn btn-sm btn-outline-primary">
                    همه <i class="bi bi-arrow-left"></i>
                </a>
            </div>

            <div class="ad-card-body">
                <?php if (empty($recent_users)): ?>
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-people fs-1 d-block mb-2 opacity-25"></i>
                        هنوز کاربری ثبت‌نام نکرده.
                    </div>
                <?php else: ?>
                    <?php foreach ($recent_users as $u):
                        $displayName = $u['full_name'] ?: $u['username'];
                        $avColor = avatarColor($displayName);
                    ?>
                        <div class="ad-user-row">
                            <div class="ad-user-avatar <?= $avColor ?>">
                                <?= e(userInitial($displayName)) ?>
                            </div>

                            <div class="ad-user-info">
                                <div class="ad-user-name">
                                    <?= e($displayName) ?>

                                    <?php if ($u['role'] === 'admin'): ?>
                                        <span class="badge bg-danger ms-1" style="font-size:.65rem;">
                                            ادمین
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <div class="ad-user-email">
                                    <?= e($u['email'] ?: '@' . $u['username']) ?>
                                </div>
                            </div>

                            <div class="text-end">
                                <?php if ($u['is_active']): ?>
                                    <span class="badge bg-success">فعال</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">غیرفعال</span>
                                <?php endif; ?>

                                <div style="font-size:.72rem; color:var(--ds-text-muted); margin-top:3px;">
                                    <?= formatDate($u['created_at']) ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- مدیریت سیستم -->
    <div class="col-lg-5">
        <div class="ad-card">
            <div class="ad-card-header">
                <h6>
                    <i class="bi bi-gear text-primary"></i>
                    مدیریت سیستم
                </h6>
            </div>

            <div class="ad-card-body">

                <a href="modules.php"
                   class="ad-quick-item text-decoration-none">

                    <div class="ad-quick-icon settings">
                        <i class="bi bi-puzzle"></i>
                    </div>

                    <div class="ad-quick-info">
                        <div class="ad-quick-title">
                            مدیریت ماژول‌ها
                        </div>

                        <div class="ad-quick-desc">
                            فعال‌سازی، غیرفعال‌سازی و کنترل ماژول‌ها
                        </div>
                    </div>

                    <i class="bi bi-chevron-left ad-quick-arrow"></i>
                </a>

            </div>
        </div>
    </div>

</div>

   
<!-- دسترسی سریع -->
<div class="col-lg-5">
    <div class="ad-card">
        <div class="ad-card-header">
            <h6><i class="bi bi-lightning-charge text-warning"></i> دسترسی سریع</h6>
        </div>

        <div class="ad-card-body">

            <a href="users.php" class="ad-quick-item">
                <div class="ad-quick-icon users">
                    <i class="bi bi-people-fill"></i>
                </div>
                <div class="ad-quick-info">
                    <div class="ad-quick-title">مدیریت کاربران</div>
                    <div class="ad-quick-desc"><?= $stats['users_total'] ?> کاربر</div>
                </div>
                <i class="bi bi-chevron-left ad-quick-arrow"></i>
            </a>

            <a href="groups.php" class="ad-quick-item">
                <div class="ad-quick-icon groups">
                    <i class="bi bi-collection"></i>
                </div>
                <div class="ad-quick-info">
                    <div class="ad-quick-title">مدیریت گروه‌ها</div>
                    <div class="ad-quick-desc"><?= $stats['groups'] ?> گروه</div>
                </div>
                <i class="bi bi-chevron-left ad-quick-arrow"></i>
            </a>

            <a href="languages.php" class="ad-quick-item">
                <div class="ad-quick-icon langs">
                    <i class="bi bi-translate"></i>
                </div>
                <div class="ad-quick-info">
                    <div class="ad-quick-title">مدیریت زبان‌ها</div>
                    <div class="ad-quick-desc"><?= $stats['languages'] ?> زبان فعال</div>
                </div>
                <i class="bi bi-chevron-left ad-quick-arrow"></i>
            </a>

            <a href="settings.php" class="ad-quick-item">
                <div class="ad-quick-icon settings">
                    <i class="bi bi-sliders"></i>
                </div>
                <div class="ad-quick-info">
                    <div class="ad-quick-title">تنظیمات سیستم</div>
                    <div class="ad-quick-desc">SMTP، زبان پیش‌فرض و ...</div>
                </div>
                <i class="bi bi-chevron-left ad-quick-arrow"></i>
            </a>

            <a href="modules.php" class="ad-quick-item">
                <div class="ad-quick-icon settings">
                    <i class="bi bi-puzzle"></i>
                </div>
                <div class="ad-quick-info">
                    <div class="ad-quick-title">مدیریت ماژول‌ها</div>
                    <div class="ad-quick-desc">کنترل و مدیریت ماژول‌های سیستم</div>
                </div>
                <i class="bi bi-chevron-left ad-quick-arrow"></i>
            </a>

        </div>
    </div>
</div>


    <!-- ─── محتوا به تفکیک ─── -->
    <div class="col-lg-6">
        <div class="ad-card">
            <div class="ad-card-header">
                <h6><i class="bi bi-pie-chart text-info"></i> محتوا به تفکیک</h6>
                <span class="badge bg-secondary"><?= $stats['items_total'] ?> کل</span>
            </div>
            <div class="ad-card-body">
                <div class="ad-breakdown">
                    <div class="ad-breakdown-row">
                        <div class="ad-breakdown-dot" style="background:#0d6efd"></div>
                        <span class="ad-breakdown-label">کارها</span>
                        <span class="ad-breakdown-value"><?= $stats['items_tasks'] ?></span>
                    </div>
                    <div class="ad-breakdown-row">
                        <div class="ad-breakdown-dot" style="background:#ffc107"></div>
                        <span class="ad-breakdown-label">یادداشت‌ها</span>
                        <span class="ad-breakdown-value"><?= $stats['items_notes'] ?></span>
                    </div>
                    <div class="ad-breakdown-row">
                        <div class="ad-breakdown-dot" style="background:#0dcaf0"></div>
                        <span class="ad-breakdown-label">رویدادها</span>
                        <span class="ad-breakdown-value"><?= $stats['items_events'] ?></span>
                    </div>
                    <div class="ad-breakdown-row">
                        <div class="ad-breakdown-dot" style="background:#198754"></div>
                        <span class="ad-breakdown-label">عادت‌ها</span>
                        <span class="ad-breakdown-value"><?= $stats['items_habits'] ?></span>
                    </div>
                    <div class="ad-breakdown-row">
                        <div class="ad-breakdown-dot" style="background:#6c757d"></div>
                        <span class="ad-breakdown-label">مخاطبین</span>
                        <span class="ad-breakdown-value"><?= $stats['contacts'] ?></span>
                    </div>
                </div>

                <?php if ($stats['items_total'] > 0): ?>
                    <div style="padding: 0 1.25rem 1rem;">
                        <div style="font-size:.78rem; color:var(--ds-text-muted); margin-bottom:.25rem;">
                            مجموع محتوا
                        </div>
                        <div class="ad-progress">
                            <div class="ad-progress-bar"
                                 style="width: 100%; background: linear-gradient(90deg, #0d6efd, #6c11c9);"></div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ─── وضعیت سیستم ─── -->
    <div class="col-lg-6">
        <div class="ad-card">
            <div class="ad-card-header">
                <h6><i class="bi bi-cpu text-success"></i> وضعیت سیستم</h6>
            </div>
            <div class="ad-card-body">
                <div class="ad-sys-row">
                    <span class="label"><i class="bi bi-code-slash"></i> PHP</span>
                    <span class="value"><?= e($systemInfo['php_version']) ?></span>
                </div>
                <div class="ad-sys-row">
                    <span class="label"><i class="bi bi-database"></i> دیتابیس</span>
                    <span class="value"><?= e($systemInfo['db_version']) ?></span>
                </div>
                <div class="ad-sys-row">
                    <span class="label"><i class="bi bi-server"></i> سرور</span>
                    <span class="value"><?= e($systemInfo['server']) ?></span>
                </div>
                <?php if ($systemInfo['disk_free'] !== null): ?>
                    <?php
                    $usedPercent = 100 - round(($systemInfo['disk_free'] / $systemInfo['disk_total']) * 100);
                    $usedColor = $usedPercent > 80 ? '#dc3545' : ($usedPercent > 60 ? '#ffc107' : '#198754');
                    ?>
                    <div class="ad-sys-row">
                        <span class="label"><i class="bi bi-hdd"></i> فضای دیسک</span>
                        <span class="value">
                            <?= formatBytes($systemInfo['disk_free']) ?> آزاد
                        </span>
                    </div>
                    <div style="padding: 0 1.25rem 1rem;">
                        <div style="font-size:.75rem; color:var(--ds-text-muted); display:flex; justify-content:space-between; margin-bottom:.25rem;">
                            <span>استفاده‌شده</span>
                            <span><?= $usedPercent ?>%</span>
                        </div>
                        <div class="ad-progress">
                            <div class="ad-progress-bar"
                                 style="width: <?= $usedPercent ?>%; background: <?= $usedColor ?>;"></div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>