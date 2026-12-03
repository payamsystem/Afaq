<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use RuntimeException;

final class MigrationRepository
{
    private const TABLE = 'system_migrations';

    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * ایجاد جدول ثبت Migrationها.
     *
     * فقط در زمان راه‌اندازی صریح MigrationManager فراخوانی شود.
     */
    public function ensureTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `migration_id` VARCHAR(190) NOT NULL,
                `module` VARCHAR(100) NOT NULL DEFAULT 'core',
                `version` VARCHAR(50) NOT NULL,
                `description` VARCHAR(255) DEFAULT NULL,
                `checksum` CHAR(64) NOT NULL,
                `status` ENUM(
                    'pending',
                    'running',
                    'completed',
                    'failed',
                    'rolled_back'
                ) NOT NULL DEFAULT 'pending',
                `started_at` DATETIME DEFAULT NULL,
                `completed_at` DATETIME DEFAULT NULL,
                `execution_time_ms` BIGINT UNSIGNED DEFAULT NULL,
                `error_message` TEXT DEFAULT NULL,
                `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
                `executed_by` INT UNSIGNED DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL
                    DEFAULT CURRENT_TIMESTAMP
                    ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_migration_module_id`
                    (`module`, `migration_id`),
                KEY `idx_migration_status` (`status`),
                KEY `idx_migration_module` (`module`),
                KEY `idx_migration_version` (`version`)
            ) ENGINE=InnoDB
              DEFAULT CHARSET=utf8mb4
              COLLATE=utf8mb4_unicode_ci
        ";

        $this->pdo->exec($sql);
    }

    /**
     * بررسی وجود Migration.
     */
    public function exists(
        string $module,
        string $migrationId
    ): bool {
        return $this->find($module, $migrationId) !== null;
    }

    /**
     * یافتن یک Migration.
     */
    public function find(
        string $module,
        string $migrationId
    ): ?array {
        $module = $this->validateModule($module);
        $migrationId = $this->validateMigrationId($migrationId);

        $stmt = $this->pdo->prepare(
            "SELECT *
             FROM `" . self::TABLE . "`
             WHERE module = :module
               AND migration_id = :migration_id
             LIMIT 1"
        );

        $stmt->execute([
            'module' => $module,
            'migration_id' => $migrationId,
        ]);

        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ?: null;
    }

    /**
     * ثبت Migration جدید در وضعیت pending.
     */
    public function record(
        string $module,
        MigrationInterface $migration,
        string $checksum
    ): void {
        $module = $this->validateModule($module);

        $migrationId = $this->validateMigrationId(
            $migration->getId()
        );

        $checksum = $this->validateChecksum($checksum);

        $version = trim($migration->getVersion());

        if (
            $version === ''
            || strlen($version) > 50
            || !preg_match(
                '/\A[A-Za-z0-9][A-Za-z0-9._+-]*\z/',
                $version
            )
        ) {
            throw new RuntimeException(
                'Invalid migration version.'
            );
        }

        $description = trim($migration->getDescription());

        if (
            $description === ''
            || $this->stringLength($description) > 255
        ) {
            throw new RuntimeException(
                'Invalid migration description.'
            );
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO `" . self::TABLE . "`
            (
                module,
                migration_id,
                version,
                description,
                checksum,
                status
            )
            VALUES
            (
                :module,
                :migration_id,
                :version,
                :description,
                :checksum,
                'pending'
            )"
        );

        $stmt->execute([
            'module' => $module,
            'migration_id' => $migrationId,
            'version' => $version,
            'description' => $description,
            'checksum' => $checksum,
        ]);
    }

    /**
     * انتقال pending به running.
     */
    public function markRunning(
        string $module,
        string $migrationId
    ): void {
        $module = $this->validateModule($module);
        $migrationId = $this->validateMigrationId($migrationId);

        $stmt = $this->pdo->prepare(
            "UPDATE `" . self::TABLE . "`
             SET status = 'running',
                 started_at = NOW(),
                 completed_at = NULL,
                 execution_time_ms = NULL,
                 error_message = NULL,
                 attempts = attempts + 1
             WHERE module = :module
               AND migration_id = :migration_id
               AND status = 'pending'"
        );

        $stmt->execute([
            'module' => $module,
            'migration_id' => $migrationId,
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Migration could not enter running state.'
            );
        }
    }

    /**
     * انتقال running به completed.
     */
    public function markCompleted(
        string $module,
        string $migrationId,
        int $executionTimeMs
    ): void {
        $module = $this->validateModule($module);
        $migrationId = $this->validateMigrationId($migrationId);

        if ($executionTimeMs < 0) {
            throw new RuntimeException(
                'Invalid migration execution time.'
            );
        }

        $stmt = $this->pdo->prepare(
            "UPDATE `" . self::TABLE . "`
             SET status = 'completed',
                 completed_at = NOW(),
                 execution_time_ms = :execution_time,
                 error_message = NULL
             WHERE module = :module
               AND migration_id = :migration_id
               AND status = 'running'"
        );

        $stmt->execute([
            'execution_time' => $executionTimeMs,
            'module' => $module,
            'migration_id' => $migrationId,
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Migration completion could not be recorded.'
            );
        }
    }

    /**
     * انتقال running به failed.
     *
     * وضعیت completed و rolled_back قابل تغییر نیست.
     */
    public function markFailed(
        string $module,
        string $migrationId,
        string $error
    ): void {
        $module = $this->validateModule($module);
        $migrationId = $this->validateMigrationId($migrationId);

        $stmt = $this->pdo->prepare(
            "UPDATE `" . self::TABLE . "`
             SET status = 'failed',
                 error_message = :error
             WHERE module = :module
               AND migration_id = :migration_id
               AND status = 'running'"
        );

        $stmt->execute([
            'error' => $this->normalizeError($error),
            'module' => $module,
            'migration_id' => $migrationId,
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Migration failure could not be recorded.'
            );
        }
    }

    /**
     * ثبت خطای Rollback بدون تغییر وضعیت Migration اصلی.
     */
    public function recordRollbackFailure(
        string $module,
        string $migrationId,
        string $error
    ): void {
        $module = $this->validateModule($module);
        $migrationId = $this->validateMigrationId($migrationId);

        $normalizedError = $this->normalizeError(
            'Rollback failed: ' . $error
        );

        $stmt = $this->pdo->prepare(
            "UPDATE `" . self::TABLE . "`
             SET error_message = :error
             WHERE module = :module
               AND migration_id = :migration_id
               AND status = 'completed'"
        );

        $stmt->execute([
            'error' => $normalizedError,
            'module' => $module,
            'migration_id' => $migrationId,
        ]);

        if ($stmt->rowCount() === 1) {
            return;
        }

        /*
         * در MySQL ممکن است UPDATE بدون تغییر مقدار،
         * rowCount برابر صفر برگرداند.
         * بنابراین وضعیت واقعی رکورد بررسی می‌شود.
         */
        $check = $this->pdo->prepare(
            "SELECT status, error_message
             FROM `" . self::TABLE . "`
             WHERE module = :module
               AND migration_id = :migration_id
             LIMIT 1"
        );

        $check->execute([
            'module' => $module,
            'migration_id' => $migrationId,
        ]);

        $record = $check->fetch(PDO::FETCH_ASSOC);

        if (
            !$record
            || $record['status'] !== 'completed'
            || (string) ($record['error_message'] ?? '')
                !== $normalizedError
        ) {
            throw new RuntimeException(
                'Rollback failure could not be recorded.'
            );
        }
    }

    /**
     * انتقال completed به rolled_back.
     */
    public function markRolledBack(
        string $module,
        string $migrationId
    ): void {
        $module = $this->validateModule($module);
        $migrationId = $this->validateMigrationId($migrationId);

        $stmt = $this->pdo->prepare(
            "UPDATE `" . self::TABLE . "`
             SET status = 'rolled_back',
                 error_message = NULL
             WHERE module = :module
               AND migration_id = :migration_id
               AND status = 'completed'"
        );

        $stmt->execute([
            'module' => $module,
            'migration_id' => $migrationId,
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Migration rollback state could not be recorded.'
            );
        }
    }

    /**
     * آماده‌سازی Migration شکست‌خورده یا Rollback‌شده برای Retry.
     *
     * این متد Migration را اجرا نمی‌کند.
     */
    public function prepareRetry(
        string $module,
        string $migrationId,
        string $expectedChecksum
    ): void {
        $module = $this->validateModule($module);
        $migrationId = $this->validateMigrationId($migrationId);
        $expectedChecksum = $this->validateChecksum(
            $expectedChecksum
        );

        $migration = $this->find($module, $migrationId);

        if ($migration === null) {
            throw new RuntimeException(
                'Migration record not found.'
            );
        }

        $status = (string) ($migration['status'] ?? '');

        if (!in_array(
            $status,
            ['failed', 'rolled_back'],
            true
        )) {
            throw new RuntimeException(
                'Only failed or rolled-back migrations '
                . 'can be prepared for retry.'
            );
        }

        $storedChecksum = strtolower(
            (string) ($migration['checksum'] ?? '')
        );

        if (
            !preg_match('/\A[a-f0-9]{64}\z/', $storedChecksum)
            || !hash_equals(
                $storedChecksum,
                $expectedChecksum
            )
        ) {
            throw new RuntimeException(
                'Migration checksum mismatch. Manual review required.'
            );
        }

        $stmt = $this->pdo->prepare(
            "UPDATE `" . self::TABLE . "`
             SET status = 'pending',
                 started_at = NULL,
                 completed_at = NULL,
                 execution_time_ms = NULL,
                 error_message = NULL
             WHERE module = :module
               AND migration_id = :migration_id
               AND status IN ('failed', 'rolled_back')
               AND checksum = :checksum"
        );

        $stmt->execute([
            'module' => $module,
            'migration_id' => $migrationId,
            'checksum' => $expectedChecksum,
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Migration retry preparation failed.'
            );
        }
    }

    /**
     * دریافت همه Migrationها.
     */
    public function all(?string $module = null): array
    {
        if ($module !== null) {
            $module = $this->validateModule($module);

            $stmt = $this->pdo->prepare(
                "SELECT *
                 FROM `" . self::TABLE . "`
                 WHERE module = :module
                 ORDER BY id ASC"
            );

            $stmt->execute([
                'module' => $module,
            ]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return $this->pdo
            ->query(
                "SELECT *
                 FROM `" . self::TABLE . "`
                 ORDER BY id ASC"
            )
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * دریافت Migrationهای در انتظار.
     */
    public function pending(?string $module = null): array
    {
        $sql = "SELECT *
                FROM `" . self::TABLE . "`
                WHERE status = 'pending'";

        $params = [];

        if ($module !== null) {
            $module = $this->validateModule($module);

            $sql .= ' AND module = :module';
            $params['module'] = $module;
        }

        $sql .= ' ORDER BY id ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * حذف سوابق Migration ممنوع است.
     */
    public function delete(
        string $module,
        string $migrationId
    ): void {
        throw new RuntimeException(
            'Deleting migration history is prohibited.'
        );
    }

    /**
     * اعتبارسنجی نام ماژول.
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
                'Invalid module identifier.'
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
                'Invalid migration identifier.'
            );
        }

        return $migrationId;
    }

    /**
     * اعتبارسنجی و یکسان‌سازی SHA-256 checksum.
     */
    private function validateChecksum(string $checksum): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/i', $checksum)) {
            throw new RuntimeException(
                'Invalid migration checksum.'
            );
        }

        return strtolower($checksum);
    }

    /**
     * محدودسازی پیام خطا برای ستون TEXT.
     */
    private function normalizeError(string $error): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($error, 0, 60000, 'UTF-8');
        }

        return substr($error, 0, 60000);
    }

    /**
     * محاسبه طول رشته بر اساس تعداد کاراکتر.
     */
    private function stringLength(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        $count = preg_match_all('/./us', $value);

        return $count === false ? strlen($value) : $count;
    }
}
