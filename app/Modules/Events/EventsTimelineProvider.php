<?php
declare(strict_types=1);

namespace App\Modules\Events;

use App\Core\Contracts\TimelineProviderInterface;
use App\Core\Foundation\DateRange;
use App\Core\Foundation\TimelineItem;
use DateTimeImmutable;
use PDO;

class EventsTimelineProvider implements TimelineProviderInterface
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
            SELECT id, title, start_at
            FROM items
            WHERE user_id = :user_id
              AND item_type = 'event'
              AND start_at IS NOT NULL
              AND deleted_at IS NULL
              AND DATE(start_at) BETWEEN :from AND :to
            ORDER BY start_at ASC, id ASC
        ");

        $stmt->execute([
            'user_id' => $userId,
            'from'    => $range->from->format('Y-m-d'),
            'to'      => $range->to->format('Y-m-d'),
        ]);

        $items = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hasTime = !str_ends_with($row['start_at'], ' 00:00:00');

            $items[] = new TimelineItem(
                module: 'events',
                id: (int) $row['id'],
                title: $row['title'],
                type: 'event',
                date: new DateTimeImmutable($row['start_at']),
                url: 'calendar.php?event=' . (int) $row['id'],
                isDone: false,
                hasTime: $hasTime
            );
        }

        return $items;
    }
}
