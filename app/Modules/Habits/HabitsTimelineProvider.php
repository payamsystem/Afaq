<?php

namespace App\Modules\Habits;

use App\Core\Contracts\TimelineProviderInterface;
use App\Core\Foundation\DateRange;
use App\Core\Foundation\TimelineItem;
use DateTimeImmutable;
use PDO;

class HabitsTimelineProvider implements TimelineProviderInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return TimelineItem[]
     */
    public function itemsFor(int $userId, DateRange $range): array
    {
        // فقط عادت‌هایی که در این بازه تیک خوردن
        $stmt = $this->pdo->prepare("
            SELECT
                h.id,
                h.title,
                h.color,
                l.log_date
            FROM items h
            INNER JOIN item_logs l ON l.item_id = h.id
            WHERE h.user_id = :user_id
              AND h.item_type = 'habit'
              AND h.deleted_at IS NULL
              AND l.log_date BETWEEN :from AND :to
            ORDER BY l.log_date ASC, h.title ASC
        ");

        $stmt->execute([
            'user_id' => $userId,
            'from'    => $range->from->format('Y-m-d'),
            'to'      => $range->to->format('Y-m-d'),
        ]);

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = new TimelineItem(
                module: 'habits',
                id: (int)$row['id'],
                title: $row['title'],
                type: 'habit',
                date: new DateTimeImmutable($row['log_date'] . ' 23:59:57'),
                url: 'habits.php',
                isDone: true,
                hasTime: false
            );
        }

        return $items;
    }
}