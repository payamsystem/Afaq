<?php
declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use RuntimeException;
use JsonException;

final class SchemaSnapshotter
{
    private const EXCLUDED_TABLES = [
        'system_schema_baselines',
        'system_migrations',
    ];

    private const REQUIRED_SECTIONS = [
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

    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * استخراج Snapshot کامل ساختار دیتابیس.
     *
     * این متد فقط اطلاعات information_schema را می‌خواند
     * و هیچ تغییری در دیتابیس ایجاد نمی‌کند.
     */
    public function capture(): array
    {
        $database = $this->getDatabaseName();

        $schema = [
            'database' => $this->captureDatabase($database),
            'tables' => $this->captureTables($database),
            'columns' => $this->captureColumns($database),
            'indexes' => $this->captureIndexes($database),
            'foreign_keys' => $this->captureForeignKeys($database),
            'check_constraints' => $this->captureCheckConstraints($database),
            'views' => $this->captureViews($database),
            'triggers' => $this->captureTriggers($database),
            'routines' => $this->captureRoutines($database),
            'events' => $this->captureEvents($database),
        ];

        $this->validateSnapshot($schema);

        return $schema;
    }

    /**
     * اطلاعات اصلی دیتابیس.
     */
    private function captureDatabase(string $database): array
    {
        $statement = $this->pdo->prepare(
            'SELECT
                SCHEMA_NAME,
                DEFAULT_CHARACTER_SET_NAME,
                DEFAULT_COLLATION_NAME
             FROM information_schema.SCHEMATA
             WHERE SCHEMA_NAME = :database'
        );

        $statement->execute([
            'database' => $database,
        ]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new RuntimeException(
                'اطلاعات دیتابیس در information_schema پیدا نشد.'
            );
        }

        return $row;
    }

    /**
     * جداول و Sequenceها.
     */
    private function captureTables(string $database): array
    {
        $sql = '
            SELECT
                TABLE_NAME,
                TABLE_TYPE,
                ENGINE,
                ROW_FORMAT,
                TABLE_COLLATION,
                CREATE_OPTIONS,
                TABLE_COMMENT
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = :database
              AND TABLE_TYPE IN (\'BASE TABLE\', \'SEQUENCE\')
              AND ' . $this->excludedTableCondition('TABLE_NAME') . '
            ORDER BY TABLE_NAME
        ';

        return $this->fetchRows(
            $sql,
            $this->databaseAndExclusions($database)
        );
    }

    /**
     * ستون‌ها.
     */
    private function captureColumns(string $database): array
    {
        $sql = '
            SELECT
                TABLE_NAME,
                COLUMN_NAME,
                ORDINAL_POSITION,
                COLUMN_DEFAULT,
                IS_NULLABLE,
                DATA_TYPE,
                COLUMN_TYPE,
                CHARACTER_MAXIMUM_LENGTH,
                NUMERIC_PRECISION,
                NUMERIC_SCALE,
                DATETIME_PRECISION,
                CHARACTER_SET_NAME,
                COLLATION_NAME,
                EXTRA,
                COLUMN_COMMENT,
                GENERATION_EXPRESSION
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = :database
              AND ' . $this->excludedTableCondition('TABLE_NAME') . '
            ORDER BY TABLE_NAME, ORDINAL_POSITION
        ';

        return $this->fetchRows(
            $sql,
            $this->databaseAndExclusions($database)
        );
    }

    /**
     * Indexها.
     */
    private function captureIndexes(string $database): array
    {
        $sql = '
            SELECT
                TABLE_NAME,
                INDEX_NAME,
                NON_UNIQUE,
                SEQ_IN_INDEX,
                COLUMN_NAME,
                COLLATION,
                SUB_PART,
                NULLABLE,
                INDEX_TYPE,
                COMMENT,
                INDEX_COMMENT
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = :database
              AND ' . $this->excludedTableCondition('TABLE_NAME') . '
            ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX
        ';

        return $this->fetchRows(
            $sql,
            $this->databaseAndExclusions($database)
        );
    }

    /**
     * کلیدهای خارجی.
     *
     * جداول داخلی هم به‌عنوان جدول مبدأ و هم مقصد حذف می‌شوند.
     */
    private function captureForeignKeys(string $database): array
    {
        $sql = '
            SELECT
                k.TABLE_NAME,
                k.CONSTRAINT_NAME,
                k.COLUMN_NAME,
                k.ORDINAL_POSITION,
                k.REFERENCED_TABLE_NAME,
                k.REFERENCED_COLUMN_NAME,
                k.POSITION_IN_UNIQUE_CONSTRAINT,
                r.UPDATE_RULE,
                r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k
            LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
             AND r.TABLE_NAME = k.TABLE_NAME
             AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
            WHERE k.CONSTRAINT_SCHEMA = :database
              AND k.REFERENCED_TABLE_NAME IS NOT NULL
              AND ' . $this->excludedTableCondition('k.TABLE_NAME') . '
              AND ' . $this->excludedTableCondition('k.REFERENCED_TABLE_NAME') . '
            ORDER BY
                k.TABLE_NAME,
                k.CONSTRAINT_NAME,
                k.ORDINAL_POSITION
        ';

        return $this->fetchRows(
            $sql,
            $this->databaseAndExclusions($database)
        );
    }

    /**
     * محدودیت‌های CHECK.
     *
     * LEVEL از MariaDB 10.5.10 در دسترس است.
     */
    private function captureCheckConstraints(string $database): array
    {
        $sql = '
            SELECT
                CONSTRAINT_SCHEMA,
                CONSTRAINT_NAME,
                TABLE_NAME,
                LEVEL,
                CHECK_CLAUSE
            FROM information_schema.CHECK_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = :database
              AND ' . $this->excludedTableCondition('TABLE_NAME') . '
            ORDER BY TABLE_NAME, CONSTRAINT_NAME
        ';

        return $this->fetchRows(
            $sql,
            $this->databaseAndExclusions($database)
        );
    }

    /**
     * Viewها.
     */
    private function captureViews(string $database): array
    {
        $sql = '
            SELECT
                TABLE_NAME,
                VIEW_DEFINITION,
                CHECK_OPTION,
                IS_UPDATABLE,
                DEFINER,
                SECURITY_TYPE,
                CHARACTER_SET_CLIENT,
                COLLATION_CONNECTION,
                ALGORITHM
            FROM information_schema.VIEWS
            WHERE TABLE_SCHEMA = :database
            ORDER BY TABLE_NAME
        ';

        $rows = $this->fetchRows($sql, [
            'database' => $database,
        ]);

        $this->assertDefinitionsAvailable(
            $rows,
            'VIEW_DEFINITION',
            'View'
        );

        return $rows;
    }

    /**
     * Triggerها.
     */
    private function captureTriggers(string $database): array
    {
        $sql = '
            SELECT
                TRIGGER_NAME,
                EVENT_MANIPULATION,
                EVENT_OBJECT_TABLE,
                ACTION_ORDER,
                ACTION_STATEMENT,
                ACTION_ORIENTATION,
                ACTION_TIMING,
                DEFINER,
                SQL_MODE,
                CHARACTER_SET_CLIENT,
                COLLATION_CONNECTION,
                DATABASE_COLLATION
            FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA = :database
              AND ' . $this->excludedTableCondition('EVENT_OBJECT_TABLE') . '
            ORDER BY
                EVENT_OBJECT_TABLE,
                EVENT_MANIPULATION,
                ACTION_TIMING,
                ACTION_ORDER,
                TRIGGER_NAME
        ';

        $rows = $this->fetchRows(
            $sql,
            $this->databaseAndExclusions($database)
        );

        $this->assertDefinitionsAvailable(
            $rows,
            'ACTION_STATEMENT',
            'Trigger'
        );

        return $rows;
    }

    /**
     * Stored Procedureها و Stored Functionها.
     */
    private function captureRoutines(string $database): array
    {
        $sql = '
            SELECT
                ROUTINE_TYPE,
                ROUTINE_NAME,
                SPECIFIC_NAME,
                ROUTINE_BODY,
                ROUTINE_DEFINITION,
                DATA_TYPE,
                CHARACTER_MAXIMUM_LENGTH,
                NUMERIC_PRECISION,
                NUMERIC_SCALE,
                DATETIME_PRECISION,
                CHARACTER_SET_NAME,
                COLLATION_NAME,
                IS_DETERMINISTIC,
                SQL_DATA_ACCESS,
                SECURITY_TYPE,
                SQL_MODE,
                ROUTINE_COMMENT,
                DEFINER,
                CHARACTER_SET_CLIENT,
                COLLATION_CONNECTION,
                DATABASE_COLLATION
            FROM information_schema.ROUTINES
            WHERE ROUTINE_SCHEMA = :database
            ORDER BY ROUTINE_TYPE, ROUTINE_NAME, SPECIFIC_NAME
        ';

        $rows = $this->fetchRows($sql, [
            'database' => $database,
        ]);

        $this->assertDefinitionsAvailable(
            $rows,
            'ROUTINE_DEFINITION',
            'Routine'
        );

        return $rows;
    }

    /**
     * Eventهای زمان‌بندی‌شده.
     *
     * ستون‌های CREATED، LAST_ALTERED و LAST_EXECUTED عمداً
     * حذف شده‌اند؛ چون زمان و وضعیت اجرای Event، ساختار آن نیست.
     */
    private function captureEvents(string $database): array
    {
        $sql = '
            SELECT
                EVENT_NAME,
                DEFINER,
                TIME_ZONE,
                EVENT_BODY,
                EVENT_DEFINITION,
                EVENT_TYPE,
                EXECUTE_AT,
                INTERVAL_VALUE,
                INTERVAL_FIELD,
                SQL_MODE,
                STARTS,
                ENDS,
                STATUS,
                ON_COMPLETION,
                EVENT_COMMENT,
                CHARACTER_SET_CLIENT,
                COLLATION_CONNECTION,
                DATABASE_COLLATION
            FROM information_schema.EVENTS
            WHERE EVENT_SCHEMA = :database
            ORDER BY EVENT_NAME
        ';

        $rows = $this->fetchRows($sql, [
            'database' => $database,
        ]);

        $this->assertDefinitionsAvailable(
            $rows,
            'EVENT_DEFINITION',
            'Event'
        );

        return $rows;
    }

    /**
     * اجرای Query و دریافت ردیف‌ها.
     */
    private function fetchRows(
        string $sql,
        array $parameters
    ): array {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        if (!is_array($rows)) {
            throw new RuntimeException(
                'خواندن اطلاعات ساختار دیتابیس ناموفق بود.'
            );
        }

        return $rows;
    }

    /**
     * ساخت شرط حذف جداول داخلی.
     */
    private function excludedTableCondition(string $column): string
    {
        return $column
            . ' NOT IN (:excluded_table_0, :excluded_table_1)';
    }

    /**
     * پارامترهای مشترک دیتابیس و جداول داخلی.
     */
    private function databaseAndExclusions(string $database): array
    {
        return [
            'database' => $database,
            'excluded_table_0' => self::EXCLUDED_TABLES[0],
            'excluded_table_1' => self::EXCLUDED_TABLES[1],
        ];
    }

    /**
     * کنترل قابل‌خواندن بودن تعریف اشیای دیتابیس.
     */
    private function assertDefinitionsAvailable(
        array $rows,
        string $definitionKey,
        string $objectType
    ): void {
        foreach ($rows as $row) {
            if (
                !array_key_exists($definitionKey, $row)
                || $row[$definitionKey] === null
            ) {
                $name = $row['TABLE_NAME']
                    ?? $row['TRIGGER_NAME']
                    ?? $row['ROUTINE_NAME']
                    ?? $row['EVENT_NAME']
                    ?? 'unknown';

                throw new RuntimeException(
                    "دسترسی به تعریف {$objectType} ممکن نیست: {$name}"
                );
            }
        }
    }

    /**
     * کنترل نهایی ساختار Snapshot.
     */
    private function validateSnapshot(array $snapshot): void
    {
        foreach (self::REQUIRED_SECTIONS as $section) {
            if (!array_key_exists($section, $snapshot)) {
                throw new RuntimeException(
                    "بخش ضروری {$section} در Snapshot وجود ندارد."
                );
            }

            if (
                $section === 'database'
                && !is_array($snapshot[$section])
            ) {
                throw new RuntimeException(
                    'ساختار اطلاعات دیتابیس نامعتبر است.'
                );
            }

            if (
                $section !== 'database'
                && !is_array($snapshot[$section])
            ) {
                throw new RuntimeException(
                    "ساختار بخش {$section} نامعتبر است."
                );
            }
        }
    }

    /**
     * تبدیل Snapshot به JSON.
     */
    public function encode(array $snapshot): string
    {
        try {
            return json_encode(
                $snapshot,
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'تبدیل Snapshot به JSON ناموفق بود.',
                0,
                $exception
            );
        }
    }

    /**
     * محاسبه SHA-256 از Snapshot.
     */
    public function fingerprint(array $snapshot): string
    {
        return hash(
            'sha256',
            $this->encode($snapshot)
        );
    }

    /**
     * نام دیتابیس متصل‌شده.
     */
    private function getDatabaseName(): string
    {
        $database = $this->pdo
            ->query('SELECT DATABASE()')
            ->fetchColumn();

        if (
            !is_string($database)
            || trim($database) === ''
        ) {
            throw new RuntimeException(
                'نام دیتابیس اتصال فعلی مشخص نیست.'
            );
        }

        return $database;
    }
}
