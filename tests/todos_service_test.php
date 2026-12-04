<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/Modules/Todos/TodosRepository.php';
require_once __DIR__ . '/../app/Modules/Todos/TodosService.php';

use App\Modules\Todos\TodosService;

$reflection = new ReflectionClass(TodosService::class);
$service = $reflection->newInstanceWithoutConstructor();
$nextMethod = $reflection->getMethod('nextRepeatDate');
$nextMethod->setAccessible(true);
$canMethod = $reflection->getMethod('canCreateNext');
$canMethod->setAccessible(true);
$validateMethod = $reflection->getMethod('validateData');
$validateMethod->setAccessible(true);

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$cases = [
    [['repeat_type'=>'daily','due_at'=>'2026-12-01 00:00:00','repeat_interval'=>1], '2026-12-02'],
    [['repeat_type'=>'weekly','due_at'=>'2026-12-01 00:00:00','repeat_interval'=>2], '2026-12-15'],
    [['repeat_type'=>'monthly','due_at'=>'2026-01-31 00:00:00','repeat_interval'=>1], '2026-02-28'],
    [['repeat_type'=>'yearly','due_at'=>'2024-02-29 00:00:00','repeat_interval'=>1], '2025-02-28'],
    [['repeat_type'=>'custom','due_at'=>'2026-12-04 00:00:00','repeat_interval'=>1,'repeat_weekdays'=>'1,5'], '2026-12-07'],
];
foreach ($cases as $index => [$task, $expected]) {
    $assert($nextMethod->invoke($service, $task) === $expected, 'Recurrence date case ' . ($index + 1) . ' failed.');
}
$assert($canMethod->invoke($service, ['repeat_count'=>0,'repeat_end_type'=>'after_count','repeat_end_count'=>2], '2026-12-05') === true, 'First bounded occurrence should be allowed.');
$assert($canMethod->invoke($service, ['repeat_count'=>1,'repeat_end_type'=>'after_count','repeat_end_count'=>2], '2026-12-06') === false, 'Occurrence limit should stop the next occurrence.');
$assert($canMethod->invoke($service, ['repeat_count'=>0,'repeat_end_type'=>'on_date','repeat_until'=>'2026-12-05'], '2026-12-05') === true, 'Occurrence on end date should be allowed.');
$assert($canMethod->invoke($service, ['repeat_count'=>0,'repeat_end_type'=>'on_date','repeat_until'=>'2026-12-05'], '2026-12-06') === false, 'Occurrence after end date should be blocked.');

$valid = [
    'title'=>'کار آزمایشی', 'content'=>'توضیح', 'priority'=>'medium', 'due_at'=>'2026-12-04 00:00:00',
    'category_id'=>null, 'repeat_type'=>'custom', 'repeat_interval'=>1, 'repeat_end_type'=>'on_date',
    'repeat_end_count'=>null, 'repeat_until'=>'2026-12-20', 'repeat_weekdays'=>'1,5',
];
$validateMethod->invoke($service, 1, $valid);
$invalid = $valid;
$invalid['repeat_weekdays'] = '1,1';
$thrown = false;
try { $validateMethod->invoke($service, 1, $invalid); } catch (Throwable $e) { $thrown = true; }
$assert($thrown, 'Duplicate custom weekdays must be rejected.');
$invalid = $valid;
$invalid['due_at'] = '2026-02-30 00:00:00';
$thrown = false;
try { $validateMethod->invoke($service, 1, $invalid); } catch (Throwable $e) { $thrown = true; }
$assert($thrown, 'Impossible Gregorian date must be rejected.');

echo "12 Todos service tests passed.\n";
