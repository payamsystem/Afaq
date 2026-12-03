<?php
declare(strict_types=1);

final class RoleManager
{
    public static function assignGlobal(
        int $userId,
        int $roleId,
        ?int $assignedBy = null
    ): bool {
        Database::query(
            "INSERT INTO user_roles (user_id, role_id, group_id, assigned_by)
             VALUES (?, ?, NULL, ?)
             ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by)",
            [$userId, $roleId, $assignedBy]
        );

        return true;
    }

    public static function assignGroup(
        int $userId,
        int $roleId,
        int $groupId,
        ?int $assignedBy = null
    ): bool {
        Database::query(
            "INSERT INTO user_roles (user_id, role_id, group_id, assigned_by)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by)",
            [$userId, $roleId, $groupId, $assignedBy]
        );

        return true;
    }

    public static function assignOrganization(
        int $userId,
        int $roleId,
        int $organizationId,
        ?int $assignedBy = null
    ): bool {
        Database::query(
            "INSERT INTO organization_user_roles
             (organization_id, user_id, role_id, assigned_by)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by)",
            [$organizationId, $userId, $roleId, $assignedBy]
        );

        return true;
    }

    public static function revokeGlobal(int $userId, int $roleId): void
    {
        Database::query(
            "DELETE FROM user_roles
             WHERE user_id = ? AND role_id = ? AND group_id IS NULL",
            [$userId, $roleId]
        );
    }

    public static function revokeGroup(
        int $userId,
        int $roleId,
        int $groupId
    ): void {
        Database::query(
            "DELETE FROM user_roles
             WHERE user_id = ? AND role_id = ? AND group_id = ?",
            [$userId, $roleId, $groupId]
        );
    }

    public static function revokeOrganization(
        int $userId,
        int $roleId,
        int $organizationId
    ): void {
        Database::query(
            "DELETE FROM organization_user_roles
             WHERE user_id = ?
               AND role_id = ?
               AND organization_id = ?",
            [$userId, $roleId, $organizationId]
        );
    }
}
