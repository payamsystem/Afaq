<?php
declare(strict_types=1);

use App\Core\Kernel;
use App\Core\ModuleManager;

require_once dirname(__DIR__) . '/app/Core/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');

if (!class_exists('Auth') || !class_exists('Permission') || !class_exists('Csrf')) {
    http_response_code(500);
    exit('کلاس‌های امنیتی بارگذاری نشده‌اند. تنظیمات bootstrap را بررسی کنید.');
}

Auth::requireLogin();
Permission::require('مدیریت ماژول‌ها');

if (!isset($pdo) || !$pdo instanceof PDO) {
    http_response_code(500);
    exit('اتصال پایگاه داده برقرار نیست.');
}

$kernel = Kernel::boot($pdo);
$manager = new ModuleManager($kernel);

$message = '';
$messageType = 'success';

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::verify($_POST['_csrf_token'] ?? null)) {
        http_response_code(419);
        exit('درخواست نامعتبر است. صفحه را تازه‌سازی کنید.');
    }

    $action = (string)($_POST['action'] ?? '');
    $module = strtolower(trim((string)($_POST['module'] ?? '')));

    try {
        switch ($action) {
            case 'enable':
                $result = $manager->enable($module);
                $message = $result ? 'ماژول فعال شد.' : 'فعال‌سازی ناموفق بود.';
                break;

            case 'disable':
                $result = $manager->disable($module);
                $message = $result ? 'ماژول غیرفعال شد.' : 'غیرفعال‌سازی ناموفق بود.';
                break;

            case 'reload':
                $result = $manager->reload($module);
                $message = $result ? 'ماژول بارگذاری مجدد شد.' : 'بارگذاری مجدد ناموفق بود.';
                break;

            case 'reload_all':
                $result = $manager->reloadAll();
                $message = $result ? 'تمام ماژول‌ها بارگذاری مجدد شدند.' : 'بارگذاری مجدد ناموفق بود.';
                break;

            default:
                throw new RuntimeException('عملیات نامعتبر است.');
        }

        if (!$result) {
            $messageType = 'error';
        }
    } catch (Throwable $exception) {
        $message = $exception->getMessage();
        $messageType = 'error';
    }
}

$modules = $manager->all();
$summary = $manager->summary();
$history = $manager->history(50);
$errors = $manager->errors();

?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>مدیریت ماژول‌ها | FCS</title>
<style>
*{box-sizing:border-box}
body{margin:0;padding:25px;background:#f4f6fa;color:#202938;font-family:Tahoma,Arial,sans-serif;line-height:1.8}
.container{max-width:1200px;margin:auto}
.header{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:15px;margin-bottom:25px}
h1{font-size:24px;margin:0}
h2{font-size:18px;margin:0 0 15px}
.panel,.stat{background:#fff;border:1px solid #e5e9f0;border-radius:12px;padding:20px;margin-bottom:22px}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:22px}
.stat{margin:0}
.stat strong{display:block;font-size:27px}
.stat span{color:#667085;font-size:13px}
table{width:100%;border-collapse:collapse;min-width:750px}
th,td{padding:12px 10px;text-align:right;border-bottom:1px solid #edf0f4;font-size:13px}
th{background:#f8fafc;color:#475467}
.table-wrap{overflow-x:auto}
.status{display:inline-block;padding:3px 9px;border-radius:20px;font-size:12px;background:#eef2f6}
.status.ACTIVE{background:#dcfce7;color:#166534}
.status.DISABLED{background:#f1f5f9;color:#475569}
.status.FAILED,.status.DEPENDENCY_FAILED,.status.NOT_FOUND{background:#fee2e2;color:#991b1b}
button{border:0;border-radius:7px;padding:7px 12px;margin:2px;cursor:pointer;font-family:inherit;font-size:12px}
.btn-green{background:#15803d;color:white}
.btn-red{background:#dc2626;color:white}
.btn-blue{background:#2563eb;color:white}
.message{padding:12px 16px;border-radius:8px;margin-bottom:20px;background:#dcfce7;color:#166534}
.message.error{background:#fee2e2;color:#991b1b}
.actions{white-space:nowrap}
.empty{color:#98a2b3;text-align:center;padding:20px}
@media(max-width:600px){body{padding:12px}.panel{padding:13px}h1{font-size:20px}}
</style>
<link rel="stylesheet" href="../assets/css/afaq-global-theme.css?v=<?= @filemtime(__DIR__ . '/../assets/css/afaq-global-theme.css') ?: time() ?>">
</head>
<body class="afaq-global-theme">
<canvas id="network-bg" aria-hidden="true"></canvas>
<div class="container">

<div class="header">
    <div>
        <h1>مدیریت ماژول‌ها</h1>
        <div style="color:#667085;font-size:13px">مدیریت چرخه عمر اجزای سیستم FCS</div>
    </div>
    <form method="post">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="reload_all">
        <button class="btn-blue" type="submit">بارگذاری مجدد همه</button>
    </form>
</div>

<?php if ($message !== ''): ?>
<div class="message <?= $messageType === 'error' ? 'error' : '' ?>">
    <?= e($message) ?>
</div>
<?php endif; ?>

<div class="stats">
    <div class="stat"><strong><?= (int)$summary['total'] ?></strong><span>کل ماژول‌ها</span></div>
    <div class="stat"><strong><?= (int)$summary['active'] ?></strong><span>فعال</span></div>
    <div class="stat"><strong><?= (int)$summary['disabled'] ?></strong><span>غیرفعال</span></div>
    <div class="stat"><strong><?= (int)$summary['loaded'] ?></strong><span>بارگذاری‌شده</span></div>
    <div class="stat"><strong><?= (int)$summary['failed'] ?></strong><span>دارای خطا</span></div>
</div>

<section class="panel">
<h2>ماژول‌های سیستم</h2>
<div class="table-wrap">
<table>
<thead>
<tr>
<th>نام</th><th>نسخه</th><th>وضعیت</th><th>بارگذاری</th><th>وابستگی‌ها</th><th>عملیات</th>
</tr>
</thead>
<tbody>
<?php foreach ($modules as $name => $item): ?>
<tr>
<td><strong><?= e($name) ?></strong></td>
<td><?= e($item['version'] ?? '-') ?></td>
<td><span class="status <?= e($item['status'] ?? '') ?>"><?= e($item['status'] ?? 'UNKNOWN') ?></span></td>
<td><?= !empty($item['loaded']) ? 'بله' : 'خیر' ?></td>
<td><?= e(implode(', ', $item['dependencies'] ?? []) ?: 'بدون وابستگی') ?></td>
<td class="actions">
<?php if (!empty($item['enabled'])): ?>
<form method="post" style="display:inline">
<?= Csrf::field() ?>
<input type="hidden" name="action" value="disable">
<input type="hidden" name="module" value="<?= e($name) ?>">
<button class="btn-red" type="submit" onclick="return confirm('ماژول غیرفعال شود؟')">غیرفعال</button>
</form>
<?php else: ?>
<form method="post" style="display:inline">
<?= Csrf::field() ?>
<input type="hidden" name="action" value="enable">
<input type="hidden" name="module" value="<?= e($name) ?>">
<button class="btn-green" type="submit">فعال‌سازی</button>
</form>
<?php endif; ?>
<form method="post" style="display:inline">
<?= Csrf::field() ?>
<input type="hidden" name="action" value="reload">
<input type="hidden" name="module" value="<?= e($name) ?>">
<button class="btn-blue" type="submit">بارگذاری مجدد</button>
</form>
</td>
</tr>
<?php if (!empty($item['error'])): ?>
<tr><td colspan="6" style="color:#b42318">خطا: <?= e($item['error']) ?></td></tr>
<?php endif; ?>
<?php endforeach; ?>
<?php if (empty($modules)): ?>
<tr><td colspan="6" class="empty">ماژولی ثبت نشده است.</td></tr>
<?php endif; ?>
</tbody>
</table>
</div>
</section>

<section class="panel">
<h2>تاریخچه عملیات</h2>
<div class="table-wrap">
<table>
<thead><tr><th>ماژول</th><th>عملیات</th><th>نتیجه</th><th>جزئیات</th><th>کاربر</th><th>زمان</th></tr></thead>
<tbody>
<?php foreach ($history as $log): ?>
<tr>
<td><?= e($log['module_name'] ?? '-') ?></td>
<td><?= e($log['action'] ?? '-') ?></td>
<td><?= e($log['status'] ?? '-') ?></td>
<td><?= e($log['details'] ?? '-') ?></td>
<td><?= e($log['performed_by'] ?? '-') ?></td>
<td><?= e($log['created_at'] ?? '-') ?></td>
</tr>
<?php endforeach; ?>
<?php if (empty($history)): ?>
<tr><td colspan="6" class="empty">هنوز سابقه‌ای ثبت نشده است.</td></tr>
<?php endif; ?>
</tbody>
</table>
</div>
</section>

<?php if (!empty($errors)): ?>
<section class="panel">
<h2 style="color:#b42318">خطاهای سیستم</h2>
<pre style="white-space:pre-wrap;direction:ltr;text-align:left"><?= e(print_r($errors, true)) ?></pre>
</section>
<?php endif; ?>

</div>
<script src="../auth-network.js?v=3" defer></script>
</body>
</html>
