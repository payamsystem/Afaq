<?php

namespace App\Modules\Todos;

use App\Core\Contracts\TimelineProviderInterface;
use App\Core\Foundation\DateRange;
use App\Core\Foundation\TimelineItem;
use DateTimeImmutable;
use PDO;

class TodosTimelineProvider implements TimelineProviderInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return TimelineItem[]
     */
    public function itemsFor(int $userId, DateRange $range): array
    {
        $stmt = $this->pdo->prepare("
            SELECT id, title, DATE(due_at) AS due_date, is_done
            FROM items
            WHERE user_id = :user_id
              AND item_type = 'task'
              AND remind_at IS NULL
              AND deleted_at IS NULL
              AND due_at IS NOT NULL
              AND DATE(due_at) BETWEEN :from AND :to
            ORDER BY due_at ASC
        ");

        $stmt->execute([
            'user_id' => $userId,
            'from'    => $range->from->format('Y-m-d'),
            'to'      => $range->to->format('Y-m-d'),
        ]);

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = new TimelineItem(
                module: 'todos',
                id: (int)$row['id'],
                title: $row['title'],
                type: 'todo',
                date: new DateTimeImmutable($row['due_date'] . ' 00:00:00'),
                url: 'todos.php?edit=' . $row['id'],
                isDone: (bool)$row['is_done'],
                hasTime: false
            );
        }

        return $items;
    }
}