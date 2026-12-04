<?php
declare(strict_types=1);

namespace App\Modules\Todos;

use DateTimeImmutable;
use Throwable;

/**
 * Pure recurrence calculations for the legacy parent_task_id occurrence chain.
 * This class deliberately does not read or write recurrence_rules tables.
 */
final class RecurrenceSchedule
{
    /**
     * Calculate the next date using the same rules as the legacy Todos page.
     * Monthly/yearly dates are clamped to the target month's last day, and the
     * next calculation continues from the current occurrence date.
     */
    public static function nextDate(array $task): ?string
    {
        if (empty($task['due_at'])) {
            return null;
        }

        try {
            $date = new DateTimeImmutable((string) $task['due_at']);
        } catch (Throwable $exception) {
            return null;
        }

        $interval = max(1, (int) ($task['repeat_interval'] ?? 1));

        switch ((string) ($task['repeat_type'] ?? 'none')) {
            case 'daily':
                return $date->modify('+' . $interval . ' days')->format('Y-m-d');

            case 'weekly':
                return $date->modify('+' . $interval . ' weeks')->format('Y-m-d');

            case 'monthly':
                $monthIndex = ((int) $date->format('Y') * 12 + (int) $date->format('n') - 1) + $interval;
                $year = intdiv($monthIndex, 12);
                $month = ($monthIndex % 12) + 1;
                $day = min((int) $date->format('j'), cal_days_in_month(CAL_GREGORIAN, $month, $year));
                return sprintf('%04d-%02d-%02d', $year, $month, $day);

            case 'yearly':
                $year = (int) $date->format('Y') + $interval;
                $month = (int) $date->format('n');
                $day = min((int) $date->format('j'), cal_days_in_month(CAL_GREGORIAN, $month, $year));
                return sprintf('%04d-%02d-%02d', $year, $month, $day);

            case 'custom':
                $days = array_values(array_unique(array_filter(
                    array_map('intval', explode(',', (string) ($task['repeat_weekdays'] ?? ''))),
                    static function (int $day): bool {
                        return $day >= 0 && $day <= 6;
                    }
                )));
                if (!$days) {
                    return null;
                }

                // PHP weekday numbering is retained for compatibility:
                // Sunday = 0 ... Saturday = 6.
                for ($offset = 1; $offset <= 7; $offset++) {
                    $candidate = $date->modify('+' . $offset . ' days');
                    if (in_array((int) $candidate->format('w'), $days, true)) {
                        return $candidate->format('Y-m-d');
                    }
                }
                return null;
        }

        return null;
    }

    /** Determine whether another occurrence is allowed by the series boundary. */
    public static function canCreateNext(array $task, string $nextDate): bool
    {
        $nextCount = (int) ($task['repeat_count'] ?? 0) + 1;

        if (
            ($task['repeat_end_type'] ?? 'never') === 'after_count'
            && !empty($task['repeat_end_count'])
            && $nextCount >= (int) $task['repeat_end_count']
        ) {
            return false;
        }

        if (
            ($task['repeat_end_type'] ?? 'never') === 'on_date'
            && !empty($task['repeat_until'])
            && $nextDate > substr((string) $task['repeat_until'], 0, 10)
        ) {
            return false;
        }

        return true;
    }
}
