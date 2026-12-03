<?php
declare(strict_types=1);

namespace App\Core\Database\Tests;

use App\Core\Database\SchemaComparator;
use RuntimeException;

final class SchemaComparatorTest
{
    public function run(): array
    {
        $comparator = new SchemaComparator();
        $baseline = $this->fixture();

        $results = [];

        // 1. Snapshot یکسان
        $result = $comparator->compare(
            $baseline,
            $this->fixture()
        );

        $results['identical'] =
            $result['has_changes'] === false;

        // 2. اضافه‌شدن جدول
        $current = $this->fixture();
        $current['tables'][] = [
            'TABLE_NAME' => 'new_table',
            'ENGINE' => 'InnoDB',
        ];

        $result = $comparator->compare($baseline, $current);

        $results['table_added'] =
            count($result['sections']['tables']['added']) === 1;

        // 3. حذف‌شدن جدول
        $current = $this->fixture();
        $current['tables'] = [];

        $result = $comparator->compare($baseline, $current);

        $results['table_removed'] =
            count($result['sections']['tables']['removed']) === 1;

        // 4. تغییر ستون
        $current = $this->fixture();
        $current['columns'][0]['COLUMN_TYPE'] = 'varchar(255)';

        $result = $comparator->compare($baseline, $current);

        $results['column_changed'] =
            count($result['sections']['columns']['changed']) === 1;

        // 5. اضافه‌شدن CHECK CONSTRAINT
        $current = $this->fixture();
        $current['check_constraints'][] = [
            'TABLE_NAME' => 'users',
            'CONSTRAINT_NAME' => 'chk_users_age',
            'LEVEL' => 'Column',
            'CHECK_CLAUSE' => '`age` >= 0',
        ];

        $result = $comparator->compare($baseline, $current);

        $results['check_constraint_added'] =
            count(
                $result['sections']['check_constraints']['added']
            ) === 1;

        // 6. حذف‌شدن CHECK CONSTRAINT
        $current = $this->fixture();
        $current['check_constraints'] = [];

        $result = $comparator->compare($baseline, $current);

        $results['check_constraint_removed'] =
            count(
                $result['sections']['check_constraints']['removed']
            ) === 1;

        // 7. تغییر CHECK CONSTRAINT
        $current = $this->fixture();
        $current['check_constraints'][0]['CHECK_CLAUSE'] =
            '`age` > 0';

        $result = $comparator->compare($baseline, $current);

        $results['check_constraint_changed'] =
            count(
                $result['sections']['check_constraints']['changed']
            ) === 1;

        // 8. اضافه‌شدن Routine
        $current = $this->fixture();
        $current['routines'][] = [
            'ROUTINE_TYPE' => 'PROCEDURE',
            'ROUTINE_NAME' => 'rebuild_users',
            'SPECIFIC_NAME' => 'rebuild_users',
            'ROUTINE_DEFINITION' => 'BEGIN SELECT 1; END',
        ];

        $result = $comparator->compare($baseline, $current);

        $results['routine_added'] =
            count($result['sections']['routines']['added']) === 1;

        // 9. حذف‌شدن Routine
        $current = $this->fixture();
        $current['routines'] = [];

        $result = $comparator->compare($baseline, $current);

        $results['routine_removed'] =
            count($result['sections']['routines']['removed']) === 1;

        // 10. تغییر Routine
        $current = $this->fixture();
        $current['routines'][0]['ROUTINE_DEFINITION'] =
            'BEGIN SELECT 2; END';

        $result = $comparator->compare($baseline, $current);

        $results['routine_changed'] =
            count($result['sections']['routines']['changed']) === 1;

        // 11. اضافه‌شدن Event
        $current = $this->fixture();
        $current['events'][] = [
            'EVENT_NAME' => 'daily_cleanup',
            'EVENT_DEFINITION' => 'DELETE FROM logs',
        ];

        $result = $comparator->compare($baseline, $current);

        $results['event_added'] =
            count($result['sections']['events']['added']) === 1;

        // 12. حذف‌شدن Event
        $current = $this->fixture();
        $current['events'] = [];

        $result = $comparator->compare($baseline, $current);

        $results['event_removed'] =
            count($result['sections']['events']['removed']) === 1;

        // 13. تغییر Event
        $current = $this->fixture();
        $current['events'][0]['EVENT_DEFINITION'] =
            'DELETE FROM archived_logs';

        $result = $comparator->compare($baseline, $current);

        $results['event_changed'] =
            count($result['sections']['events']['changed']) === 1;

        // 14. تغییر مشخصات دیتابیس
        $current = $this->fixture();
        $current['database']['DEFAULT_COLLATION_NAME'] =
            'utf8mb4_general_ci';

        $result = $comparator->compare($baseline, $current);

        $results['database_changed'] =
            count($result['sections']['database']['changed']) === 1;

        // 15. ترتیب متفاوت ردیف‌ها نباید اختلاف ایجاد کند
        $current = $this->fixture();
        $current['tables'] = array_reverse($current['tables']);
        $current['columns'] = array_reverse($current['columns']);

        $result = $comparator->compare($baseline, $current);

        $results['order_independent'] =
            $result['has_changes'] === false;

        // 16. ترتیب متفاوت کلیدهای ردیف نباید اختلاف ایجاد کند
        $current = $this->fixture();

        $current['tables'][0] = [
            'ENGINE' => 'InnoDB',
            'TABLE_NAME' => 'users',
        ];

        $result = $comparator->compare($baseline, $current);

        $results['field_order_independent'] =
            $result['has_changes'] === false;

        // 17. کلید هویتی تکراری باید رد شود
        $current = $this->fixture();
        $current['tables'][] = $current['tables'][0];

        $results['duplicate_identity_rejected'] =
            $this->throwsRuntimeException(
                static fn () => $comparator->compare(
                    $baseline,
                    $current
                )
            );

        // 18. بخش ناقص باید رد شود
        $current = $this->fixture();
        unset($current['events']);

        $results['missing_section_rejected'] =
            $this->throwsRuntimeException(
                static fn () => $comparator->compare(
                    $baseline,
                    $current
                )
            );

        // 19. فیلد هویتی ناقص باید رد شود
        $current = $this->fixture();

        unset(
            $current['routines'][0]['SPECIFIC_NAME']
        );

        $results['missing_identity_rejected'] =
            $this->throwsRuntimeException(
                static fn () => $comparator->compare(
                    $baseline,
                    $current
                )
            );

        // 20. ردیف غیرآرایه باید رد شود
        $current = $this->fixture();
        $current['events'][] = 'invalid';

        $results['invalid_row_rejected'] =
            $this->throwsRuntimeException(
                static fn () => $comparator->compare(
                    $baseline,
                    $current
                )
            );

        // 21. شمارش خلاصه تغییرات
        $current = $this->fixture();

        $current['tables'][] = [
            'TABLE_NAME' => 'new_table',
            'ENGINE' => 'InnoDB',
        ];

        $current['events'][0]['EVENT_DEFINITION'] =
            'DELETE FROM another_table';

        $result = $comparator->compare($baseline, $current);

        $results['summary_counts'] =
            $result['summary']['added'] === 1
            && $result['summary']['changed'] === 1
            && $result['summary']['removed'] === 0;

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

    /**
     * Fixture کامل و سازگار با Snapshotter.
     */
    private function fixture(): array
    {
        return [
            'database' => [
                'DEFAULT_CHARACTER_SET_NAME' => 'utf8mb4',
                'DEFAULT_COLLATION_NAME' => 'utf8mb4_unicode_ci',
            ],

            'tables' => [
                [
                    'TABLE_NAME' => 'users',
                    'ENGINE' => 'InnoDB',
                    'ROW_FORMAT' => 'Dynamic',
                    'TABLE_COLLATION' => 'utf8mb4_unicode_ci',
                    'CREATE_OPTIONS' => '',
                    'TABLE_COMMENT' => '',
                ],
            ],

            'columns' => [
                [
                    'TABLE_NAME' => 'users',
                    'COLUMN_NAME' => 'id',
                    'ORDINAL_POSITION' => 1,
                    'COLUMN_DEFAULT' => null,
                    'IS_NULLABLE' => 'NO',
                    'DATA_TYPE' => 'bigint',
                    'COLUMN_TYPE' => 'bigint(20) unsigned',
                    'CHARACTER_MAXIMUM_LENGTH' => null,
                    'CHARACTER_OCTET_LENGTH' => null,
                    'NUMERIC_PRECISION' => 20,
                    'NUMERIC_SCALE' => 0,
                    'DATETIME_PRECISION' => null,
                    'CHARACTER_SET_NAME' => null,
                    'COLLATION_NAME' => null,
                    'EXTRA' => 'auto_increment',
                    'COLUMN_COMMENT' => '',
                    'GENERATION_EXPRESSION' => '',
                ],
            ],

            'indexes' => [],

            'foreign_keys' => [],

            'check_constraints' => [
                [
                    'TABLE_NAME' => 'users',
                    'CONSTRAINT_NAME' => 'chk_users_age',
                    'LEVEL' => 'Column',
                    'CHECK_CLAUSE' => '`age` >= 0',
                ],
            ],

            'views' => [],

            'triggers' => [],

            'routines' => [
                [
                    'ROUTINE_TYPE' => 'PROCEDURE',
                    'ROUTINE_NAME' => 'rebuild_users',
                    'SPECIFIC_NAME' => 'rebuild_users',
                    'ROUTINE_DEFINITION' => 'BEGIN SELECT 1; END',
                ],
            ],

            'events' => [
                [
                    'EVENT_NAME' => 'daily_cleanup',
                    'EVENT_DEFINITION' => 'DELETE FROM logs',
                ],
            ],
        ];
    }

    /**
     * بررسی اینکه عملیات RuntimeException ایجاد می‌کند.
     */
    private function throwsRuntimeException(
        callable $callback
    ): bool {
        try {
            $callback();

            return false;
        } catch (RuntimeException) {
            return true;
        }
    }
}
