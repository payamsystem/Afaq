<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/Core/bootstrap.php';

Auth::requireLogin();
Permission::require('مدیریت ماژول‌ها');

$root = dirname(__DIR__);
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$checks = [
    'Kernel'        => 'App\\Core\\Kernel',
    'ModuleManager' => 'App\\Core\\ModuleManager',
    'ModuleRegistry'=> 'ModuleRegistry',
    'ModuleInterface' => 'App\\Core\\Contracts\\ModuleInterface',
];

$tables = [];
try {
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $tables[] = (string)$table;
    }
} catch (Throwable $e) {
    $tableError = $e->getMessage();
}

$importantTables = [
    'users', 'roles', 'permissions', 'role_permissions',
    'user_roles', 'organizations', 'organization_roles',
    'system_modules', 'system_module_logs',
    'user_sessions', 'user_devices', 'login_attempts'
];

$moduleDirs = glob($root . '/app/Modules/*', GLOB_ONLYDIR) ?: [];

?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>بررسی سلامت FCS</title>
<style>
body{font-family:Tahoma,Arial;background:#f4f6fa;padding:25px;color:#222}
main{max-width:900px;margin:auto;background:white;padding:25px;border-radius:12px}
h2{margin-top:28px;border-bottom:1px solid #ddd;padding-bottom:10px}
table{width:100%;border-collapse:collapse}
td,th{padding:10px;border-bottom:1px solid #eee;text-align:right}
.ok{color:green;font-weight:bold}.bad{color:#c62828;font-weight:bold}
small{color:#777}
</style>
<link rel="stylesheet" href="../assets/css/afaq-global-theme.css?v=<?= @filemtime(__DIR__ . '/../assets/css/afaq-global-theme.css') ?: time() ?>">
</head>
<body class="afaq-global-theme">
<canvas id="network-bg" aria-hidden="true"></canvas>
<main>
<h1>گزارش بررسی سلامت FCS</h1>
<p>این گزارش فقط اطلاعات را می‌خواند و هیچ تغییری در سیستم ایجاد نمی‌کند.</p>

<h2>۱. محیط اجرا</h2>
<table>
<tr><th>مورد</th><th>مقدار</th></tr>
<tr><td>PHP</td><td><?= $h(PHP_VERSION) ?></td></tr>
<tr><td>پایگاه داده</td><td><?= $h($pdo->query('SELECT VERSION()')->fetchColumn()) ?></td></tr>
<tr><td>مسیر پروژه</td><td><?= $h($root) ?></td></tr>
</table>

<h2>۲. کلاس‌های هسته</h2>
<table>
<tr><th>کلاس</th><th>وضعیت</th></tr>
<?php foreach ($checks as $name => $class): ?>
<tr>
<td><?= $h($name) ?></td>
<td class="<?= class_exists($class) ? 'ok' : 'bad' ?>">
<?= class_exists($class) ? 'موجود' : 'پیدا نشد' ?>
</td>
</tr>
<?php endforeach; ?>
</table>

<h2>۳. فایل‌ها و ماژول‌ها</h2>
<table>
<tr><th>ماژول</th><th>Module.php</th><th>کلاس بارگذاری‌پذیر</th></tr>
<?php foreach ($moduleDirs as $dir):
    $name = basename($dir);
    $class = "App\\Modules\\{$name}\\Module";
    $fileExists = is_file($dir . '/Module.php');
    $classExists = class_exists($class);
?>
<tr>
<td><?= $h($name) ?></td>
<td class="<?= $fileExists ? 'ok' : 'bad' ?>"><?= $fileExists ? 'موجود' : 'نیست' ?></td>
<td class="<?= $classExists ? 'ok' : 'bad' ?>"><?= $classExists ? 'بله' : 'خیر' ?></td>
</tr>
<?php endforeach; ?>
</table>

<h2>۴. جداول زیرساخت</h2>
<table>
<tr><th>جدول</th><th>وضعیت</th></tr>
<?php foreach ($importantTables as $table): ?>
<tr>
<td><?= $h($table) ?></td>
<td class="<?= in_array($table, $tables, true) ? 'ok' : 'bad' ?>">
<?= in_array($table, $tables, true) ? 'موجود' : 'وجود ندارد' ?>
</td>
</tr>
<?php endforeach; ?>
</table>

<h2>۵. ساختار جدول system_modules</h2>
<?php if (in_array('system_modules', $tables, true)): ?>
<table>
<tr><th>نام ستون</th><th>نوع</th></tr>
<?php foreach ($pdo->query('SHOW COLUMNS FROM system_modules')->fetchAll(PDO::FETCH_ASSOC) as $column): ?>
<tr>
<td><?= $h($column['Field']) ?></td>
<td><?= $h($column['Type']) ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php else: ?>
<p class="bad">جدول system_modules پیدا نشد.</p>
<?php endif; ?>

<h2>پایان بررسی</h2>
<p>گزارش با موفقیت تولید شد.</p>
</main>
<script src="../auth-network.js?v=3" defer></script>
</body>
</html>
