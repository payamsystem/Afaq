<?php
declare(strict_types=1);

namespace App\Core\Database;

use JsonException;
use RuntimeException;

final class SchemaComparator
{
    /**
     * کلیدهای هویتی هر بخش.
     *
     * این کلیدها باید با ستون‌های واقعی Snapshotter
     * کاملاً هماهنگ باشند.
     */
    private const SECTION_KEYS = [
        'tables' => [
            'TABLE_NAME',
        ],

        'columns' => [
            'TABLE_NAME',
            'COLUMN_NAME',
        ],

        'indexes' => [
            'TABLE_NAME',
            'INDEX_NAME',
            'SEQ_IN_INDEX',
        ],

        'foreign_keys' => [
            'TABLE_NAME',
            'CONSTRAINT_NAME',
            'ORDINAL_POSITION',
        ],

        'check_constraints' => [
            'TABLE_NAME',
            'CONSTRAINT_NAME',
        ],

        'views' => [
            'TABLE_NAME',
        ],

        'triggers' => [
            'TRIGGER_NAME',
        ],

        'routines' => [
            'ROUTINE_TYPE',
            'ROUTINE_NAME',
            'SPECIFIC_NAME',
        ],

        'events' => [
            'EVENT_NAME',
        ],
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

    /**
     * مقایسه دو Snapshot.
     */
    public function compare(
        array $baseline,
        array $current
    ): array {
        $this->validateSnapshot($baseline, 'Baseline');
        $this->validateSnapshot($current, 'Current');

        $result = [
            'has_changes' => false,

            'summary' => [
                'added' => 0,
                'removed' => 0,
                'changed' => 0,
            ],

            'sections' => [],
        ];

        foreach (self::REQUIRED_SECTIONS as $section) {
            if ($section === 'database') {
                $diff = $this->compareDatabase(
                    $baseline['database'],
                    $current['database']
                );
            } else {
                $diff = $this->compareRows(
                    $section,
                    $baseline[$section],
                    $current[$section]
                );
            }

            $result['sections'][$section] = $diff;

            $result['summary']['added'] += count(
                $diff['added']
            );

            $result['summary']['removed'] += count(
                $diff['removed']
            );

            $result['summary']['changed'] += count(
                $diff['changed']
            );
        }

        $result['has_changes'] =
            $result['summary']['added'] > 0
            || $result['summary']['removed'] > 0
            || $result['summary']['changed'] > 0;

        return $result;
    }

    /**
     * مقایسه ردیف‌های یک بخش.
     */
    private function compareRows(
        string $section,
        array $baselineRows,
        array $currentRows
    ): array {
        $keys = self::SECTION_KEYS[$section];

        $baselineMap = $this->indexRows(
            $baselineRows,
            $keys,
            $section
        );

        $currentMap = $this->indexRows(
            $currentRows,
            $keys,
            $section
        );

        $added = [];
        $removed = [];
        $changed = [];

        foreach ($currentMap as $identity => $currentRow) {
            if (!array_key_exists($identity, $baselineMap)) {
                $added[] = $currentRow;
                continue;
            }

            $baselineRow = $baselineMap[$identity];

            if ($baselineRow !== $currentRow) {
                $changed[] = [
                    'key' => $identity,
                    'before' => $baselineRow,
                    'after' => $currentRow,
                ];
            }
        }

        foreach ($baselineMap as $identity => $baselineRow) {
            if (!array_key_exists($identity, $currentMap)) {
                $removed[] = $baselineRow;
            }
        }

        return [
            'added' => $added,
            'removed' => $removed,
            'changed' => $changed,
        ];
    }

    /**
     * ایجاد Map بر اساس کلید هویتی.
     *
     * ترتیب ردیف‌ها و ترتیب کلیدهای associative
     * نباید در نتیجه مقایسه تأثیر بگذارد.
     */
    private function indexRows(
        array $rows,
        array $keys,
        string $section
    ): array {
        $indexed = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new RuntimeException(
                    "ردیف نامعتبر در بخش {$section}."
                );
            }

            $identity = [];

            foreach ($keys as $key) {
                if (!array_key_exists($key, $row)) {
                    throw new RuntimeException(
                        "فیلد هویتی {$key} در بخش {$section} وجود ندارد."
                    );
                }

                if (
                    $row[$key] === null
                    || $row[$key] === ''
                ) {
                    throw new RuntimeException(
                        "فیلد هویتی {$key} در بخش {$section} خالی است."
                    );
                }

                $identity[$key] = $row[$key];
            }

            $encodedIdentity = $this->encodeIdentity(
                $identity,
                $section
            );

            if (array_key_exists($encodedIdentity, $indexed)) {
                throw new RuntimeException(
                    "کلید هویتی تکراری در بخش {$section} پیدا شد."
                );
            }

            // مرتب‌سازی کلیدهای هر ردیف
            ksort($row);

            $indexed[$encodedIdentity] = $row;
        }

        // مرتب‌سازی کلیدهای Map
        ksort($indexed);

        return $indexed;
    }

    /**
     * مقایسه مشخصات دیتابیس.
     */
    private function compareDatabase(
        array $baseline,
        array $current
    ): array {
        ksort($baseline);
        ksort($current);

        $changed = [];

        $allKeys = array_unique(
            array_merge(
                array_keys($baseline),
                array_keys($current)
            )
        );

        sort($allKeys);

        foreach ($allKeys as $key) {
            $baselineExists = array_key_exists(
                $key,
                $baseline
            );

            $currentExists = array_key_exists(
                $key,
                $current
            );

            $before = $baselineExists
                ? $baseline[$key]
                : null;

            $after = $currentExists
                ? $current[$key]
                : null;

            if (
                $baselineExists !== $currentExists
                || $before !== $after
            ) {
                $changed[] = [
                    'field' => $key,
                    'before' => $before,
                    'after' => $after,
                ];
            }
        }

        return [
            'added' => [],
            'removed' => [],
            'changed' => $changed,
        ];
    }

    /**
     * اعتبارسنجی کامل Snapshot.
     */
    private function validateSnapshot(
        array $snapshot,
        string $label
    ): void {
        foreach (self::REQUIRED_SECTIONS as $section) {
            if (!array_key_exists($section, $snapshot)) {
                throw new RuntimeException(
                    "{$label}: بخش {$section} در Snapshot وجود ندارد."
                );
            }

            if (!is_array($snapshot[$section])) {
                throw new RuntimeException(
                    "{$label}: ساختار بخش {$section} معتبر نیست."
                );
            }
        }

        foreach (self::SECTION_KEYS as $section => $keys) {
            foreach ($snapshot[$section] as $row) {
                if (!is_array($row)) {
                    throw new RuntimeException(
                        "{$label}: ردیف نامعتبر در بخش {$section}."
                    );
                }

                foreach ($keys as $key) {
                    if (!array_key_exists($key, $row)) {
                        throw new RuntimeException(
                            "{$label}: فیلد {$key} در بخش {$section} وجود ندارد."
                        );
                    }

                    if (
                        $row[$key] === null
                        || $row[$key] === ''
                    ) {
                        throw new RuntimeException(
                            "{$label}: فیلد هویتی {$key} در بخش {$section} خالی است."
                        );
                    }
                }
            }
        }
    }

    /**
     * تولید کلید پایدار برای هویت ردیف.
     */
    private function encodeIdentity(
        array $identity,
        string $section
    ): string {
        try {
            return json_encode(
                $identity,
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                "ساخت کلید هویتی بخش {$section} ناموفق بود.",
                0,
                $exception
            );
        }
    }
}
