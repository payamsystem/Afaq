<?php
declare(strict_types=1);

final class Permission
{
    public static function allows(
        string $permission,
        ?int $groupId = null,
        ?int $organizationId = null
    ): bool {
        $userId = Auth::id();

        if ($userId === null) {
            return false;
        }

        // مجوزهای سراسری
        if (self::checkRoles($userId, $permission, 'global')) {
            return true;
        }

        // مجوزهای گروهی
        if ($groupId !== null) {
            $member = Database::fetch(
                "SELECT 1 FROM user_groups
                 WHERE user_id = ? AND group_id = ?
                 LIMIT 1",
                [$userId, $groupId]
            );

            if ($member && self::checkRoles(
                $userId,
                $permission,
                'group',
                $groupId
            )) {
                return true;
            }
        }

        // مجوزهای سازمانی
        if ($organizationId !== null) {
            $member = Database::fetch(
                "SELECT 1 FROM organization_members
                 WHERE user_id = ?
                   AND organization_id = ?
                   AND membership_status = 'active'
                 LIMIT 1",
                [$userId, $organizationId]
            );

            if ($member && self::checkRoles(
                $userId,
                $permission,
                'organization',
                $organizationId
            )) {
                return true;
            }
        }

        return false;
    }

    private static function checkRoles(
        int $userId,
        string $permission,
        string $scope,
        ?int $scopeId = null
    ): bool {
        if ($scope === 'global') {
            $sql = "SELECT 1
                    FROM user_roles ur
                    INNER JOIN role_permissions rp
                        ON rp.role_id = ur.role_id
                    INNER JOIN permissions p
                        ON p.id = rp.permission_id
                    WHERE ur.user_id = ?
                      AND ur.group_id IS NULL
                      AND p.name = ?
                    LIMIT 1";

            return Database::fetch($sql, [$userId, $permission]) !== null;
        }

        if ($scope === 'group') {
            $sql = "SELECT 1
                    FROM user_roles ur
                    INNER JOIN role_permissions rp
                        ON rp.role_id = ur.role_id
                    INNER JOIN permissions p
                        ON p.id = rp.permission_id
                    WHERE ur.user_id = ?
                      AND ur.group_id = ?
                      AND p.name = ?
                    LIMIT 1";

            return Database::fetch(
                $sql,
                [$userId, $scopeId, $permission]
            ) !== null;
        }

        if ($scope === 'organization') {
            $sql = "SELECT 1
                    FROM organization_user_roles our
                    INNER JOIN organization_roles orl
                        ON orl.organization_id = our.organization_id
                       AND orl.role_id = our.role_id
                    INNER JOIN role_permissions rp
                        ON rp.role_id = orl.role_id
                    INNER JOIN permissions p
                        ON p.id = rp.permission_id
                    WHERE our.user_id = ?
                      AND our.organization_id = ?
                      AND p.name = ?
                    LIMIT 1";

            return Database::fetch(
                $sql,
                [$userId, $scopeId, $permission]
            ) !== null;
        }

        return false;
    }

    public static function require(
        string $permission,
        ?int $groupId = null,
        ?int $organizationId = null
    ): void {
        if (!self::allows($permission, $groupId, $organizationId)) {
            http_response_code(403);
            exit('شما مجوز دسترسی به این بخش را ندارید.');
        }
    }
}
