<?php
declare(strict_types=1);

namespace App\Core\Database\Tests;

use PDO;
use RuntimeException;
use Throwable;

final class DatabaseTestRunner
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * اجرای مجموعه تست‌های دیتابیس.
     *
     * این Runner هیچ Migration یا دستور DDL اجرا نمی‌کند.
     */
    public function run(): array
    {
        $suites = [
            'schema_comparator' => fn (): array =>
                $this->runSuite(
                    SchemaComparatorTest::class
                ),

            'schema_snapshotter' => fn (): array =>
                $this->runSuite(
                    SchemaSnapshotterTest::class,
                    [$this->pdo]
                ),

            'database_lock' => fn (): array =>
                $this->runSuite(
                    DatabaseLockTest::class
                ),
        ];

        $results = [];
        $total = 0;
        $passed = 0;
        $failed = 0;

        foreach ($suites as $name => $execute) {
            try {
                $result = $execute();

                $results[$name] = $result;

                $total += $result['total'];
                $passed += $result['passed'];
                $failed += $result['failed'];
            } catch (Throwable $exception) {
                $results[$name] = [
                    'success' => false,
                    'total' => 1,
                    'passed' => 0,
                    'failed' => 1,
                    'tests' => [
                        [
                            'name' => $name,
                            'success' => false,
                            'message' => $exception->getMessage(),
                        ],
                    ],
                ];

                $total++;
                $failed++;
            }
        }

        return [
            'success' => $failed === 0,
            'summary' => [
                'total' => $total,
                'passed' => $passed,
                'failed' => $failed,
            ],
            'environment' => [
                'php_version' => PHP_VERSION,
                'pdo_driver' => $this->getDriverName(),
            ],
            'suites' => $results,
        ];
    }

    /**
     * اجرای یک مجموعه تست.
     */
    private function runSuite(
        string $class,
        array $arguments = []
    ): array {
        if (!class_exists($class)) {
            throw new RuntimeException(
                "Test class not found: {$class}"
            );
        }

        $test = new $class(...$arguments);

        if (!method_exists($test, 'run')) {
            throw new RuntimeException(
                "Test class has no run() method: {$class}"
            );
        }

        $result = $test->run();

        if (!is_array($result)) {
            throw new RuntimeException(
                "Invalid test result: {$class}"
            );
        }

        foreach (['total', 'passed', 'failed'] as $key) {
            if (
                !isset($result[$key])
                || !is_int($result[$key])
                || $result[$key] < 0
            ) {
                throw new RuntimeException(
                    "Invalid test counter '{$key}': {$class}"
                );
            }
        }

        if (
            $result['passed'] + $result['failed']
            !== $result['total']
        ) {
            throw new RuntimeException(
                "Inconsistent test counters: {$class}"
            );
        }

        $result['success'] = $result['failed'] === 0;

        return $result;
    }

    /**
     * نام درایور PDO بدون نمایش اطلاعات اتصال.
     */
    private function getDriverName(): string
    {
        try {
            return (string) $this->pdo->getAttribute(
                PDO::ATTR_DRIVER_NAME
            );
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
