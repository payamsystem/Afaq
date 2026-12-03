<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use RuntimeException;

final class BaselineVerifier
{
    private const BASELINE_TABLE = 'system_schema_baselines';
    private const MIGRATION_TABLE = 'system_migrations';
    private const SUPPORTED_FORMAT_VERSION = 1;

    private readonly DatabaseLock $lock;
    private readonly SchemaComparator $comparator;

    public function __construct(
        private readonly PDO $pdo,
        private readonly BaselineManager $baselineManager,
        ?DatabaseLock $lock = null
    ) {
        $this->lock = $lock ?? new DatabaseLock($pdo);
        $this->comparator = new SchemaComparator();
    }

    /**
     * تأیید سلامت Baseline پیش از اولین Migration.
     */
    public function assertReadyForFirstMigration(): void
    {
        if ($this->lock->isAcquired()) {
            $this->verifyReadiness();
            return;
        }

        $this->lock->synchronized(function (): void {
            $this->verifyReadiness();
        });
    }

    /**
     * بررسی کامل آمادگی دیتابیس.
     */
    private function verifyReadiness(): void
    {
        $this->assertTableExists(self::BASELINE_TABLE);
        $this->assertTableExists(self::MIGRATION_TABLE);

        $databaseName = $this->getDatabaseName();

        $baseline = $this->baselineManager->get();

        if ($baseline === null) {
            throw new RuntimeException(
                'Baseline ثبت نشده است. اجرای Migration مجاز نیست.'
            );
        }

        if (
            !isset($baseline['database_name'])
            || !is_string($baseline['database_name'])
            || !hash_equals(
                $databaseName,
                $baseline['database_name']
            )
        ) {
            throw new RuntimeException(
                'Baseline متعلق به دیتابیس فعلی نیست.'
            );
        }

        if (
            (int) ($baseline['format_version'] ?? 0)
            !== self::SUPPORTED_FORMAT_VERSION
        ) {
            throw new RuntimeException(
                'نسخه فرمت Baseline پشتیبانی نمی‌شود.'
            );
        }

        if (!$this->baselineManager->verifyStoredSnapshot()) {
            throw new RuntimeException(
                'Fingerprint یا ساختار Baseline معتبر نیست.'
            );
        }

        $storedSnapshot = $this->baselineManager
            ->getStoredSnapshot();

        if ($storedSnapshot === null) {
            throw new RuntimeException(
                'Snapshot ذخیره‌شده قابل بازیابی نیست.'
            );
        }

        $this->validateSnapshotStructure(
            $storedSnapshot,
            $databaseName
        );

        /*
         * Baseline اولیه فقط زمانی معتبر است که
         * هیچ سابقه Migration وجود نداشته باشد.
         */
        $migrationCount = $this->getMigrationCount();

        if ($migrationCount !== 0) {
            throw new RuntimeException(
                'سابقه Migration وجود دارد؛ بررسی Baseline اولیه مجاز نیست.'
            );
        }

        /*
         * دریافت ساختار فعلی دیتابیس.
         */
        $currentSnapshot = $this->baselineManager
            ->captureCurrentSchema();

        $this->validateSnapshotStructure(
            $currentSnapshot,
            $databaseName
        );

        /*
         * مقایسه کامل تمام بخش‌های Snapshot.
         */
        $comparison = $this->comparator->compareDatabase(
            $storedSnapshot,
            $currentSnapshot
        );

        if (
            !is_array($comparison)
            || !array_key_exists('has_changes', $comparison)
            || !is_bool($comparison['has_changes'])
        ) {
            throw new RuntimeException(
                'نتیجه مقایسه ساختار دیتابیس معتبر نیست.'
            );
        }

        if ($comparison['has_changes'] !== false) {
            throw new RuntimeException(
                'ساختار فعلی دیتابیس با Baseline مطابقت ندارد. '
                . 'اجرای Migration متوقف شد.'
            );
        }
    }

    /**
     * اعتبارسنجی ساختار و هویت Snapshot.
     */
    private function validateSnapshotStructure(
        array $snapshot,
        string $expectedDatabase
    ): void {
        $requiredSections = [
            'database',
            'tables',
            'columns',
            'indexes',
            'foreign_keys',
            'check_constraints',
            'views',
            'triggers',
            'routines',
            'events',
        ];

        foreach ($requiredSections as $section) {
            if (!array_key_exists($section, $snapshot)) {
                throw new RuntimeException(
                    "بخش {$section} در Snapshot وجود ندارد."
                );
            }

            if (!is_array($snapshot[$section])) {
                throw new RuntimeException(
                    "ساختار بخش {$section} در Snapshot نامعتبر است."
                );
            }
        }

        $database = $snapshot['database'];

        if ($database === []) {
            throw new RuntimeException(
                'اطلاعات دیتابیس در Snapshot خالی است.'
            );
        }

        $snapshotDatabase = $database['SCHEMA_NAME'] ?? null;

        if (
            !is_string($snapshotDatabase)
            || $snapshotDatabase === ''
            || !hash_equals(
                $expectedDatabase,
                $snapshotDatabase
            )
        ) {
            throw new RuntimeException(
                'هویت دیتابیس در Snapshot با دیتابیس جاری مطابقت ندارد.'
            );
        }

        /*
         * اعتبارسنجی کامل ساختار با Comparator اصلی.
         * مقایسه Snapshot با خودش نباید تغییری ایجاد کند.
         */
        $validation = $this->comparator->compareDatabase(
            $snapshot,
            $snapshot
        );

        if (
            !is_array($validation)
            || ($validation['has_changes'] ?? null) !== false
        ) {
            throw new RuntimeException(
                'ساختار داخلی Snapshot معتبر نیست.'
            );
        }
    }

    /**
     * نام دیتابیس متصل‌شده.
     */
    private function getDatabaseName(): string
    {
        $databaseName = $this->pdo
            ->query('SELECT DATABASE()')
            ->fetchColumn();

        if (
            !is_string($databaseName)
            || trim($databaseName) === ''
        ) {
            throw new RuntimeException(
                'نام دیتابیس جاری قابل تشخیص نیست.'
            );
        }

        return $databaseName;
    }

    /**
     * تعداد سوابق Migration.
     */
    private function getMigrationCount(): int
    {
        $statement = $this->pdo->query(
            'SELECT COUNT(*) FROM `' . self::MIGRATION_TABLE . '`'
        );

        return (int) $statement->fetchColumn();
    }

    /**
     * بررسی وجود جدول واقعی در دیتابیس جاری.
     */
    private function assertTableExists(string $table): void
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table_name
               AND TABLE_TYPE = \'BASE TABLE\''
        );

        $statement->execute([
            'table_name' => $table,
        ]);

        if ((int) $statement->fetchColumn() !== 1) {
            throw new RuntimeException(
                "جدول ضروری {$table} وجود ندارد."
            );
        }
    }
}
