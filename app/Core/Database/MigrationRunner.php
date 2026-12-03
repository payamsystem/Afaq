<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use RuntimeException;
use Throwable;

final class MigrationRunner
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly MigrationRepository $repository,
        private readonly BaselineVerifier $baselineVerifier,
        private readonly DatabaseLock $lock
    ) {
    }

    /**
     * اجرای یک Migration با کنترل Baseline و قفل سراسری.
     */
    public function run(
        string $module,
        MigrationInterface $migration,
        string $checksum
    ): array {
        $module = $this->validateModule($module);

        $migrationId = $this->validateMigrationId(
            $migration->getId()
        );

        $checksum = $this->validateChecksum($checksum);

        return $this->lock->synchronized(
            function () use (
                $module,
                $migration,
                $migrationId,
                $checksum
            ): array {
                /*
                 * Baseline فقط قبل از اولین Migration ثبت‌شده
                 * در کل سیستم بررسی می‌شود.
                 */
                if ($this->repository->all() === []) {
                    $this->baselineVerifier
                        ->assertReadyForFirstMigration();
                }

                $existing = $this->repository->find(
                    $module,
                    $migrationId
                );

                /*
                 * بررسی checksum و وضعیت Migration موجود.
                 */
                if ($existing !== null) {
                    $storedChecksum = (string) (
                        $existing['checksum'] ?? ''
                    );

                    if (
                        !preg_match('/\A[a-f0-9]{64}\z/i', $storedChecksum)
                        || !hash_equals(
                            strtolower($storedChecksum),
                            $checksum
                        )
                    ) {
                        throw new RuntimeException(
                            "Migration checksum changed: "
                            . "{$module}/{$migrationId}"
                        );
                    }

                    $status = (string) (
                        $existing['status'] ?? ''
                    );

                    if ($status === 'completed') {
                        return [
                            'status' => 'skipped',
                            'module' => $module,
                            'migration' => $migrationId,
                            'reason' => 'already_completed',
                        ];
                    }

                    if ($status !== 'pending') {
                        throw new RuntimeException(
                            'اجرای مجدد این Migration نیازمند '
                            . 'بازیابی صریح است. '
                            . "Status: {$status}; "
                            . "Migration: {$module}/{$migrationId}"
                        );
                    }
                } else {
                    $this->repository->record(
                        $module,
                        $migration,
                        $checksum
                    );
                }

                /*
                 * ثبت وضعیت running پیش از اجرای کد Migration.
                 */
                $this->repository->markRunning(
                    $module,
                    $migrationId
                );

                $startedAt = microtime(true);

                /*
                 * بخش اول: اجرای واقعی Migration.
                 *
                 * فقط خطای up باعث ثبت وضعیت failed می‌شود.
                 */
                try {
                    $migration->up($this->pdo);
                } catch (Throwable $exception) {
                    $this->recordExecutionFailure(
                        $module,
                        $migrationId,
                        $exception
                    );

                    throw new RuntimeException(
                        "Migration execution failed: "
                        . "{$module}/{$migrationId}. "
                        . $exception->getMessage(),
                        0,
                        $exception
                    );
                }

                $executionTime = (int) round(
                    (microtime(true) - $startedAt) * 1000
                );

                /*
                 * بخش دوم: ثبت موفقیت اجرای Migration.
                 *
                 * اگر این مرحله شکست بخورد، نباید وضعیت failed
                 * ثبت شود؛ چون up قبلاً با موفقیت اجرا شده است.
                 */
                try {
                    $this->repository->markCompleted(
                        $module,
                        $migrationId,
                        $executionTime
                    );
                } catch (Throwable $exception) {
                    throw new RuntimeException(
                        'Migration اجرا شد، اما ثبت وضعیت completed '
                        . 'ناموفق بود. وضعیت دیتابیس نیازمند بررسی است. '
                        . "Migration: {$module}/{$migrationId}",
                        0,
                        $exception
                    );
                }

                return [
                    'status' => 'completed',
                    'module' => $module,
                    'migration' => $migrationId,
                    'execution_time_ms' => $executionTime,
                ];
            }
        );
    }

    /**
     * بازگرداندن یک Migration تکمیل‌شده.
     */
    public function rollback(
        string $module,
        MigrationInterface $migration,
        string $checksum
    ): array {
        $module = $this->validateModule($module);

        $migrationId = $this->validateMigrationId(
            $migration->getId()
        );

        $checksum = $this->validateChecksum($checksum);

        return $this->lock->synchronized(
            function () use (
                $module,
                $migration,
                $migrationId,
                $checksum
            ): array {
                $existing = $this->repository->find(
                    $module,
                    $migrationId
                );

                if ($existing === null) {
                    throw new RuntimeException(
                        "Migration is not registered: "
                        . "{$module}/{$migrationId}"
                    );
                }

                $storedChecksum = (string) (
                    $existing['checksum'] ?? ''
                );

                if (
                    !preg_match('/\A[a-f0-9]{64}\z/i', $storedChecksum)
                    || !hash_equals(
                        strtolower($storedChecksum),
                        $checksum
                    )
                ) {
                    throw new RuntimeException(
                        "Migration checksum changed; "
                        . "rollback refused: {$module}/{$migrationId}"
                    );
                }

                $status = (string) (
                    $existing['status'] ?? ''
                );

                if ($status !== 'completed') {
                    throw new RuntimeException(
                        'فقط Migration با وضعیت completed '
                        . 'قابل Rollback است. '
                        . "Current status: {$status}"
                    );
                }

                /*
                 * بخش اول: اجرای واقعی Rollback.
                 *
                 * فقط خطای down به‌عنوان شکست Rollback ثبت می‌شود.
                 */
                try {
                    $migration->down($this->pdo);
                } catch (Throwable $exception) {
                    $this->recordRollbackFailure(
                        $module,
                        $migrationId,
                        $exception
                    );

                    throw new RuntimeException(
                        "Rollback execution failed: "
                        . "{$module}/{$migrationId}. "
                        . $exception->getMessage(),
                        0,
                        $exception
                    );
                }

                /*
                 * بخش دوم: ثبت وضعیت rolled_back.
                 *
                 * اگر ثبت وضعیت شکست بخورد، نباید خطای اجرای down
                 * ثبت شود؛ چون down قبلاً اجرا شده است.
                 */
                try {
                    $this->repository->markRolledBack(
                        $module,
                        $migrationId
                    );
                } catch (Throwable $exception) {
                    throw new RuntimeException(
                        'Rollback اجرا شد، اما ثبت وضعیت rolled_back '
                        . 'ناموفق بود. وضعیت دیتابیس نیازمند بررسی است. '
                        . "Migration: {$module}/{$migrationId}",
                        0,
                        $exception
                    );
                }

                return [
                    'status' => 'rolled_back',
                    'module' => $module,
                    'migration' => $migrationId,
                ];
            }
        );
    }

    /**
     * ثبت خطای اجرای Migration.
     */
    private function recordExecutionFailure(
        string $module,
        string $migrationId,
        Throwable $exception
    ): void {
        try {
            $this->repository->markFailed(
                $module,
                $migrationId,
                $exception->getMessage()
            );
        } catch (Throwable $loggingException) {
            error_log(
                'Migration execution failure could not be recorded. '
                . "Migration: {$module}/{$migrationId}. "
                . 'Original error: '
                . $exception->getMessage()
                . ' | Recording error: '
                . $loggingException->getMessage()
            );
        }
    }

    /**
     * ثبت خطای اجرای Rollback بدون تغییر وضعیت اصلی.
     */
    private function recordRollbackFailure(
        string $module,
        string $migrationId,
        Throwable $exception
    ): void {
        try {
            $this->repository->recordRollbackFailure(
                $module,
                $migrationId,
                $exception->getMessage()
            );
        } catch (Throwable $loggingException) {
            error_log(
                'Migration rollback failure could not be recorded. '
                . "Migration: {$module}/{$migrationId}. "
                . 'Original error: '
                . $exception->getMessage()
                . ' | Recording error: '
                . $loggingException->getMessage()
            );
        }
    }

    /**
     * اعتبارسنجی شناسه ماژول.
     */
    private function validateModule(string $module): string
    {
        $module = strtolower(trim($module));

        if (
            !preg_match(
                '/\A[a-z][a-z0-9_-]{0,99}\z/',
                $module
            )
        ) {
            throw new RuntimeException(
                'شناسه ماژول نامعتبر است.'
            );
        }

        return $module;
    }

    /**
     * اعتبارسنجی شناسه Migration.
     */
    private function validateMigrationId(
        string $migrationId
    ): string {
        $migrationId = trim($migrationId);

        if (
            $migrationId === ''
            || strlen($migrationId) > 190
            || !preg_match(
                '/\A[A-Za-z0-9][A-Za-z0-9._:-]*\z/',
                $migrationId
            )
        ) {
            throw new RuntimeException(
                'شناسه Migration نامعتبر است.'
            );
        }

        return $migrationId;
    }

    /**
     * اعتبارسنجی SHA-256 checksum.
     */
    private function validateChecksum(string $checksum): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/i', $checksum)) {
            throw new RuntimeException(
                'Checksum مهاجرت نامعتبر است.'
            );
        }

        return strtolower($checksum);
    }
}
