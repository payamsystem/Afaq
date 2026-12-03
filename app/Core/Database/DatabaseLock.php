<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use RuntimeException;
use Throwable;

final class DatabaseLock
{
    private const LOCK_NAME = 'fcs_migrations_global';
    private const DEFAULT_TIMEOUT = 30;
    private const MAX_TIMEOUT = 300;

    private bool $acquired = false;

    /**
     * تعداد تمام محدوده‌های synchronized فعال.
     */
    private int $scopeDepth = 0;

    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * دریافت قفل سراسری دیتابیس.
     */
    public function acquire(
        int $timeout = self::DEFAULT_TIMEOUT
    ): void {
        if ($this->acquired) {
            throw new RuntimeException(
                'این اتصال قبلاً قفل را دریافت کرده است.'
            );
        }

        $this->validateTimeout($timeout);

        $statement = $this->pdo->prepare(
            'SELECT GET_LOCK(:lock_name, :timeout)'
        );

        $statement->bindValue(
            ':lock_name',
            self::LOCK_NAME,
            PDO::PARAM_STR
        );

        $statement->bindValue(
            ':timeout',
            $timeout,
            PDO::PARAM_INT
        );

        $statement->execute();

        $result = $statement->fetchColumn();

        if (
            $result === false
            || $result === null
            || (string) $result !== '1'
        ) {
            throw new RuntimeException(
                'دریافت قفل سراسری دیتابیس ناموفق بود.'
            );
        }

        $this->acquired = true;
    }

    /**
     * آزادسازی قفل سراسری دیتابیس.
     */
    public function release(): void
    {
        if (!$this->acquired) {
            return;
        }

        if ($this->scopeDepth > 0) {
            throw new RuntimeException(
                'آزادسازی قفل در محدوده synchronized مجاز نیست.'
            );
        }

        $statement = $this->pdo->prepare(
            'SELECT RELEASE_LOCK(:lock_name)'
        );

        $statement->execute([
            'lock_name' => self::LOCK_NAME,
        ]);

        $result = $statement->fetchColumn();

        if (
            $result === false
            || $result === null
            || (string) $result !== '1'
        ) {
            throw new RuntimeException(
                'آزادسازی قفل سراسری دیتابیس ناموفق بود.'
            );
        }

        $this->acquired = false;
    }

    /**
     * بررسی وضعیت محلی قفل.
     */
    public function isAcquired(): bool
    {
        return $this->acquired;
    }

    /**
     * اجرای عملیات تحت قفل سراسری دیتابیس.
     *
     * تمام محدوده‌ها، اعم از بیرونی و داخلی،
     * در scopeDepth شمارش می‌شوند.
     *
     * فقط محدوده‌ای که قفل را دریافت کرده است
     * مسئول آزادسازی نهایی آن خواهد بود.
     */
    public function synchronized(
        callable $callback,
        int $timeout = self::DEFAULT_TIMEOUT
    ): mixed {
        $this->validateTimeout($timeout);

        $ownsLock = !$this->acquired;

        if ($ownsLock) {
            $this->acquire($timeout);
        }

        /*
         * هر محدوده، حتی محدوده مالک قفل،
         * باید در شمارنده ثبت شود.
         */
        $this->scopeDepth++;

        $result = null;
        $operationException = null;

        try {
            $result = $callback($this->pdo);
        } catch (Throwable $exception) {
            $operationException = $exception;
        } finally {
            $this->scopeDepth--;
        }

        /*
         * محدوده داخلی حق آزادسازی قفل را ندارد.
         */
        if (!$ownsLock) {
            if ($operationException !== null) {
                throw $operationException;
            }

            return $result;
        }

        /*
         * محدوده مالک فقط پس از خروج از تمام
         * محدوده‌های داخلی می‌تواند قفل را آزاد کند.
         */
        try {
            $this->release();
        } catch (Throwable $releaseException) {
            if ($operationException === null) {
                throw new RuntimeException(
                    'عملیات انجام شد، اما آزادسازی قفل دیتابیس ناموفق بود.',
                    0,
                    $releaseException
                );
            }

            error_log(
                'Database lock release failed after operation failure. '
                . 'Operation error: '
                . $operationException->getMessage()
                . ' | Release error: '
                . $releaseException->getMessage()
            );
        }

        if ($operationException !== null) {
            throw $operationException;
        }

        return $result;
    }

    /**
     * اعتبارسنجی مدت انتظار دریافت قفل.
     */
    private function validateTimeout(int $timeout): void
    {
        if (
            $timeout < 0
            || $timeout > self::MAX_TIMEOUT
        ) {
            throw new RuntimeException(
                'مدت انتظار قفل نامعتبر است.'
            );
        }
    }
}
