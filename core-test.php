<?php
declare(strict_types=1);

use App\Core\Kernel;

require_once __DIR__ . '/app/Core/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');

echo '<pre style="direction:ltr;text-align:left;">';

try {
    // Database
    if (!isset($pdo) || !$pdo instanceof PDO) {
        throw new RuntimeException('PDO connection not available.');
    }

    echo "DATABASE: OK\n\n";

    // Boot Kernel
    $kernel = Kernel::boot($pdo);

    echo "KERNEL: OK\n\n";

    // Reload Notes
    echo "RELOAD NOTES\n";

    $reloadResult = $kernel->reloadModule('notes');

    echo 'Result: ';
    var_export($reloadResult);
    echo "\n\n";

    // Database logs
    echo "RECENT DATABASE LOGS\n";

    $logs = $kernel->moduleLifecycleHistory(10);

    if (empty($logs)) {
        echo "No logs found.\n";
    } else {
        print_r($logs);
    }

    echo "\n\n";

    // Module health
    echo "MODULE HEALTH\n";
    print_r($kernel->moduleHealth());

    echo "\n\n";

    // Module errors
    echo "MODULE ERRORS\n";
    print_r($kernel->moduleErrors());

    echo "\n\n";

    // Database table verification
    echo "DATABASE LOG COUNT\n";

    $stmt = $pdo->query(
        'SELECT COUNT(*) FROM system_module_logs'
    );

    echo $stmt->fetchColumn() . "\n\n";

    echo "TEST COMPLETED\n";

} catch (Throwable $e) {
    echo "TEST FAILED\n";
    echo $e->getMessage() . "\n";
    echo $e->getFile() . ':' . $e->getLine() . "\n";

    error_log(
        '[FCS CORE TEST] ' .
        $e->getMessage()
    );
}

echo '</pre>';
