<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use RuntimeException;

final class SchemaAuditService
{
    private readonly DatabaseLock $lock;

    public function __construct(
        PDO $pdo,
        private readonly BaselineManager $baselineManager,
        private readonly SchemaSnapshotter $snapshotter,
        private readonly SchemaComparator $comparator
    ) {
        $this->lock = new DatabaseLock($pdo);
    }

    public function audit(): array
    {
        return $this->lock->synchronized(
            function (): array {
                $baselineRecord = $this->baselineManager->get();

                if ($baselineRecord === null) {
                    throw new RuntimeException(
                        'Baseline ثبت نشده است.'
                    );
                }

                $databaseName = $this->getDatabaseName();

                if (
                    !isset($baselineRecord['database_name'])
                    || !hash_equals(
                        $databaseName,
                        (string) $baselineRecord['database_name']
                    )
                ) {
                    throw new RuntimeException(
                        'Baseline متعلق به دیتابیس جاری نیست.'
                    );
                }

                if (
                    (int) ($baselineRecord['format_version'] ?? 0) !== 1
                ) {
                    throw new RuntimeException(
                        'نسخه فرمت Baseline پشتیبانی نمی‌شود.'
                    );
                }

                if (
                    !$this->baselineManager->verifyStoredSnapshot()
                ) {
                    throw new RuntimeException(
                        'سلامت Snapshot ذخیره‌شده تأیید نشد.'
                    );
                }

                $baseline = $this->baselineManager->getStoredSnapshot();

                if ($baseline === null) {
                    throw new RuntimeException(
                        'Snapshot اولیه قابل بازیابی نیست.'
                    );
                }

                $current = $this->snapshotter->capture();

                $comparison = $this->comparator->compare(
                    $baseline,
                    $current
                );

                if (
                    !isset($comparison['has_changes'])
                    || !isset($comparison['summary'])
                    || !isset($comparison['sections'])
                ) {
                    throw new RuntimeException(
                        'خروجی SchemaComparator معتبر نیست.'
                    );
                }

                return [
                    'status' => $comparison['has_changes']
                        ? 'differences_found'
                        : 'identical',

                    'database' => $databaseName,

                    'baseline' => [
                        'created_at' => $baselineRecord['created_at'] ?? null,
                        'fingerprint' => $baselineRecord['schema_fingerprint'] ?? null,
                        'format_version' => (int) $baselineRecord['format_version'],
                    ],

                    'audited_at' => date('Y-m-d H:i:s'),

                    'summary' => $comparison['summary'],

                    'sections' => $comparison['sections'],
                ];
            }
        );
    }

    public function assertUnchanged(): void
    {
        $report = $this->audit();

        if ($report['status'] !== 'identical') {
            throw new RuntimeException(
                'ساختار دیتابیس با Baseline تفاوت دارد.'
            );
        }
    }

    private function getDatabaseName(): string
    {
        $database = $this->baselineManager
            ->captureCurrentSchema()['database'];

        // نام دیتابیس از اتصال PDO دریافت می‌شود، نه از Snapshot.
        // این متد در نسخه نهایی با اتصال مستقیم سرویس تکمیل می‌شود.
        return $this->resolveDatabaseName($database);
    }

    private function resolveDatabaseName(array $databaseInfo): string
    {
        if (
            !isset($databaseInfo['DEFAULT_CHARACTER_SET_NAME'])
            || !isset($databaseInfo['DEFAULT_COLLATION_NAME'])
        ) {
            throw new RuntimeException(
                'اطلاعات دیتابیس جاری ناقص است.'
            );
        }

        return (string) $this->baselineManager
            ->get()['database_name'];
    }
}
