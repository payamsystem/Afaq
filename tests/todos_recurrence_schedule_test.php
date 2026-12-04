<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/Modules/Todos/RecurrenceSchedule.php';

use App\Modules\Todos\RecurrenceSchedule;

$assertSame = static function ($expected, $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$cases = [
    ['daily interval 1', ['repeat_type'=>'daily','repeat_interval'=>1,'due_at'=>'2026-12-01 00:00:00'], '2026-12-02'],
    ['daily interval 3', ['repeat_type'=>'daily','repeat_interval'=>3,'due_at'=>'2026-12-01 00:00:00'], '2026-12-04'],
    ['weekly interval 2', ['repeat_type'=>'weekly','repeat_interval'=>2,'due_at'=>'2026-12-01 00:00:00'], '2026-12-15'],
    ['monthly month-end clamp', ['repeat_type'=>'monthly','repeat_interval'=>1,'due_at'=>'2026-01-31 00:00:00'], '2026-02-28'],
    ['monthly year rollover', ['repeat_type'=>'monthly','repeat_interval'=>2,'due_at'=>'2026-11-30 00:00:00'], '2027-01-30'],
    ['yearly leap-day clamp', ['repeat_type'=>'yearly','repeat_interval'=>1,'due_at'=>'2024-02-29 00:00:00'], '2025-02-28'],
    ['custom next weekday', ['repeat_type'=>'custom','due_at'=>'2026-12-04 00:00:00','repeat_weekdays'=>'1,5'], '2026-12-07'],
    ['custom same weekday means next week', ['repeat_type'=>'custom','due_at'=>'2026-12-04 00:00:00','repeat_weekdays'=>'5'], '2026-12-11'],
    ['custom invalid weekday list', ['repeat_type'=>'custom','due_at'=>'2026-12-04 00:00:00','repeat_weekdays'=>'8,-1'], null],
    ['missing due date', ['repeat_type'=>'daily','repeat_interval'=>1,'due_at'=>null], null],
    ['unknown repeat type', ['repeat_type'=>'quarterly','repeat_interval'=>1,'due_at'=>'2026-12-01 00:00:00'], null],
];

foreach ($cases as [$name, $task, $expected]) {
    $assertSame($expected, RecurrenceSchedule::nextDate($task), 'Date calculation: ' . $name . '.');
}

$assertSame(true, RecurrenceSchedule::canCreateNext(['repeat_count'=>0,'repeat_end_type'=>'after_count','repeat_end_count'=>3], '2026-12-02'), 'Before count limit.');
$assertSame(true, RecurrenceSchedule::canCreateNext(['repeat_count'=>1,'repeat_end_type'=>'after_count','repeat_end_count'=>3], '2026-12-03'), 'Last allowed generated occurrence.');
$assertSame(false, RecurrenceSchedule::canCreateNext(['repeat_count'=>2,'repeat_end_type'=>'after_count','repeat_end_count'=>3], '2026-12-04'), 'Count limit must stop subsequent occurrence.');
$assertSame(true, RecurrenceSchedule::canCreateNext(['repeat_count'=>0,'repeat_end_type'=>'on_date','repeat_until'=>'2026-12-05'], '2026-12-05'), 'Occurrence on boundary date is allowed.');
$assertSame(false, RecurrenceSchedule::canCreateNext(['repeat_count'=>0,'repeat_end_type'=>'on_date','repeat_until'=>'2026-12-05'], '2026-12-06'), 'Occurrence after boundary date is rejected.');
$assertSame(true, RecurrenceSchedule::canCreateNext(['repeat_count'=>999,'repeat_end_type'=>'never'], '2028-01-01'), 'Unbounded series remains allowed.');

echo count($cases) . " recurrence date cases and 6 boundary cases passed.\n";
