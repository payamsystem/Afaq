<?php
declare(strict_types=1);

require_once __DIR__ . '/app/Core/bootstrap.php';

echo '<pre>';

$checks = [
    'Kernel file' => file_exists(__DIR__ . '/app/Core/Kernel.php'),
    'ModuleManager file' => file_exists(__DIR__ . '/app/Core/ModuleManager.php'),
    'ModuleRegistry file' => file_exists(__DIR__ . '/app/Core/ModuleRegistry.php'),
    'ModuleInterface file' => file_exists(__DIR__ . '/app/Core/Contracts/ModuleInterface.php'),
    'ModuleInterface autoload' => interface_exists(\App\Core\Contracts\ModuleInterface::class),
];

require_once __DIR__ . '/app/Core/ModuleRegistry.php';

$checks['ModuleRegistry loaded'] = class_exists('ModuleRegistry');

foreach ($checks as $name => $status) {
    echo $name . ': ' . ($status ? 'OK' : 'FAILED') . PHP_EOL;
}

echo '</pre>';
