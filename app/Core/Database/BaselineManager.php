<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use JsonException;
use RuntimeException;
use Throwable;

final class BaselineManager
{
    private const BASELINE_TABLE = 'system_schema_baselines';
    private const MIGRATION_TABLE = 'system_migrations';
    private const FORMAT_VERSION = 1;
    private const BASELINE_ID = 1;

    private readonly SchemaSnapshotter $snapshotter;
    private readonly DatabaseLock $lock;
    private readonly SchemaComparator $comparator;

    public function __construct(
        private readonly PDO $pdo,
        ?DatabaseLock $lock = null
    ) {
        $this->snapshotter = new SchemaSnapshotter($pdo);
        $this->lock = $lock ?? new DatabaseLock($pdo);
        $this->comparator = new SchemaComparator();
    }

    /**
     * ثبت اولین Baseline دیتابیس.
     */
    public function register(?int $createdBy = null): string
    {
        if ($createdBy !== null && $createdBy < 1) {
            throw new RuntimeException(
                'شناسه ایجادکننده Baseline معتبر نیست.'
            );
        }

        return $this->lock->synchronized(
            function () use ($createdBy): string {
                $database = $this->getDatabaseName();

                $this->assertTableExists(self::BASELINE_TABLE);

                if ($this->findBaseline($database) !== null) {
                    throw new RuntimeException(
                        'Baseline قبلاً ثبت شده و قابل جایگزینی نیست.'
                    );
                }

                /*
                 * وجود Migration قبلی مانع ثبت Baseline جدید است.
                 */
                if ($this->tableExists(self::MIGRATION_TABLE)) {
                    $count = (int) $this->pdo
                        ->query(
                            'SELECT COUNT(*) FROM `'
                            . self::MIGRATION_TABLE . '`'
                        )
                        ->fetchColumn();

                    if ($count > 0) {
                        throw new RuntimeException(
                            'سابقه Migration وجود دارد؛ ثبت Baseline مجاز نیست.'
                        );
                    }
                }

                /*
                 * Snapshot پیش از تراکنش ثبت تهیه می‌شود.
                 */
                $snapshot = $this->snapshotter->capture();

                $this->assertSnapshotDatabase(
                    $snapshot,
                    $database
                );

                $json = $this->snapshotter->encode($snapshot);
                $fingerprint = hash('sha256', $json);

                $this->pdo->beginTransaction();

                try {
                    /*
                     * بررسی مجدد برای جلوگیری از ثبت تکراری.
                     */
                    if ($this->findBaseline($database) !== null) {
                        throw new RuntimeException(
                            'Baseline در فاصله بررسی اولیه تا ثبت ایجاد شده است.'
                        );
                    }

                    $statement = $this->pdo->prepare(
                        'INSERT INTO `' . self::BASELINE_TABLE . '`
                        (
                            id,
                            database_name,
                            format_version,
                            schema_fingerprint,
                            schema_snapshot,
                            created_by
                        )
                        VALUES
                        (
                            :id,
                            :database_name,
                            :format_version,
                            :fingerprint,
                            :snapshot,
                            :created_by
                        )'
                    );

                    $statement->execute([
                        'id' => self::BASELINE_ID,
                        'database_name' => $database,
                        'format_version' => self::FORMAT_VERSION,
                        'fingerprint' => $fingerprint,
                        'snapshot' => $json,
                        'created_by' => $createdBy,
                    ]);

                    $this->pdo->commit();

                    return $fingerprint;
                } catch (Throwable $exception) {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }

                    throw $exception;
                }
            }
        );
    }

    /**
     * دریافت Baseline دیتابیس جاری.
     */
    public function get(): ?array
    {
        $this->assertTableExists(self::BASELINE_TABLE);

        return $this->findBaseline(
            $this->getDatabaseName()
        );
    }

    /**
     * بررسی صحت هش، نسخه و ساختار Snapshot.
     */
    public function verifyStoredSnapshot(): bool
    {
        try {
            $database = $this->getDatabaseName();
            $baseline = $this->get();

            if ($baseline === null) {
                return false;
            }

            if (
                (int) ($baseline['format_version'] ?? 0)
                !== self::FORMAT_VERSION
            ) {
                return false;
            }

            if (
                (string) ($baseline['database_name'] ?? '')
                !== $database
            ) {
                return false;
            }

            $storedFingerprint = $baseline['schema_fingerprint'] ?? null;
            $storedJson = $baseline['schema_snapshot'] ?? null;

            if (
                !is_string($storedFingerprint)
                || !preg_match('/\A[a-f0-9]{64}\z/i', $storedFingerprint)
                || !is_string($storedJson)
                || $storedJson === ''
            ) {
                return false;
            }

            $actualFingerprint = hash('sha256', $storedJson);

            if (!hash_equals(
                strtolower($storedFingerprint),
                $actualFingerprint
            )) {
                return false;
            }

            $snapshot = $this->decodeSnapshot($storedJson);

            $this->assertSnapshotDatabase(
                $snapshot,
                $database
            );

            /*
             * اعتبارسنجی تمام بخش‌های الزامی Snapshot
             * با Comparator اصلی سیستم.
             */
            $this->comparator->compareDatabase(
                $snapshot,
                $snapshot
            );

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * دریافت Snapshot فعلی دیتابیس.
     */
    public function captureCurrentSchema(): array
    {
        $snapshot = $this->snapshotter->capture();

        $this->assertSnapshotDatabase(
            $snapshot,
            $this->getDatabaseName()
        );

        return $snapshot;
    }

    /**
     * دریافت Snapshot ذخیره‌شده پس از بررسی سلامت آن.
     */
    public function getStoredSnapshot(): ?array
    {
        $baseline = $this->get();

        if ($baseline === null) {
            return null;
        }

        if (!$this->verifyStoredSnapshot()) {
            throw new RuntimeException(
                'Snapshot ذخیره‌شده از نظر هش، نسخه یا ساختار معتبر نیست.'
            );
        }

        return $this->decodeSnapshot(
            (string) $baseline['schema_snapshot']
        );
    }

    /**
     * کنترل تطابق هویت دیتابیس با Snapshot.
     */
    private function assertSnapshotDatabase(
        array $snapshot,
        string $expectedDatabase
    ): void {
        $database = $snapshot['database'] ?? null;

        if (!is_array($database)) {
            throw new RuntimeException(
                'بخش اطلاعات دیتابیس در Snapshot وجود ندارد.'
            );
        }

        $snapshotDatabase = $database['SCHEMA_NAME'] ?? null;

        if (
            !is_string($snapshotDatabase)
            || $snapshotDatabase === ''
            || $snapshotDatabase !== $expectedDatabase
        ) {
            throw new RuntimeException(
                'نام دیتابیس Snapshot با دیتابیس اتصال فعلی مطابقت ندارد.'
            );
        }
    }

    /**
     * تبدیل JSON به آرایه و کنترل خطا.
     */
    private function decodeSnapshot(string $json): array
    {
        try {
            $snapshot = json_decode(
                $json,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'خواندن Snapshot ذخیره‌شده ناموفق بود.',
                0,
                $exception
            );
        }

        if (!is_array($snapshot)) {
            throw new RuntimeException(
                'ساختار Snapshot ذخیره‌شده آرایه معتبر نیست.'
            );
        }

        return $snapshot;
    }

    /**
     * جست‌وجوی Baseline بر اساس نام دیتابیس.
     */
    private function findBaseline(string $database): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT *
             FROM `' . self::BASELINE_TABLE . '`
             WHERE database_name = :database
             LIMIT 1'
        );

        $statement->execute([
            'database' => $database,
        ]);

        $result = $statement->fetch(PDO::FETCH_ASSOC);

        return $result ?: null;
    }

    /**
     * نام دیتابیس اتصال فعلی.
     */
    private function getDatabaseName(): string
    {
        $database = $this->pdo
            ->query('SELECT DATABASE()')
            ->fetchColumn();

        if (!is_string($database) || $database === '') {
            throw new RuntimeException(
                'نام دیتابیس اتصال مشخص نیست.'
            );
        }

        return $database;
    }

    /**
     * بررسی وجود جدول واقعی در دیتابیس جاری.
     */
    private function tableExists(string $table): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table
               AND TABLE_TYPE = \'BASE TABLE\''
        );

        $statement->execute([
            'table' => $table,
        ]);

        return (int) $statement->fetchColumn() > 0;
    }

    /**
     * الزام وجود جدول.
     */
    private function assertTableExists(string $table): void
    {
        if (!$this->tableExists($table)) {
            throw new RuntimeException(
                "جدول {$table} وجود ندارد."
            );
        }
    }
}
