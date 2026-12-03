<?php

class NotesService
{
    public function __construct(private PDO $db)
    {
    }

    public function getAll(int $userId): array
    {
        $stmt = $this->db->prepare(
            "SELECT *, content FROM items
             WHERE user_id = :user_id
             AND item_type = 'note'
             AND deleted_at IS NULL
             ORDER BY is_pinned DESC, updated_at DESC"
        );

        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}