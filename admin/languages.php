<?php
require_once __DIR__ . '/../config.php';
requireAdmin();

$current_page = 'admin_languages';
$page_title = 'مدیریت زبان‌ها';
$message = '';
$error = '';

// ═══════════════════════════════════════════════════════════
// POST
// ═══════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrf()) {
        http_response_code(403);
        exit('درخواست نامعتبر است.');
    }

    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    // ─── حذف ───
    if ($action === 'delete') {
        $stmt = $pdo->prepare("SELECT code, is_default FROM languages WHERE id = ?");
        $stmt->execute([$id]);
        $lang = $stmt->fetch();

        if (!$lang) {
            $error = 'زبان یافت نشد.';
        } elseif ($lang['is_default']) {
            $error = 'زبان پیش‌فرض را نمی‌توان حذف کرد.';
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM translations WHERE lang_code = ?")->execute([$lang['code']]);
                $pdo->prepare("DELETE FROM languages WHERE id = ?")->execute([$id]);
                $pdo->commit();
                $message = 'زبان و ترجمه‌های آن حذف شد.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'خطا در حذف زبان.';
            }
        }
    }

    // ─── toggle ───
    if ($action === 'toggle') {
        $stmt = $pdo->prepare("SELECT is_default FROM languages WHERE id = ?");
        $stmt->execute([$id]);
        $isDefault = $stmt->fetchColumn();

        if ($isDefault) {
            $error = 'زبان پیش‌فرض را نمی‌توان غیرفعال کرد.';
        } else {
            $pdo->prepare("UPDATE languages SET is_active = NOT is_active WHERE id = ?")->execute([$id]);
            $message = 'وضعیت زبان تغییر کرد.';
        }
    }

    // ─── تنظیم پیش‌فرض ───
    if ($action === 'default') {
        $check = $pdo->prepare("SELECT code FROM languages WHERE id = ?");
        $check->execute([$id]);
        $code = $check->fetchColumn();

        if (!$code) {
            $error = 'زبان یافت نشد.';
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->exec("UPDATE languages SET is_default = 0");
                $pdo->prepare("UPDATE languages SET is_default = 1, is_active = 1 WHERE id = ?")->execute([$id]);
                $pdo->commit();
                setSetting('default_language', $code);
                $message = 'زبان پیش‌فرض تغییر کرد.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'خطا در تغییر زبان پیش‌فرض.';
            }
        }
    }

    // ─── افزودن / ویرایش ───
    if ($action === 'add' || $action === 'edit') {
        $code = trim(strtolower($_POST['code'] ?? ''));
        $name = trim($_POST['name'] ?? '');
        $native_name = trim($_POST['native_name'] ?? '');
        $direction = $_POST['direction'] ?? 'rtl';
        $is_active = isset($_POST['is_active']) ? 1 : 0;

        if (!$code || !$name || !$native_name) {
            $error = 'کد، نام و نام بومی الزامی است.';
        } elseif (!preg_match('/^[a-z]{2,5}$/', $code)) {
            $error = 'کد زبان باید ۲ تا ۵ حرف انگلیسی باشد.';
        } elseif (!in_array($direction, ['rtl', 'ltr'], true)) {
            $error = 'جهت نوشتار نامعتبر است.';
        } else {
            if ($action === 'edit') {
                $stmt = $pdo->prepare("SELECT is_default FROM languages WHERE id = ?");
                $stmt->execute([$id]);
                if ($stmt->fetchColumn() && !$is_active) {
                    $error = 'زبان پیش‌فرض را نمی‌توان غیرفعال کرد.';
                    $is_active = 1;
                }
            }

            if (!$error) {
                if ($action === 'add') {
                    $check = $pdo->prepare("SELECT id FROM languages WHERE code = ?");
                    $check->execute([$code]);
                    if ($check->fetch()) {
                        $error = 'این کد زبان قبلاً وجود دارد.';
                    } else {
                        $pdo->prepare("INSERT INTO languages (code, name, native_name, direction, is_active) VALUES (?,?,?,?,?)")
                            ->execute([$code, $name, $native_name, $direction, $is_active]);
                        $message = 'زبان جدید اضافه شد.';
                    }
                } else {
                    $pdo->prepare("UPDATE languages SET name=?, native_name=?, direction=?, is_active=? WHERE id=?")
                        ->execute([$name, $native_name, $direction, $is_active, $id]);
                    $message = 'زبان ویرایش شد.';
                }
            }
        }
    }
}

// ═══════════════════════════════════════════════════════════
// خواندن
// ═══════════════════════════════════════════════════════════
$languages = $pdo->query("SELECT * FROM languages ORDER BY is_default DESC, name")->fetchAll();

// آمار ترجمه
$translationCounts = [];
$rows = $pdo->query("SELECT lang_code, COUNT(*) as cnt FROM translations GROUP BY lang_code")->fetchAll();
foreach ($rows as $r) {
    $translationCounts[$r['lang_code']] = (int)$r['cnt'];
}

$countAll = count($languages);
$countActive = 0;
$countDefault = 0;
$totalTranslations = 0;
foreach ($languages as $l) {
    if ($l['is_active']) $countActive++;
    if ($l['is_default']) $countDefault++;
    $totalTranslations += $translationCounts[$l['code']] ?? 0;
}

$edit_lang = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM languages WHERE id = ?");
    $stmt->execute([(int)$_GET['edit']]);
    $edit_lang = $stmt->fetch();
}

// ─── helper: پرچم/آیکون بر اساس کد زبان ───
function langFlag(string $code): string {
    return match($code) {
        'fa' => '🇮🇷',
        'en' => '🇬🇧',
        'ar' => '🇸🇦',
        'tr' => '🇹🇷',
        'de' => '🇩🇪',
        'fr' => '🇫🇷',
        'es' => '🇪🇸',
        'ru' => '🇷🇺',
        'zh' => '🇨🇳',
        'ja' => '🇯🇵',
        'hi' => '🇮🇳',
        'ur' => '🇵🇰',
        'ku' => '🏴',
        'az' => '🇦🇿',
        default => '🌐',
    };
}

require_once __DIR__ . '/../includes/header.php';
?>

<style>
/* ═══════════════════════════════════════════════════════════
   Admin languages page
   ═══════════════════════════════════════════════════════════ */
.al-header {
    background: linear-gradient(135deg, #0d6efd 0%, #0dcaf0 100%);
    border-radius: 20px;
    padding: 2rem;
    color: #fff;
    margin-bottom: 1.5rem;
    position: relative;
    overflow: hidden;
}
.al-header::before {
    content: '';
    position: absolute;
    top: -100px; right: -100px;
    width: 300px; height: 300px;
    background: radial-gradient(circle, rgba(255,255,255,.15), transparent 70%);
    border-radius: 50%;
    pointer-events: none;
}
.al-header h4 { color: #fff; font-weight: 800; margin: 0; }
.al-header p { color: rgba(255,255,255,.85); margin: .25rem 0 0; font-size: .9rem; }
.al-header .al-add-btn {
    background: rgba(255,255,255,.2);
    backdrop-filter: blur(10px);
    border: 1px solid rgba(255,255,255,.3);
    color: #fff;
    padding: .65rem 1.25rem;
    border-radius: 12px;
    font-weight: 600;
    text-decoration: none;
    transition: all .2s;
    display: inline-flex;
    align-items: center;
    gap: .5rem;
    cursor: pointer;
    font-family: inherit;
    font-size: .9rem;
}
.al-header .al-add-btn:hover { background: rgba(255,255,255,.3); color: #fff; transform: translateY(-2px); }

/* Stat cards */
.al-stat .card {
    border-radius: 16px;
    transition: all .2s;
}
.al-stat .card:hover { transform: translateY(-3px); box-shadow: 0 8px 24px rgba(0,0,0,.08); }
.al-stat .stat-icon {
    width: 44px; height: 44px; border-radius: 12px;
    display: inline-flex; align-items: center; justify-content: center;
    font-size: 1.3rem; color: #fff;
    box-shadow: 0 4px 12px rgba(0,0,0,.15);
}
.al-stat .stat-icon.primary { background: linear-gradient(135deg, #0d6efd, #0b5ed7); }
.al-stat .stat-icon.success { background: linear-gradient(135deg, #198754, #157347); }
.al-stat .stat-icon.warning { background: linear-gradient(135deg, #ffc107, #f0ad00); color: #333; }
.al-stat .stat-icon.info    { background: linear-gradient(135deg, #0dcaf0, #0aa2c0); }
.al-stat .stat-number { font-size: 1.75rem; font-weight: 800; margin: .5rem 0 0; }

/* Language card */
.al-card {
    background: var(--ds-surface);
    border: 1px solid var(--ds-border);
    border-radius: 16px;
    padding: 1.25rem;
    height: 100%;
    display: flex;
    flex-direction: column;
    transition: all .2s;
    position: relative;
    overflow: hidden;
}
.al-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 12px 32px rgba(0,0,0,.08);
    border-color: var(--ds-primary);
}
.al-card.is-default {
    background: linear-gradient(135deg, rgba(255,193,7,.05), rgba(13,110,253,.03));
    border-color: rgba(255,193,7,.4);
}
[data-bs-theme="dark"] .al-card.is-default {
    background: linear-gradient(135deg, rgba(255,193,7,.12), rgba(13,110,253,.08));
}
.al-card.is-default::before {
    content: '';
    position: absolute;
    top: 0; right: 0;
    width: 6px;
    height: 100%;
    background: linear-gradient(180deg, #ffc107, #f0ad00);
}
.al-card.is-inactive {
    opacity: .65;
}

/* Card header */
.al-card-header {
    display: flex;
    align-items: center;
    gap: .75rem;
    margin-bottom: 1rem;
}

.al-flag {
    width: 52px;
    height: 52px;
    border-radius: 14px;
    background: var(--ds-bg);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.75rem;
    flex-shrink: 0;
    border: 2px solid var(--ds-border);
    position: relative;
}
.al-card.is-default .al-flag {
    border-color: #ffc107;
    background: rgba(255,193,7,.1);
}

.al-info { flex: 1; min-width: 0; }
.al-native {
    font-size: 1.15rem;
    font-weight: 800;
    color: var(--ds-text);
    margin: 0 0 .15rem;
    word-break: break-word;
    display: flex;
    align-items: center;
    gap: .4rem;
    flex-wrap: wrap;
}
.al-name {
    font-size: .8rem;
    color: var(--ds-text-muted);
    margin: 0;
}

/* Badges */
.al-badge {
    display: inline-flex;
    align-items: center;
    gap: .3rem;
    padding: .2rem .6rem;
    border-radius: 100px;
    font-size: .7rem;
    font-weight: 700;
    flex-shrink: 0;
}
.al-badge.default {
    background: linear-gradient(135deg, #ffc107, #f0ad00);
    color: #333;
    box-shadow: 0 2px 6px rgba(255,193,7,.4);
}

/* Meta row */
.al-meta {
    display: flex;
    flex-wrap: wrap;
    gap: .5rem;
    margin-bottom: 1rem;
    font-size: .78rem;
    color: var(--ds-text-muted);
}
.al-meta .item {
    display: inline-flex;
    align-items: center;
    gap: .3rem;
    padding: .2rem .55rem;
    background: var(--ds-bg);
    border-radius: 6px;
    font-weight: 500;
}
.al-meta .item.badge-success {
    background: rgba(25,135,84,.12);
    color: #198754;
}
.al-meta .item.badge-secondary {
    background: rgba(108,117,125,.1);
    color: #6c757d;
}
.al-meta .item code {
    background: transparent;
    padding: 0;
    font-size: .72rem;
}

/* Actions */
.al-actions {
    display: flex;
    gap: .35rem;
    padding-top: .75rem;
    border-top: 1px solid var(--ds-border);
    flex-wrap: wrap;
}

/* Toggle switch */
.al-toggle-switch {
    position: relative;
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    cursor: pointer;
    padding: .35rem .65rem;
    border-radius: 8px;
    border: 1px solid var(--ds-border);
    background: var(--ds-surface);
    transition: all .2s;
    font-size: .78rem;
    font-weight: 600;
    color: var(--ds-text-muted);
}
.al-toggle-switch:hover {
    border-color: var(--ds-primary);
    color: var(--ds-primary);
}
.al-toggle-switch.on {
    background: rgba(25,135,84,.1);
    border-color: rgba(25,135,84,.3);
    color: #198754;
}

/* Empty */
.al-empty {
    text-align: center;
    padding: 4rem 1.5rem;
    background: var(--ds-surface);
    border: 2px dashed var(--ds-border);
    border-radius: 16px;
}
.al-empty i {
    font-size: 4rem;
    display: block;
    margin-bottom: 1rem;
    color: var(--ds-text-muted);
    opacity: .3;
}
.al-empty h5 { font-weight: 700; margin-bottom: .5rem; }
.al-empty p { color: var(--ds-text-muted); margin-bottom: 1.5rem; }

@media (max-width: 768px) {
    .al-header { padding: 1.5rem; }
    .al-header h4 { font-size: 1.15rem; }
    .al-header .al-add-btn { width: 100%; justify-content: center; }
    .al-stat .stat-number { font-size: 1.4rem; }
    .al-flag { width: 44px; height: 44px; font-size: 1.5rem; }
    .al-native { font-size: 1rem; }
}
</style>

<!-- ═══════════════════════════════════════════════════════════
     Header
═══════════════════════════════════════════════════════════ -->
<div class="al-header">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h4><i class="bi bi-translate me-2"></i> مدیریت زبان‌ها</h4>
            <p>مدیریت زبان‌های فعال و جهت نوشتار</p>
        </div>
        <a href="languages.php" class="al-add-btn">
            <i class="bi bi-plus-lg"></i> زبان جدید
        </a>
    </div>
</div>

<?php if ($message): ?>
    <div class="alert alert-success alert-dismissible fade show">
        <i class="bi bi-check-circle-fill me-2"></i>
        <?= e($message) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show">
        <i class="bi bi-exclamation-triangle-fill me-2"></i>
        <?= e($error) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Stat cards
═══════════════════════════════════════════════════════════ -->
<div class="row g-2 mb-4">
    <div class="col-6 col-md-3">
        <div class="al-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon primary mx-auto"><i class="bi bi-translate"></i></div>
                    <div class="stat-number text-primary"><?= $countAll ?></div>
                    <small class="text-muted">کل زبان‌ها</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="al-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon success mx-auto"><i class="bi bi-check-circle"></i></div>
                    <div class="stat-number text-success"><?= $countActive ?></div>
                    <small class="text-muted">فعال</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="al-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon warning mx-auto"><i class="bi bi-star-fill"></i></div>
                    <div class="stat-number text-warning"><?= $countDefault ?></div>
                    <small class="text-muted">پیش‌فرض</small>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="al-stat">
            <div class="card h-100">
                <div class="card-body text-center py-3">
                    <div class="stat-icon info mx-auto"><i class="bi bi-card-text"></i></div>
                    <div class="stat-number text-info"><?= number_format($totalTranslations) ?></div>
                    <small class="text-muted">کل ترجمه‌ها</small>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════
     Languages grid
═══════════════════════════════════════════════════════════ -->
<?php if (empty($languages)): ?>
    <div class="al-empty">
        <i class="bi bi-translate"></i>
        <h5>هنوز زبانی ثبت نشده</h5>
        <p>اولین زبان رو اضافه کن.</p>
        <a href="languages.php" class="btn btn-primary">
            <i class="bi bi-plus-lg"></i> افزودن زبان
        </a>
    </div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($languages as $l):
            $tCount = $translationCounts[$l['code']] ?? 0;
            $isDefault = (bool)$l['is_default'];
            $isActive = (bool)$l['is_active'];

            $classes = 'al-card';
            if ($isDefault) $classes .= ' is-default';
            if (!$isActive) $classes .= ' is-inactive';
        ?>
            <div class="col-md-6 col-lg-4">
                <div class="<?= $classes ?>">
                    <div class="al-card-header">
                        <div class="al-flag"><?= langFlag($l['code']) ?></div>
                        <div class="al-info">
                            <h5 class="al-native">
                                <?= e($l['native_name']) ?>
                                <?php if ($isDefault): ?>
                                    <span class="al-badge default">
                                        <i class="bi bi-star-fill"></i> پیش‌فرض
                                    </span>
                                <?php endif; ?>
                            </h5>
                            <p class="al-name"><?= e($l['name']) ?></p>
                        </div>
                    </div>

                    <div class="al-meta">
                        <span class="item">
                            <i class="bi bi-code"></i>
                            <code><?= e($l['code']) ?></code>
                        </span>
                        <span class="item">
                            <i class="bi bi-<?= $l['direction'] === 'rtl' ? 'text-right' : 'text-left' ?>"></i>
                            <?= $l['direction'] === 'rtl' ? 'راست‌چین' : 'چپ‌چین' ?>
                        </span>
                        <a href="translations.php?lang=<?= e($l['code']) ?>" class="item text-decoration-none" style="color:inherit;">
                            <i class="bi bi-card-text"></i>
                            <?= number_format($tCount) ?> ترجمه
                        </a>
                        <span class="item <?= $isActive ? 'badge-success' : 'badge-secondary' ?>">
                            <i class="bi bi-<?= $isActive ? 'check-circle-fill' : 'pause-circle' ?>"></i>
                            <?= $isActive ? 'فعال' : 'غیرفعال' ?>
                        </span>
                    </div>

                    <div class="al-actions">
                        <a href="translations.php?lang=<?= e($l['code']) ?>" class="btn btn-sm btn-outline-info" title="ترجمه‌ها">
                            <i class="bi bi-card-text"></i>
                        </a>
                        <a href="?edit=<?= $l['id'] ?>" class="btn btn-sm btn-outline-primary" title="ویرایش">
                            <i class="bi bi-pencil"></i>
                        </a>

                        <?php if (!$isDefault): ?>
                            <form method="POST" class="d-inline">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="id" value="<?= $l['id'] ?>">
                                <button type="submit" class="al-toggle-switch <?= $isActive ? 'on' : '' ?>">
                                    <i class="bi bi-<?= $isActive ? 'toggle-on' : 'toggle-off' ?>"></i>
                                    <?= $isActive ? 'فعال' : 'غیرفعال' ?>
                                </button>
                            </form>

                            <form method="POST" class="d-inline">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="default">
                                <input type="hidden" name="id" value="<?= $l['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-warning" title="تنظیم به‌عنوان پیش‌فرض">
                                    <i class="bi bi-star"></i>
                                </button>
                            </form>

                            <form method="POST" class="d-inline"
                                  onsubmit="return confirm('زبان «<?= e($l['native_name']) ?>» و تمام ترجمه‌های آن حذف شوند؟')">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $l['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     Modal
═══════════════════════════════════════════════════════════ -->
<div class="modal fade" id="langModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="<?= $edit_lang ? 'edit' : 'add' ?>">
                <input type="hidden" name="id" value="<?= $edit_lang['id'] ?? 0 ?>">

                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="bi bi-translate me-1"></i>
                        <?= $edit_lang ? 'ویرایش زبان' : 'زبان جدید' ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label">کد زبان *</label>
                            <input type="text" name="code" class="form-control" required maxlength="5"
                                   value="<?= e($edit_lang['code'] ?? '') ?>"
                                   placeholder="fa"
                                   <?= $edit_lang ? 'readonly' : '' ?>>
                            <small class="text-muted">۲ تا ۵ حرف انگلیسی</small>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label">نام انگلیسی *</label>
                            <input type="text" name="name" class="form-control" required
                                   value="<?= e($edit_lang['name'] ?? '') ?>"
                                   placeholder="Persian">
                        </div>
                        <div class="col-12">
                            <label class="form-label">نام بومی *</label>
                            <input type="text" name="native_name" class="form-control" required
                                   value="<?= e($edit_lang['native_name'] ?? '') ?>"
                                   placeholder="فارسی">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">جهت نوشتار</label>
                            <select name="direction" class="form-select">
                                <option value="rtl" <?= ($edit_lang['direction'] ?? 'rtl') === 'rtl' ? 'selected' : '' ?>>
                                    راست به چپ (RTL)
                                </option>
                                <option value="ltr" <?= ($edit_lang['direction'] ?? '') === 'ltr' ? 'selected' : '' ?>>
                                    چپ به راست (LTR)
                                </option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">وضعیت</label>
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" name="is_active" id="is_active"
                                       <?= ($edit_lang['is_active'] ?? 1) ? 'checked' : '' ?>
                                       <?= ($edit_lang && $edit_lang['is_default']) ? 'disabled' : '' ?>>
                                <label class="form-check-label" for="is_active">
                                    <?= ($edit_lang && $edit_lang['is_default']) ? 'زبان پیش‌فرض (همیشه فعال)' : 'فعال' ?>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check2"></i> ذخیره
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($edit_lang): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    new bootstrap.Modal(document.getElementById('langModal')).show();
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>