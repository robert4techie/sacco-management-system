<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Protects the SACCO from being locked out of its own administration.
 *
 * The module already stopped an admin from suspending or demoting THEMSELVES. But
 * nothing stopped them doing it to the OTHER admin — and a SACCO with no active
 * administrator has no way back in. Nobody can create a user, reset a password, or
 * restore a role. It needs a developer with database access to recover, which for a
 * SACCO in Kampala on shared hosting could mean days of downtime with members' money
 * locked inside.
 *
 * Every real system refuses this — AWS will not let you delete the last account owner,
 * Google Workspace will not let you demote the last super-admin, GitHub will not let
 * you leave an organisation with no owners. It is a hard block, not a warning.
 *
 * An "administrator" here means anyone whose role can administer users — that is,
 * anyone holding users.manage. The SACCO must always have at least one, active.
 */
final class AdminGuard
{
    private const ADMIN_PERMISSION = 'users.manage';

    /**
     * The user ids of every ACTIVE user who can administer users.
     *
     * @return list<int>
     */
    public static function activeAdminIds(int $tenantId): array
    {
        $rows = Database::raw(
            "SELECT u.id, u.role_id
             FROM users u
             WHERE u.tenant_id = :tid AND u.status = 'active'",
            ['tid' => $tenantId]
        )->fetchAll();

        $ids = [];
        foreach ($rows as $row) {
            if (RoleChecker::hasPermission((int) $row['role_id'], self::ADMIN_PERMISSION)) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * Would suspending this user leave the SACCO with no administrator?
     */
    public static function assertCanSuspend(int $tenantId, int $userId): void
    {
        $admins = self::activeAdminIds($tenantId);

        if (in_array($userId, $admins, true) && count($admins) <= 1) {
            throw new RuntimeException(
                'This is the SACCO\'s only remaining administrator. Suspending them would leave nobody able to '
                . 'create users, reset passwords, or restore access — and there would be no way back in without a '
                . 'developer editing the database directly. Promote another user to an administrator role first.'
            );
        }
    }

    /**
     * Would moving this user to $newRoleId leave the SACCO with no administrator?
     */
    public static function assertCanChangeRole(int $tenantId, int $userId, int $newRoleId): void
    {
        $admins = self::activeAdminIds($tenantId);

        // Only a problem if they ARE currently an admin, they are the LAST one, and the
        // new role cannot administer users.
        if (!in_array($userId, $admins, true) || count($admins) > 1) {
            return;
        }

        if (!RoleChecker::hasPermission($newRoleId, self::ADMIN_PERMISSION)) {
            throw new RuntimeException(
                'This is the SACCO\'s only remaining administrator, and the role you have chosen cannot administer '
                . 'users. The change would leave nobody able to create users, reset passwords, or restore access. '
                . 'Promote another user to an administrator role first.'
            );
        }
    }

    /**
     * How many active administrators the SACCO has. Shown on the users list, because
     * a SACCO running on exactly one administrator is one forgotten password away from
     * being locked out of its own system.
     */
    public static function count(int $tenantId): int
    {
        return count(self::activeAdminIds($tenantId));
    }
}
