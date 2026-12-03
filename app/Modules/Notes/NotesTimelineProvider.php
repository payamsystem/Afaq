<?php

namespace App\Modules\Notes;

use App\Core\Contracts\TimelineProviderInterface;
use App\Core\Foundation\DateRange;
use App\Core\Foundation\TimelineItem;
use DateTimeImmutable;
use PDO;

class NotesTimelineProvider implements TimelineProviderInterface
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
            SELECT id, title, created_at
            FROM items
            WHERE user_id = :user_id
              AND item_type = 'note'
              AND deleted_at IS NULL
              AND DATE(created_at) BETWEEN :from AND :to
            ORDER BY created_at ASC
        ");

        $stmt->execute([
            'user_id' => $userId,
            'from'    => $range->from->format('Y-m-d'),
            'to'      => $range->to->format('Y-m-d'),
        ]);

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = new TimelineItem(
                module: 'notes',
                id: (int)$row['id'],
                title: $row['title'],
                type: 'note',
                date: new DateTimeImmutable($row['created_at']),
                url: 'notes.php?edit=' . $row['id'],
                isDone: false,
                hasTime: false
            );
        }

        return $items;
    }
}