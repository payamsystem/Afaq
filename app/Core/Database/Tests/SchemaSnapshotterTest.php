<?php

declare(strict_types=1);

namespace App\Core\Database\Tests;

use App\Core\Database\SchemaComparator;
use InvalidArgumentException;
use Throwable;

final class SchemaComparatorTest
{
    private SchemaComparator $comparator;

    /** @var array<string, array{success: bool, message: string}> */
    private array $tests = [];

    public function __construct()
    {
        $this->comparator = new SchemaComparator();
    }

    /**
     * اجرای تمام تست‌ها
     *
     * @return array{
     *     total: int,
     *     passed: int,
     *     failed: int,
     *     success: bool,
     *     tests: array<string, array{success: bool, message: string}>
     * }
     */
    public function run(): array
    {
        $this->tests = [];

        $this->testIdenticalSnapshots();
        $this->testTableAdded();
        $this->testTableRemoved();
        $this->testColumnChanged();

        $this->testCheckConstraintAdded();
        $this->testCheckConstraintRemoved();
        $this->testCheckConstraintChanged();

        $this->testRoutineAdded();
        $this->testRoutineRemoved();
        $this->testRoutineChanged();
        $this->testRoutineIdentity();

        $this->testEventAdded();
        $this->testEventRemoved();
        $this->testEventChanged();

        $this->testDatabaseChanged();

        $this->testRowOrderIndependence();
        $this->testFieldOrderIndependence();

        $this->testDuplicateIdentityRejected();
        $this->testMissingSectionRejected();
        $this->testMissingIdentityRejected();
        $this->testInvalidRowRejected();

        $this->testAllSectionsAreCompared();
        $this->testSummaryCounts();

        $total = count($this->tests);
        $passed = count(array_filter(
            $this->tests,
            static fn(array $result): bool => $result['success']
        ));

        $failed = $total - $passed;

        return [
            'total' => $total,
            'passed' => $passed,
            'failed' => $failed,
            'success' => $failed === 0,
            'tests' => $this->tests,
        ];
    }

    private function testIdenticalSnapshots(): void
    {
        $this->check(
            'identical_snapshots',
            function (): void {
                $snapshot = $this->fixture();

                $result = $this->comparator->compare(
                    $snapshot,
                    $snapshot
                );

                $this->assert(
                    $result['has_changes'] === false,
                    'Identical snapshots must not report changes.'
                );

                $this->assert(
                    $result['summary']['added'] === 0,
                    'Added count must be zero.'
                );

                $this->assert(
                    $result['summary']['removed'] === 0,
                    'Removed count must be zero.'
                );

                $this->assert(
                    $result['summary']['changed'] === 0,
                    'Changed count must be zero.'
                );
            }
        );
    }

    private function testTableAdded(): void
    {
        $this->check(
            'table_added',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['tables'][] = [
                    'TABLE_NAME' => 'new_table',
                    'ENGINE' => 'InnoDB',
                ];

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Adding a table must be detected.'
                );

                $this->assert(
                    $result['summary']['added'] === 1,
                    'Exactly one addition must be reported.'
                );
            }
        );
    }

    private function testTableRemoved(): void
    {
        $this->check(
            'table_removed',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['tables'] = [];

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Removing a table must be detected.'
                );

                $this->assert(
                    $result['summary']['removed'] === 1,
                    'Exactly one removal must be reported.'
                );
            }
        );
    }

    private function testColumnChanged(): void
    {
        $this->check(
            'column_changed',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['columns'][0]['COLUMN_TYPE'] = 'bigint unsigned';

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Changing a column definition must be detected.'
                );

                $this->assert(
                    $result['summary']['changed'] >= 1,
                    'A changed column must be counted.'
                );
            }
        );
    }

    private function testCheckConstraintAdded(): void
    {
        $this->check(
            'check_constraint_added',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['check_constraints'][] = [
                    'TABLE_NAME' => 'users',
                    'CONSTRAINT_NAME' => 'chk_users_age',
                    'LEVEL' => 'Table',
                    'CHECK_CLAUSE' => 'age >= 18',
                ];

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Adding a CHECK constraint must be detected.'
                );

                $this->assert(
                    $result['summary']['added'] >= 1,
                    'Added CHECK constraint must be counted.'
                );
            }
        );
    }

    private function testCheckConstraintRemoved(): void
    {
        $this->check(
            'check_constraint_removed',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['check_constraints'] = [];

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Removing a CHECK constraint must be detected.'
                );

                $this->assert(
                    $result['summary']['removed'] >= 1,
                    'Removed CHECK constraint must be counted.'
                );
            }
        );
    }

    private function testCheckConstraintChanged(): void
    {
        $this->check(
            'check_constraint_changed',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['check_constraints'][0]['CHECK_CLAUSE'] = 'id > 10';

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Changing a CHECK expression must be detected.'
                );

                $this->assert(
                    $result['summary']['changed'] >= 1,
                    'Changed CHECK constraint must be counted.'
                );
            }
        );
    }

    private function testRoutineAdded(): void
    {
        $this->check(
            'routine_added',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['routines'][] = [
                    'ROUTINE_TYPE' => 'FUNCTION',
                    'ROUTINE_NAME' => 'calculate_total',
                    'SPECIFIC_NAME' => 'calculate_total',
                    'ROUTINE_DEFINITION' => 'RETURN 100',
                    'DATA_TYPE' => 'int',
                ];

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Adding a routine must be detected.'
                );

                $this->assert(
                    $result['summary']['added'] >= 1,
                    'Added routine must be counted.'
                );
            }
        );
    }

    private function testRoutineRemoved(): void
    {
        $this->check(
            'routine_removed',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['routines'] = [];

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Removing a routine must be detected.'
                );

                $this->assert(
                    $result['summary']['removed'] >= 1,
                    'Removed routine must be counted.'
                );
            }
        );
    }

    private function testRoutineChanged(): void
    {
        $this->check(
            'routine_changed',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['routines'][0]['ROUTINE_DEFINITION'] =
                    'BEGIN SELECT 2; END';

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Changing a routine definition must be detected.'
                );

                $this->assert(
                    $result['summary']['changed'] >= 1,
                    'Changed routine must be counted.'
                );
            }
        );
    }

    private function testRoutineIdentity(): void
    {
        $this->check(
            'routine_identity',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['routines'][0]['ROUTINE_TYPE'] = 'FUNCTION';
                $current['routines'][0]['ROUTINE_NAME'] = 'sample_routine';
                $current['routines'][0]['SPECIFIC_NAME'] = 'sample_routine';

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Routine type and identity must affect comparison.'
                );

                $this->assert(
                    $result['summary']['added'] >= 1,
                    'New routine identity must be reported as added.'
                );

                $this->assert(
                    $result['summary']['removed'] >= 1,
                    'Previous routine identity must be reported as removed.'
                );
            }
        );
    }

    private function testEventAdded(): void
    {
        $this->check(
            'event_added',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['events'][] = [
                    'EVENT_NAME' => 'cleanup_event',
                    'EVENT_DEFINITION' => 'DELETE FROM temporary_records',
                    'STATUS' => 'ENABLED',
                    'EVENT_TYPE' => 'ONE TIME',
                ];

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Adding an event must be detected.'
                );

                $this->assert(
                    $result['summary']['added'] >= 1,
                    'Added event must be counted.'
                );
            }
        );
    }

    private function testEventRemoved(): void
    {
        $this->check(
            'event_removed',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['events'] = [];

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Removing an event must be detected.'
                );

                $this->assert(
                    $result['summary']['removed'] >= 1,
                    'Removed event must be counted.'
                );
            }
        );
    }

    private function testEventChanged(): void
    {
        $this->check(
            'event_changed',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['events'][0]['EVENT_DEFINITION'] =
                    'DO 2';

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Changing an event definition must be detected.'
                );

                $this->assert(
                    $result['summary']['changed'] >= 1,
                    'Changed event must be counted.'
                );
            }
        );
    }

    private function testDatabaseChanged(): void
    {
        $this->check(
            'database_changed',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['database']['DEFAULT_COLLATION_NAME'] =
                    'utf8mb4_bin';

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Changing database metadata must be detected.'
                );

                $this->assert(
                    $result['summary']['changed'] >= 1,
                    'Database metadata change must be counted.'
                );
            }
        );
    }

    private function testRowOrderIndependence(): void
    {
        $this->check(
            'row_order_independence',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $baseline['tables'][] = [
                    'TABLE_NAME' => 'posts',
                    'ENGINE' => 'InnoDB',
                ];

                $baseline['columns'][] = [
                    'TABLE_NAME' => 'posts',
                    'COLUMN_NAME' => 'id',
                    'COLUMN_TYPE' => 'bigint',
                ];

                $current['tables'] = array_reverse(
                    $baseline['tables']
                );

                $current['columns'] = array_reverse(
                    $baseline['columns']
                );

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === false,
                    'Row order must not affect comparison.'
                );
            }
        );
    }

    private function testFieldOrderIndependence(): void
    {
        $this->check(
            'field_order_independence',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $baseline['tables'][0] = [
                    'TABLE_NAME' => 'users',
                    'ENGINE' => 'InnoDB',
                    'TABLE_TYPE' => 'BASE TABLE',
                ];

                $current['tables'][0] = [
                    'TABLE_TYPE' => 'BASE TABLE',
                    'ENGINE' => 'InnoDB',
                    'TABLE_NAME' => 'users',
                ];

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['has_changes'] === false,
                    'Associative field order must not affect comparison.'
                );
            }
        );
    }

    private function testDuplicateIdentityRejected(): void
    {
        $this->check(
            'duplicate_identity_rejected',
            function (): void {
                $snapshot = $this->fixture();

                $snapshot['tables'][] = [
                    'TABLE_NAME' => 'users',
                    'ENGINE' => 'MyISAM',
                ];

                $this->assertThrows(
                    fn() => $this->comparator->compare(
                        $snapshot,
                        $snapshot
                    ),
                    'Duplicate table identity must be rejected.'
                );
            }
        );
    }

    private function testMissingSectionRejected(): void
    {
        $this->check(
            'missing_section_rejected',
            function (): void {
                $snapshot = $this->fixture();

                unset($snapshot['events']);

                $this->assertThrows(
                    fn() => $this->comparator->compare(
                        $snapshot,
                        $this->fixture()
                    ),
                    'Missing snapshot section must be rejected.'
                );
            }
        );
    }

    private function testMissingIdentityRejected(): void
    {
        $this->check(
            'missing_identity_rejected',
            function (): void {
                $snapshot = $this->fixture();

                $snapshot['events'][0]['EVENT_NAME'] = '';

                $this->assertThrows(
                    fn() => $this->comparator->compare(
                        $snapshot,
                        $this->fixture()
                    ),
                    'Empty event identity must be rejected.'
                );
            }
        );
    }

    private function testInvalidRowRejected(): void
    {
        $this->check(
            'invalid_row_rejected',
            function (): void {
                $snapshot = $this->fixture();

                $snapshot['tables'][] = 'invalid-row';

                $this->assertThrows(
                    fn() => $this->comparator->compare(
                        $snapshot,
                        $this->fixture()
                    ),
                    'Non-array snapshot row must be rejected.'
                );
            }
        );
    }

    private function testAllSectionsAreCompared(): void
    {
        $this->check(
            'all_sections_are_compared',
            function (): void {
                $snapshot = $this->fixture();

                $result = $this->comparator->compare(
                    $snapshot,
                    $snapshot
                );

                $expectedSections = [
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

                $this->assert(
                    isset($result['sections'])
                        && is_array($result['sections']),
                    'Comparison result must contain sections.'
                );

                foreach ($expectedSections as $section) {
                    $this->assert(
                        array_key_exists($section, $result['sections']),
                        "Missing comparison result section: {$section}"
                    );
                }
            }
        );
    }

    private function testSummaryCounts(): void
    {
        $this->check(
            'summary_counts',
            function (): void {
                $baseline = $this->fixture();
                $current = $this->fixture();

                $current['tables'][] = [
                    'TABLE_NAME' => 'new_table',
                    'ENGINE' => 'InnoDB',
                ];

                $current['events'] = [];

                $current['check_constraints'][0]['CHECK_CLAUSE'] =
                    'id > 100';

                $result = $this->comparator->compare(
                    $baseline,
                    $current
                );

                $this->assert(
                    $result['summary']['added'] === 1,
                    'Summary must count one addition.'
                );

                $this->assert(
                    $result['summary']['removed'] === 1,
                    'Summary must count one removal.'
                );

                $this->assert(
                    $result['summary']['changed'] === 1,
                    'Summary must count one change.'
                );

                $this->assert(
                    $result['has_changes'] === true,
                    'Summary with changes must set has_changes.'
                );
            }
        );
    }

    /**
     * Fixture مشترک تمام تست‌ها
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
                    'TABLE_TYPE' => 'BASE TABLE',
                ],
            ],

            'columns' => [
                [
                    'TABLE_NAME' => 'users',
                    'COLUMN_NAME' => 'id',
                    'COLUMN_TYPE' => 'bigint',
                ],
            ],

            'indexes' => [],

            'foreign_keys' => [],

            'check_constraints' => [
                [
                    'TABLE_NAME' => 'users',
                    'CONSTRAINT_NAME' => 'chk_users_id',
                    'LEVEL' => 'Table',
                    'CHECK_CLAUSE' => 'id > 0',
                ],
            ],

            'views' => [],

            'triggers' => [],

            'routines' => [
                [
                    'ROUTINE_TYPE' => 'PROCEDURE',
                    'ROUTINE_NAME' => 'sample_routine',
                    'SPECIFIC_NAME' => 'sample_routine',
                    'ROUTINE_DEFINITION' => 'BEGIN SELECT 1; END',
                ],
            ],

            'events' => [
                [
                    'EVENT_NAME' => 'sample_event',
                    'EVENT_DEFINITION' => 'DO 1',
                    'STATUS' => 'ENABLED',
                    'EVENT_TYPE' => 'ONE TIME',
                ],
            ],
        ];
    }

    /**
     * ثبت نتیجه یک تست مستقل
     */
    private function check(string $name, callable $callback): void
    {
        try {
            $callback();

            $this->tests[$name] = [
                'success' => true,
                'message' => 'OK',
            ];
        } catch (Throwable $exception) {
            $this->tests[$name] = [
                'success' => false,
                'message' => $exception->getMessage(),
            ];
        }
    }

    /**
     * بررسی یک شرط
     */
    private function assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new InvalidArgumentException($message);
        }
    }

    /**
     * بررسی وقوع استثنا
     */
    private function assertThrows(
        callable $callback,
        string $message
    ): void {
        try {
            $callback();
        } catch (Throwable) {
            return;
        }

        throw new InvalidArgumentException($message);
    }
}