<?php
declare(strict_types=1);

namespace App\Core\Database\Tests;

use App\Core\Database\DatabaseLock;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

final class DatabaseLockTest
{
    public function run(): array
    {
        $results = [];

        // 1. دریافت موفق قفل
        $pdo = new FakeLockPDO([1]);
        $lock = new DatabaseLock($pdo);

        $lock->acquire();

        $results['acquire_success'] =
            $lock->isAcquired();

        // 2. جلوگیری از دریافت دوباره قفل
        try {
            $lock->acquire();
            $results['duplicate_acquire_rejected'] = false;
        } catch (RuntimeException) {
            $results['duplicate_acquire_rejected'] = true;
        }

        // 3. آزادسازی موفق
        $pdo->pushResult(1);
        $lock->release();

        $results['release_success'] =
            !$lock->isAcquired();

        // 4. دریافت ناموفق قفل
        $pdo = new FakeLockPDO([0]);
        $lock = new DatabaseLock($pdo);

        try {
            $lock->acquire();
            $results['acquire_failure_rejected'] = false;
        } catch (RuntimeException) {
            $results['acquire_failure_rejected'] =
                !$lock->isAcquired();
        }

        // 5. Timeout نامعتبر
        $pdo = new FakeLockPDO([]);
        $lock = new DatabaseLock($pdo);

        try {
            $lock->acquire(-1);
            $results['invalid_timeout_rejected'] = false;
        } catch (RuntimeException) {
            $results['invalid_timeout_rejected'] = true;
        }

        // 6. اجرای موفق تحت قفل
        $pdo = new FakeLockPDO([1, 1]);
        $lock = new DatabaseLock($pdo);

        $result = $lock->synchronized(
            static fn (PDO $connection): string => 'executed'
        );

        $results['synchronized_success'] =
            $result === 'executed'
            && !$lock->isAcquired();

        // 7. آزادسازی بعد از خطای عملیات
        $pdo = new FakeLockPDO([1, 1]);
        $lock = new DatabaseLock($pdo);

        try {
            $lock->synchronized(
                static function (): void {
                    throw new RuntimeException('operation_error');
                }
            );

            $results['release_after_operation_failure'] = false;
        } catch (RuntimeException $exception) {
            $results['release_after_operation_failure'] =
                $exception->getMessage() === 'operation_error'
                && !$lock->isAcquired();
        }

        // 8. حفظ خطای اصلی در صورت شکست آزادسازی
        $pdo = new FakeLockPDO([1, 0]);
        $lock = new DatabaseLock($pdo);

        try {
            $lock->synchronized(
                static function (): void {
                    throw new RuntimeException('original_error');
                }
            );

            $results['original_exception_preserved'] = false;
        } catch (RuntimeException $exception) {
            $results['original_exception_preserved'] =
                $exception->getMessage() === 'original_error'
                && $lock->isAcquired();
        }

        // 9. شکست آزادسازی بعد از عملیات موفق
        $pdo = new FakeLockPDO([1, 0]);
        $lock = new DatabaseLock($pdo);

        try {
            $lock->synchronized(
                static fn (): string => 'success'
            );

            $results['release_failure_reported'] = false;
        } catch (RuntimeException $exception) {
            $results['release_failure_reported'] =
                str_contains(
                    $exception->getMessage(),
                    'آزادسازی قفل'
                )
                && $lock->isAcquired();
        }

        // 10. قفل نباید بعد از شکست آزادسازی آزاد اعلام شود
        $results['lock_state_preserved_after_release_failure'] =
            isset($lock)
            && $lock->isAcquired();

        // 11. اجرای مجدد روی قفل نامطمئن باید رد شود
        try {
            $lock->acquire();
            $results['stale_lock_reacquire_rejected'] = false;
        } catch (RuntimeException) {
            $results['stale_lock_reacquire_rejected'] = true;
        }

        // 12. آزادسازی بدون دریافت قفل
        $pdo = new FakeLockPDO([]);
        $lock = new DatabaseLock($pdo);

        $lock->release();

        $results['release_without_acquire'] =
            !$lock->isAcquired()
            && $pdo->getExecutionCount() === 0;

        $passed = count(
            array_filter(
                $results,
                static fn ($value): bool => $value === true
            )
        );

        return [
            'total' => count($results),
            'passed' => $passed,
            'failed' => count($results) - $passed,
            'success' => $passed === count($results),
            'tests' => $results,
        ];
    }
}

/**
 * PDO شبیه‌سازی‌شده برای تست DatabaseLock.
 */
final class FakeLockPDO extends PDO
{
    private array $results;
    private int $executionCount = 0;

    public function __construct(array $results)
    {
        $this->results = array_values($results);
    }

    public function prepare(
        string $query,
        array $options = []
    ): PDOStatement|false {
        return new FakeLockPDOStatement($this);
    }

    public function pushResult(mixed $result): void
    {
        $this->results[] = $result;
    }

    public function nextResult(): mixed
    {
        if ($this->results === []) {
            throw new RuntimeException(
                'Fake PDO has no queued result.'
            );
        }

        return array_shift($this->results);
    }

    public function recordExecution(): void
    {
        $this->executionCount++;
    }

    public function getExecutionCount(): int
    {
        return $this->executionCount;
    }
}

final class FakeLockPDOStatement extends PDOStatement
{
    private mixed $result = null;

    public function __construct(
        private readonly FakeLockPDO $connection
    ) {
    }

    public function execute(?array $params = null): bool
    {
        $this->connection->recordExecution();
        $this->result = $this->connection->nextResult();

        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->result;
    }
}
