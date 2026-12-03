<?php
declare(strict_types=1);

final class Access
{
    public static function canViewItem(int $itemId): bool
    {
        $userId = Auth::id();

        if ($userId === null) {
            return false;
        }

        $item = Database::fetch(
            "SELECT id, user_id, visibility, organization_id
             FROM items
             WHERE id = ? AND deleted_at IS NULL
             LIMIT 1",
            [$itemId]
        );

        if (!$item) {
            return false;
        }

        if ((int) $item['user_id'] === $userId) {
            return true;
        }

        if ($item['visibility'] === 'private') {
            return false;
        }

        $member = Database::fetch(
            "SELECT 1 FROM item_members
             WHERE item_id = ? AND user_id = ?
             LIMIT 1",
            [$itemId, $userId]
        );

        if ($member) {
            return true;
        }

        $groupAccess = Database::fetch(
            "SELECT iga.group_id
             FROM item_group_access iga
             INNER JOIN user_groups ug
                ON ug.group_id = iga.group_id
             WHERE iga.item_id = ?
               AND ug.user_id = ?
             LIMIT 1",
            [$itemId, $userId]
        );

        if ($groupAccess !== null) {
            return true;
        }

        if (
            $item['visibility'] === 'organization'
            && $item['organization_id'] !== null
        ) {
            return Database::fetch(
                "SELECT 1 FROM organization_members
                 WHERE organization_id = ?
                   AND user_id = ?
                   AND membership_status = 'active'
                 LIMIT 1",
                [$item['organization_id'], $userId]
            ) !== null;
        }

        return false;
    }

    public static function canEditItem(int $itemId): bool
    {
        $userId = Auth::id();

        if ($userId === null) {
            return false;
        }

        $item = Database::fetch(
            "SELECT user_id, visibility, organization_id
             FROM items
             WHERE id = ? AND deleted_at IS NULL
             LIMIT 1",
            [$itemId]
        );

        if (!$item) {
            return false;
        }

        // مالک آیتم
        if ((int) $item['user_id'] === $userId) {
            return true;
        }

        // مجوز ویرایش سازمانی
        if ($item['organization_id'] !== null) {
            if (Permission::allows(
                'items.edit',
                null,
                (int) $item['organization_id']
            )) {
                return true;
            }
        }

        // مجوز ویرایش گروهی
        $groups = Database::fetchAll(
            "SELECT iga.group_id
             FROM item_group_access iga
             INNER JOIN user_groups ug
                ON ug.group_id = iga.group_id
             WHERE iga.item_id = ?
               AND ug.user_id = ?",
            [$itemId, $userId]
        );

        foreach ($groups as $group) {
            if (Permission::allows(
                'items.edit',
                (int) $group['group_id']
            )) {
                return true;
            }
        }

        return false;
    }

    public static function requireViewItem(int $itemId): void
    {
        if (!self::canViewItem($itemId)) {
            http_response_code(403);
            exit('شما اجازه مشاهده این آیتم را ندارید.');
        }
    }

    public static function requireEditItem(int $itemId): void
    {
        if (!self::canEditItem($itemId)) {
            http_response_code(403);
            exit('شما اجازه ویرایش این آیتم را ندارید.');
        }
    }
}
