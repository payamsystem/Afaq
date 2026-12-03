<?php
declare(strict_types=1);

use App\Core\Kernel;
use App\Core\ModuleManager;

require_once __DIR__ . '/app/Core/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');

echo '<pre style="direction:ltr;text-align:left;">';

try {
    $kernel = Kernel::boot($pdo);

    $manager = new ModuleManager($kernel);

    echo "MODULE MANAGER: OK\n\n";

    echo "SUMMARY\n";
    print_r($manager->summary());

    echo "\nALL MODULES\n";
    print_r($manager->all());

    echo "\nRECENT HISTORY\n";
    print_r($manager->history(10));

    echo "\nERRORS\n";
    print_r($manager->errors());

    echo "\nTEST COMPLETED";

} catch (Throwable $e) {
    echo "TEST FAILED\n";
    echo $e->getMessage() . "\n";
    echo $e->getFile() . ':' . $e->getLine();
}

echo '</pre>';
