<?php
declare(strict_types=1);

namespace App\Modules\Reminders;

use App\Core\Contracts\TimelineProviderInterface;
use App\Core\Foundation\DateRange;
use App\Core\Foundation\TimelineItem;
use DateTimeImmutable;
use PDO;

class RemindersTimelineProvider implements TimelineProviderInterface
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
            SELECT id, title, remind_at, is_done
            FROM items
            WHERE user_id = :user_id
              AND item_type = 'task'
              AND remind_at IS NOT NULL
              AND is_done = 0
              AND deleted_at IS NULL
              AND DATE(remind_at) BETWEEN :from AND :to
            ORDER BY remind_at ASC, id ASC
        ");

        $stmt->execute([
            'user_id' => $userId,
            'from'    => $range->from->format('Y-m-d'),
            'to'      => $range->to->format('Y-m-d'),
        ]);

        $items = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = new TimelineItem(
                module: 'reminders',
                id: (int) $row['id'],
                title: $row['title'],
                type: 'reminder',
                date: new DateTimeImmutable($row['remind_at']),
                url: 'reminders.php?edit=' . (int) $row['id'],
                isDone: (bool) $row['is_done'],
                hasTime: true
            );
        }

        return $items;
    }
}
