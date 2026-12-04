<?php
declare(strict_types=1);

namespace App\Modules\Todos;

use PDO;
use RuntimeException;

/** Persistence operations for task records. All queries are scoped to the owner. */
final class TodosRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function pdo(): PDO { return $this->pdo; }

    public function getTaskStats(int $userId): array
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) AS total,
            COALESCE(SUM(is_done=0),0) AS active,
            COALESCE(SUM(is_done=1),0) AS done,
            COALESCE(SUM(is_done=0 AND due_at IS NOT NULL AND due_at < CURDATE()),0) AS overdue
            FROM items WHERE user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL");
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: ['total'=>0,'active'=>0,'done'=>0,'overdue'=>0];
    }

    public function getTaskList(
        int $userId,
        string $filter,
        ?int $categoryId,
        string $search,
        string $sort,
        ?int $limit = null,
        int $offset = 0
    ): array {
        [$where, $params] = $this->buildTaskListCriteria($userId, $filter, $categoryId, $search);
        $sortOptions = [
            'default' => "CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END, (due_at IS NULL) ASC, due_at ASC, created_at DESC, id DESC",
            'newest' => 'created_at DESC, id DESC',
            'oldest' => 'created_at ASC, id ASC',
            'priority' => "CASE priority WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END, created_at DESC, id DESC",
            'due' => '(due_at IS NULL) ASC, due_at ASC, created_at DESC, id DESC',
        ];
        if (!isset($sortOptions[$sort])) $sort = 'default';

        $sql = "SELECT * FROM items WHERE $where ORDER BY {$sortOptions[$sort]}";
        if ($limit !== null) {
            if ($limit < 1 || $limit > 100 || $offset < 0) {
                throw new RuntimeException('محدوده صفحه‌بندی معتبر نیست.');
            }
            // Values are strictly validated integers; embedding avoids driver-specific LIMIT binding behavior.
            $sql .= ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countTaskList(int $userId, string $filter, ?int $categoryId, string $search): int
    {
        [$where, $params] = $this->buildTaskListCriteria($userId, $filter, $categoryId, $search);
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM items WHERE $where");
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /** Build the identical owner-scoped predicate for list and count queries. */
    private function buildTaskListCriteria(int $userId, string $filter, ?int $categoryId, string $search): array
    {
        $where = "user_id=? AND item_type='task' AND remind_at IS NULL";
        $params = [$userId];
        $where .= $filter === 'trash' ? ' AND deleted_at IS NOT NULL' : ' AND deleted_at IS NULL';
        if ($filter === 'active') $where .= ' AND is_done=0';
        if ($filter === 'done') $where .= ' AND is_done=1';
        if ($categoryId !== null && $filter !== 'trash') {
            $where .= ' AND category_id=?';
            $params[] = $categoryId;
        }
        if ($search !== '') {
            $where .= ' AND (title LIKE ? OR content LIKE ?)';
            $term = '%' . $search . '%';
            $params[] = $term;
            $params[] = $term;
        }
        return [$where, $params];
    }

    public function findTaskForEdit(int $userId, int $taskId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$taskId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getActiveTaskCategoryCounts(int $userId): array
    {
        $stmt = $this->pdo->prepare("SELECT category_id, COUNT(*) AS total FROM items
            WHERE user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL
            AND category_id IS NOT NULL GROUP BY category_id");
        $stmt->execute([$userId]);
        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $counts[(int)$row['category_id']] = (int)$row['total'];
        return $counts;
    }

    public function getCategories(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM categories WHERE user_id=? ORDER BY name');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createCategory(int $userId, string $name, string $color): int
    {
        $check = $this->pdo->prepare('SELECT id FROM categories WHERE user_id=? AND LOWER(name)=LOWER(?) LIMIT 1 FOR UPDATE');
        $check->execute([$userId, $name]);
        if ($check->fetchColumn()) throw new RuntimeException('این نام دسته‌بندی قبلاً ثبت شده است.');
        $stmt = $this->pdo->prepare('INSERT INTO categories (user_id,name,color) VALUES (?,?,?)');
        $stmt->execute([$userId, $name, $color]);
        return (int)$this->pdo->lastInsertId();
    }

    public function updateCategory(int $userId, int $categoryId, string $name, string $color): void
    {
        $lock = $this->pdo->prepare('SELECT id FROM categories WHERE id=? AND user_id=? FOR UPDATE');
        $lock->execute([$categoryId, $userId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('دسته‌بندی پیدا نشد.');
        $check = $this->pdo->prepare('SELECT id FROM categories WHERE user_id=? AND LOWER(name)=LOWER(?) AND id<>? LIMIT 1 FOR UPDATE');
        $check->execute([$userId, $name, $categoryId]);
        if ($check->fetchColumn()) throw new RuntimeException('این نام دسته‌بندی قبلاً ثبت شده است.');
        $this->pdo->prepare('UPDATE categories SET name=?, color=? WHERE id=? AND user_id=?')
            ->execute([$name, $color, $categoryId, $userId]);
    }

    public function deleteCategory(int $userId, int $categoryId): void
    {
        $lock = $this->pdo->prepare('SELECT id FROM categories WHERE id=? AND user_id=? FOR UPDATE');
        $lock->execute([$categoryId, $userId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('دسته‌بندی پیدا نشد.');
        // The composite FK (category_id, user_id) covers every item_type.
        $this->pdo->prepare('UPDATE items SET category_id=NULL WHERE category_id=? AND user_id=?')
            ->execute([$categoryId, $userId]);
        $stmt = $this->pdo->prepare('DELETE FROM categories WHERE id=? AND user_id=?');
        $stmt->execute([$categoryId, $userId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('حذف دسته‌بندی انجام نشد.');
    }

    public function categoryBelongsToUser(int $userId, int $categoryId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM categories WHERE id=? AND user_id=? LIMIT 1');
        $stmt->execute([$categoryId, $userId]);
        return (bool)$stmt->fetchColumn();
    }

    public function findOwnedTask(int $userId, int $taskId, bool $lock = false): ?array
    {
        $sql = "SELECT * FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL";
        if ($lock) $sql .= ' FOR UPDATE';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$taskId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function createTask(int $userId, array $data): int
    {
        $stmt = $this->pdo->prepare("INSERT INTO items
            (user_id, item_type, title, content, priority, due_at, category_id,
             repeat_type, repeat_interval, repeat_end_type, repeat_end_count, repeat_until, repeat_weekdays, remind_at)
            VALUES (?, 'task', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)");
        $stmt->execute([
            $userId, $data['title'], $data['content'], $data['priority'], $data['due_at'], $data['category_id'],
            $data['repeat_type'], $data['repeat_interval'], $data['repeat_end_type'], $data['repeat_end_count'],
            $data['repeat_until'], $data['repeat_weekdays'],
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function updateTask(int $userId, int $taskId, array $data): void
    {
        $stmt = $this->pdo->prepare("UPDATE items SET title=?, content=?, priority=?, due_at=?, category_id=?,
            repeat_type=?, repeat_interval=?, repeat_end_type=?, repeat_end_count=?, repeat_until=?, repeat_weekdays=?
            WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL");
        $stmt->execute([
            $data['title'], $data['content'], $data['priority'], $data['due_at'], $data['category_id'],
            $data['repeat_type'], $data['repeat_interval'], $data['repeat_end_type'], $data['repeat_end_count'],
            $data['repeat_until'], $data['repeat_weekdays'], $taskId, $userId,
        ]);
        if ($stmt->rowCount() === 0 && !$this->isTaskEditable($userId, $taskId)) {
            throw new RuntimeException('کار موردنظر پیدا نشد یا قابل ویرایش نیست.');
        }
    }

    public function isTaskEditable(int $userId, int $taskId): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$taskId, $userId]);
        return (bool)$stmt->fetchColumn();
    }

    public function setDone(int $userId, int $taskId, bool $done): void
    {
        $stmt = $this->pdo->prepare("UPDATE items SET is_done=? WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL");
        $stmt->execute([$done ? 1 : 0, $taskId, $userId]);
        if ($stmt->rowCount() === 0) {
            $check = $this->pdo->prepare("SELECT 1 FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL AND is_done=? LIMIT 1");
            $check->execute([$taskId, $userId, $done ? 1 : 0]);
            if (!$check->fetchColumn()) throw new RuntimeException('کار پیدا نشد.');
        }
    }

    public function softDelete(int $userId, int $taskId): void
    {
        $stmt = $this->pdo->prepare("UPDATE items SET deleted_at=NOW() WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL");
        $stmt->execute([$taskId, $userId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('کار پیدا نشد یا قبلاً حذف شده است.');
    }

    public function restore(int $userId, int $taskId): void
    {
        $stmt = $this->pdo->prepare("UPDATE items SET deleted_at=NULL WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NOT NULL");
        $stmt->execute([$taskId, $userId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('کار قابل بازیابی پیدا نشد.');
    }

    public function lockChildren(int $userId, int $parentId): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM items WHERE parent_task_id=? AND user_id=? AND item_type='task' AND remind_at IS NULL ORDER BY id ASC FOR UPDATE");
        $stmt->execute([$parentId, $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function insertNextOccurrence(int $userId, array $parent, string $date): int
    {
        $stmt = $this->pdo->prepare("INSERT INTO items
            (parent_task_id, user_id, item_type, title, content, priority, due_at, category_id,
             repeat_type, repeat_interval, repeat_end_type, repeat_end_count, repeat_until,
             repeat_weekdays, repeat_count, remind_at)
            VALUES (?, ?, 'task', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)");
        $stmt->execute([
            (int)$parent['id'], $userId, $parent['title'], $parent['content'] ?? '', $parent['priority'] ?? 'medium',
            $date . ' 00:00:00', $parent['category_id'] ?? null, $parent['repeat_type'] ?? 'none',
            max(1, (int)($parent['repeat_interval'] ?? 1)), $parent['repeat_end_type'] ?? 'never',
            $parent['repeat_end_count'] ?? null, $parent['repeat_until'] ?? null,
            $parent['repeat_weekdays'] ?? null, (int)($parent['repeat_count'] ?? 0) + 1,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function updateFutureOccurrence(int $userId, int $id, array $data): void
    {
        $stmt = $this->pdo->prepare("UPDATE items SET title=?, content=?, priority=?, category_id=?, repeat_type=?, repeat_interval=?,
            repeat_end_type=?, repeat_end_count=?, repeat_until=?, repeat_weekdays=?
            WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL AND is_done=0");
        $stmt->execute([
            $data['title'], $data['content'], $data['priority'], $data['category_id'], $data['repeat_type'],
            $data['repeat_interval'], $data['repeat_end_type'], $data['repeat_end_count'], $data['repeat_until'],
            $data['repeat_weekdays'], $id, $userId,
        ]);
    }

    public function trashFutureOccurrence(int $userId, int $id): void
    {
        $this->pdo->prepare("UPDATE items SET deleted_at=NOW() WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL AND is_done=0")
            ->execute([$id, $userId]);
    }

    public function bulkUpdate(int $userId, array $ids, string $operation, $value = null): int
    {
        if (!$ids) return 0;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $lock = $this->pdo->prepare("SELECT id FROM items WHERE id IN ($marks) AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NULL FOR UPDATE");
        $lock->execute(array_merge($ids, [$userId]));
        $valid = array_map('intval', $lock->fetchAll(PDO::FETCH_COLUMN));
        if (!$valid) throw new RuntimeException('هیچ‌کدام از کارهای انتخاب‌شده قابل تغییر نیستند.');
        $validMarks = implode(',', array_fill(0, count($valid), '?'));
        if ($operation === 'delete') {
            $stmt = $this->pdo->prepare("UPDATE items SET deleted_at=NOW() WHERE id IN ($validMarks) AND user_id=? AND item_type='task' AND deleted_at IS NULL");
            $stmt->execute(array_merge($valid, [$userId]));
        } elseif ($operation === 'priority') {
            if (!in_array($value, ['low', 'medium', 'high'], true)) throw new RuntimeException('اولویت انتخاب‌شده معتبر نیست.');
            $stmt = $this->pdo->prepare("UPDATE items SET priority=? WHERE id IN ($validMarks) AND user_id=? AND item_type='task' AND deleted_at IS NULL");
            $stmt->execute(array_merge([$value], $valid, [$userId]));
        } elseif ($operation === 'category') {
            $stmt = $this->pdo->prepare("UPDATE items SET category_id=? WHERE id IN ($validMarks) AND user_id=? AND item_type='task' AND deleted_at IS NULL");
            $stmt->execute(array_merge([$value], $valid, [$userId]));
        } else {
            throw new RuntimeException('نوع عملیات گروهی معتبر نیست.');
        }
        return count($valid);
    }

    public function permanentDelete(int $userId, int $taskId): void
    {
        $parent = $this->findOwnedTask($userId, $taskId, true);
        if (!$parent || empty($parent['deleted_at'])) throw new RuntimeException('کار حذف‌شده پیدا نشد.');
        $children = $this->lockChildren($userId, $taskId);
        if (count($children) > 1) throw new RuntimeException('به‌دلیل ناسازگاری زنجیره، حذف دائمی انجام نشد.');
        if ($children) {
            $stmt = $this->pdo->prepare('UPDATE items SET parent_task_id=? WHERE id=? AND user_id=?');
            $stmt->execute([$parent['parent_task_id'] ?: null, (int)$children[0]['id'], $userId]);
        }
        $stmt = $this->pdo->prepare("DELETE FROM items WHERE id=? AND user_id=? AND item_type='task' AND remind_at IS NULL AND deleted_at IS NOT NULL");
        $stmt->execute([$taskId, $userId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('حذف دائمی کار انجام نشد.');
    }

    public function transaction(callable $callback)
    {
        $startedHere = !$this->pdo->inTransaction();
        if ($startedHere) $this->pdo->beginTransaction();
        try {
            $result = $callback();
            if ($startedHere && $this->pdo->inTransaction()) $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($startedHere && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
}
