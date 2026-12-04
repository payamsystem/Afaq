<?php
declare(strict_types=1);

namespace App\Modules\Todos;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

/** Business rules and transactional orchestration for Todos. */
final class TodosService
{
    private TodosRepository $repository;

    public function __construct(TodosRepository $repository)
    {
        $this->repository = $repository;
    }

    public function taskStats(int $userId): array
    {
        $this->assertUser($userId);
        return $this->repository->getTaskStats($userId);
    }

    public function listTasks(int $userId, string $filter, int $categoryId, string $search, string $sort): array
    {
        $this->assertUser($userId);
        if (!in_array($filter, ['all','active','done','trash'], true)) $filter = 'active';
        if (!in_array($sort, ['default','newest','oldest','priority','due'], true)) $sort = 'default';
        $ownedCategory = $categoryId > 0 && $this->repository->categoryBelongsToUser($userId, $categoryId);
        $categoryId = $ownedCategory && $filter !== 'trash' ? $categoryId : 0;
        $search = trim($search);
        if (function_exists('mb_substr')) $search = mb_substr($search, 0, 500, 'UTF-8');
        else $search = substr($search, 0, 500);
        return $this->repository->getTaskList($userId, $filter, $categoryId > 0 ? $categoryId : null, $search, $sort);
    }

    /** Return one bounded page while keeping the legacy listTasks() API available. */
    public function listTasksPage(
        int $userId,
        string $filter,
        int $categoryId,
        string $search,
        string $sort,
        int $page = 1,
        int $perPage = 30
    ): array {
        $this->assertUser($userId);
        if (!in_array($perPage, [20, 30, 50], true)) $perPage = 30;
        $page = max(1, min(1000000, $page));
        if (!in_array($filter, ['all','active','done','trash'], true)) $filter = 'active';
        if (!in_array($sort, ['default','newest','oldest','priority','due'], true)) $sort = 'default';
        $ownedCategory = $categoryId > 0 && $this->repository->categoryBelongsToUser($userId, $categoryId);
        $categoryId = $ownedCategory && $filter !== 'trash' ? $categoryId : 0;
        $search = trim($search);
        if (function_exists('mb_substr')) $search = mb_substr($search, 0, 500, 'UTF-8');
        else $search = substr($search, 0, 500);

        $category = $categoryId > 0 ? $categoryId : null;
        $total = $this->repository->countTaskList($userId, $filter, $category, $search);
        $totalPages = max(1, (int)ceil($total / $perPage));
        if ($page > $totalPages) $page = $totalPages;
        $offset = ($page - 1) * $perPage;
        $items = $this->repository->getTaskList($userId, $filter, $category, $search, $sort, $perPage, $offset);

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
            'offset' => $offset,
        ];
    }

    public function findTaskForEdit(int $userId, int $taskId): ?array
    {
        $this->assertIds($userId, $taskId);
        return $this->repository->findTaskForEdit($userId, $taskId);
    }

    public function activeTaskCategoryCounts(int $userId): array
    {
        $this->assertUser($userId);
        return $this->repository->getActiveTaskCategoryCounts($userId);
    }

    public function categories(int $userId): array
    {
        $this->assertUser($userId);
        return $this->repository->getCategories($userId);
    }

    public function createCategory(int $userId, string $name, string $color): int
    {
        $name = trim($name);
        $this->validateCategoryInput($userId, $name, $color);
        return $this->repository->transaction(function () use ($userId, $name, $color): int {
            return $this->repository->createCategory($userId, $name, $color);
        });
    }

    public function updateCategory(int $userId, int $categoryId, string $name, string $color): void
    {
        $name = trim($name);
        $this->assertIds($userId, $categoryId);
        $this->validateCategoryInput($userId, $name, $color);
        $this->repository->transaction(function () use ($userId, $categoryId, $name, $color): void {
            $this->repository->updateCategory($userId, $categoryId, $name, $color);
        });
    }

    public function deleteCategory(int $userId, int $categoryId): void
    {
        $this->assertIds($userId, $categoryId);
        $this->repository->transaction(function () use ($userId, $categoryId): void {
            $this->repository->deleteCategory($userId, $categoryId);
        });
    }

    public function create(int $userId, array $data): int
    {
        $this->assertUser($userId);
        $this->validateData($userId, $data);
        return $this->repository->createTask($userId, $data);
    }

    public function update(int $userId, int $taskId, array $data): void
    {
        $this->assertIds($userId, $taskId);
        $this->validateData($userId, $data);
        $this->repository->transaction(function () use ($userId, $taskId, $data): void {
            $root = $this->repository->findOwnedTask($userId, $taskId, true);
            if (!$root || !empty($root['deleted_at'])) throw new RuntimeException('کار موردنظر پیدا نشد یا قابل ویرایش نیست.');
            $this->repository->updateTask($userId, $taskId, $data);
            $root = array_merge($root, $data);
            $this->syncFutureOccurrences($userId, $root, $data);
        });
    }

    public function toggle(int $userId, int $taskId): bool
    {
        $this->assertIds($userId, $taskId);
        return $this->repository->transaction(function () use ($userId, $taskId): bool {
            $task = $this->repository->findOwnedTask($userId, $taskId, true);
            if (!$task || !empty($task['deleted_at'])) throw new RuntimeException('کار پیدا نشد.');
            $done = (int)$task['is_done'] !== 1;
            $this->repository->setDone($userId, $taskId, $done);
            if ($done && ($task['repeat_type'] ?? 'none') !== 'none' && !empty($task['due_at'])) {
                $nextDate = $this->nextRepeatDate($task);
                if ($nextDate !== null && $this->canCreateNext($task, $nextDate)) {
                    $children = $this->repository->lockChildren($userId, $taskId);
                    if (count($children) > 1) throw new RuntimeException('زنجیره تکرار این کار ناسازگار است.');
                    if (!$children) $this->repository->insertNextOccurrence($userId, $task, $nextDate);
                }
            }
            return $done;
        });
    }

    public function softDelete(int $userId, int $taskId): void
    {
        $this->assertIds($userId, $taskId);
        $this->repository->softDelete($userId, $taskId);
    }

    public function restore(int $userId, int $taskId): void
    {
        $this->assertIds($userId, $taskId);
        $this->repository->restore($userId, $taskId);
    }

    public function permanentDelete(int $userId, int $taskId): void
    {
        $this->assertIds($userId, $taskId);
        $this->repository->transaction(function () use ($userId, $taskId): void {
            $this->repository->permanentDelete($userId, $taskId);
        });
    }

    public function bulkUpdate(int $userId, array $ids, string $operation, $value = null): int
    {
        $this->assertUser($userId);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool { return $id > 0; })));
        if (!$ids) throw new RuntimeException('حداقل یک کار را انتخاب کنید.');
        if (count($ids) > 100) throw new RuntimeException('در هر بار حداکثر ۱۰۰ کار را می‌توانید انتخاب کنید.');
        if (!in_array($operation, ['delete', 'priority', 'category'], true)) throw new RuntimeException('نوع عملیات گروهی معتبر نیست.');
        if ($operation === 'priority' && !in_array($value, ['low', 'medium', 'high'], true)) throw new RuntimeException('اولویت انتخاب‌شده معتبر نیست.');
        if ($operation === 'category' && $value !== null && (!$this->isPositiveInteger($value) || !$this->repository->categoryBelongsToUser($userId, (int)$value))) throw new RuntimeException('دسته‌بندی انتخاب‌شده معتبر نیست.');
        return $this->repository->transaction(function () use ($userId, $ids, $operation, $value): int {
            return $this->repository->bulkUpdate($userId, $ids, $operation, $value);
        });
    }

    private function syncFutureOccurrences(int $userId, array $root, array $data): void
    {
        $visited = [(int)$root['id'] => true];
        $current = $root;
        for ($count = 0; $count < 500; $count++) {
            $children = $this->repository->lockChildren($userId, (int)$current['id']);
            if (count($children) > 1) throw new RuntimeException('زنجیره تکرار این کار ناسازگار است؛ ویرایش متوقف شد.');
            if (!$children) return;
            $child = $children[0];
            $childId = (int)$child['id'];
            if (isset($visited[$childId])) throw new RuntimeException('در زنجیره تکرار، حلقه شناسایی شد.');
            $visited[$childId] = true;
            if (empty($child['deleted_at']) && (int)$child['is_done'] !== 1) {
                if (($data['repeat_type'] ?? 'none') === 'none') {
                    $this->repository->trashFutureOccurrence($userId, $childId);
                } else {
                    $futureData = $data;
                    $futureData['due_at'] = $child['due_at'];
                    $this->repository->updateFutureOccurrence($userId, $childId, $futureData);
                }
            }
            $current = $child;
        }
        throw new RuntimeException('تعداد رخدادهای تکرار بیش از حد مجاز است.');
    }

    private function nextRepeatDate(array $task): ?string
    {
        if (empty($task['due_at'])) return null;
        try { $date = new DateTimeImmutable((string)$task['due_at']); } catch (Throwable $e) { return null; }
        $interval = max(1, (int)($task['repeat_interval'] ?? 1));
        switch ((string)($task['repeat_type'] ?? 'none')) {
            case 'daily': return $date->modify('+' . $interval . ' days')->format('Y-m-d');
            case 'weekly': return $date->modify('+' . $interval . ' weeks')->format('Y-m-d');
            case 'monthly':
                $monthIndex = ((int)$date->format('Y') * 12 + (int)$date->format('n') - 1) + $interval;
                $year = intdiv($monthIndex, 12); $month = ($monthIndex % 12) + 1;
                return sprintf('%04d-%02d-%02d', $year, $month, min((int)$date->format('j'), cal_days_in_month(CAL_GREGORIAN, $month, $year)));
            case 'yearly':
                $year = (int)$date->format('Y') + $interval; $month = (int)$date->format('n');
                return sprintf('%04d-%02d-%02d', $year, $month, min((int)$date->format('j'), cal_days_in_month(CAL_GREGORIAN, $month, $year)));
            case 'custom':
                $days = array_filter(array_map('intval', explode(',', (string)($task['repeat_weekdays'] ?? ''))), static function (int $day): bool { return $day >= 0 && $day <= 6; });
                if (!$days) return null;
                for ($i = 1; $i <= 7; $i++) {
                    $candidate = $date->modify('+' . $i . ' days');
                    if (in_array((int)$candidate->format('w'), $days, true)) return $candidate->format('Y-m-d');
                }
                return null;
        }
        return null;
    }

    private function canCreateNext(array $task, string $nextDate): bool
    {
        $nextCount = (int)($task['repeat_count'] ?? 0) + 1;
        if (($task['repeat_end_type'] ?? 'never') === 'after_count' && !empty($task['repeat_end_count']) && $nextCount >= (int)$task['repeat_end_count']) return false;
        if (($task['repeat_end_type'] ?? 'never') === 'on_date' && !empty($task['repeat_until']) && $nextDate > substr((string)$task['repeat_until'], 0, 10)) return false;
        return true;
    }

    private function validateData(int $userId, array $data): void
    {
        $required = ['title','content','priority','due_at','category_id','repeat_type','repeat_interval','repeat_end_type','repeat_end_count','repeat_until','repeat_weekdays'];
        foreach ($required as $key) {
            if (!array_key_exists($key, $data)) throw new RuntimeException('اطلاعات کار کامل نیست.');
        }
        $titleLength = is_string($data['title']) ? (function_exists('mb_strlen') ? mb_strlen($data['title'], 'UTF-8') : strlen($data['title'])) : 0;
        if (!is_string($data['title']) || trim($data['title']) === '' || $titleLength > 250) throw new RuntimeException('عنوان کار معتبر نیست.');
        if (!is_string($data['content']) || (function_exists('mb_strlen') ? mb_strlen($data['content'], 'UTF-8') : strlen($data['content'])) > 10000) throw new RuntimeException('توضیحات کار معتبر نیست.');
        if (!in_array($data['priority'], ['low','medium','high'], true)) throw new RuntimeException('اولویت کار معتبر نیست.');
        if (!in_array($data['repeat_type'], ['none','daily','weekly','monthly','yearly','custom'], true)) throw new RuntimeException('الگوی تکرار معتبر نیست.');
        if (!in_array($data['repeat_end_type'], ['never','after_count','on_date'], true)) throw new RuntimeException('پایان تکرار معتبر نیست.');
        if (!is_numeric($data['repeat_interval']) || (int)$data['repeat_interval'] < 1 || (int)$data['repeat_interval'] > 365) throw new RuntimeException('فاصله تکرار معتبر نیست.');
        if ($data['category_id'] !== null) {
            $categoryId = filter_var($data['category_id'], FILTER_VALIDATE_INT);
            if ($categoryId === false || $categoryId <= 0 || !$this->repository->categoryBelongsToUser($userId, (int)$categoryId)) {
                throw new RuntimeException('دسته‌بندی انتخاب‌شده معتبر نیست.');
            }
        }
        if ($data['due_at'] !== null && !$this->isDateTimeValue($data['due_at'])) throw new RuntimeException('تاریخ سررسید معتبر نیست.');
        if ($data['repeat_end_type'] === 'after_count') {
            if (!is_numeric($data['repeat_end_count']) || (int)$data['repeat_end_count'] < 2 || (int)$data['repeat_end_count'] > 10000) throw new RuntimeException('تعداد تکرار معتبر نیست.');
        }
        if ($data['repeat_end_type'] === 'on_date') {
            if (!$this->isDateValue($data['repeat_until'])) throw new RuntimeException('تاریخ پایان تکرار معتبر نیست.');
            if ($data['due_at'] !== null && substr((string)$data['repeat_until'], 0, 10) < substr((string)$data['due_at'], 0, 10)) {
                throw new RuntimeException('تاریخ پایان تکرار نمی‌تواند قبل از موعد اولین کار باشد.');
            }
        }
        if ($data['repeat_type'] === 'custom') {
            if (!is_string($data['repeat_weekdays']) || !preg_match('/^(?:[0-6](?:,[0-6])*)$/', $data['repeat_weekdays'])) throw new RuntimeException('روزهای تکرار سفارشی معتبر نیستند.');
            $days = explode(',', $data['repeat_weekdays']);
            if (count($days) !== count(array_unique($days))) throw new RuntimeException('روزهای تکرار سفارشی تکراری هستند.');
        }
    }

    private function validateCategoryInput(int $userId, string $name, string $color): void
    {
        $this->assertUser($userId);
        $name = trim($name);
        $length = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($name === '' || $length > 100) throw new RuntimeException('نام دسته‌بندی معتبر نیست.');
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) throw new RuntimeException('رنگ دسته معتبر نیست.');
    }

    private function isPositiveInteger($value): bool
    {
        $validated = filter_var($value, FILTER_VALIDATE_INT);
        return $validated !== false && $validated > 0;
    }

    private function isDateValue($value): bool
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function isDateTimeValue($value): bool
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2} 00:00:00$/', $value)) return false;
        return $this->isDateValue(substr($value, 0, 10));
    }

    private function assertUser(int $userId): void
    {
        if ($userId <= 0) throw new RuntimeException('کاربر معتبر نیست.');
    }

    private function assertIds(int $userId, int $taskId): void
    {
        $this->assertUser($userId);
        if ($taskId <= 0) throw new RuntimeException('شناسه کار معتبر نیست.');
    }
}
