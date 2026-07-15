<?php

declare(strict_types=1);

namespace App\Core;

/**
 * RoleChecker
 *
 * Role-based access control. Permissions for a role are stored as a JSON
 * array on the `roles` row (see database/schema.sql) and cached briefly
 * via FileCache to avoid a database round-trip on every single request —
 * a role's permission set changes rarely, so a short cache window is a
 * reasonable trade for the read load it saves.
 *
 * Two levels of check are exposed:
 *   - hasPermission(): fine-grained, e.g. "loans.approve" — prefer this
 *     inside action files.
 *   - hasAnyRole(): coarse, e.g. ["admin", "manager"] — acceptable for
 *     page-level gating in src/ view files where a specific permission
 *     key doesn't yet exist.
 *
 * A permission of "*" on a role grants everything (used only by the
 * system-defined "admin" role) — access control decisions always check
 * for "*" first, in the same place, so there is exactly one line of code
 * that can grant blanket access and it is easy to audit.
 */
final class RoleChecker
{
    private const CACHE_TTL_SECONDS = 60;

    public static function hasPermission(int $roleId, string $permission): bool
    {
        $permissions = self::permissionsFor($roleId);

        if (in_array('*', $permissions, true)) {
            return true;
        }

        if (in_array($permission, $permissions, true)) {
            return true;
        }

        // Wildcard groups at every prefix level: a permission like
        // "savings.withdraw.approve" is granted by any of "savings.*" or
        // "savings.withdraw.*" in the role. Checking each prefix (not just
        // the first segment) means a role can be scoped as broadly or as
        // narrowly as needed without the permission catalogue having to be
        // flat.
        $segments = explode('.', $permission);
        $prefix = '';
        foreach ($segments as $segment) {
            $prefix = $prefix === '' ? $segment : $prefix . '.' . $segment;
            if (in_array($prefix . '.*', $permissions, true)) {
                return true;
            }
        }

        return false;
    }

    public static function roleName(int $roleId): ?string
    {
        return FileCache::remember("role_name:{$roleId}", self::CACHE_TTL_SECONDS, function () use ($roleId) {
            $stmt = Database::raw('SELECT name FROM roles WHERE id = :id', ['id' => $roleId]);
            $row = $stmt->fetch();
            return $row !== false ? $row['name'] : null;
        });
    }

    public static function hasAnyRole(int $roleId, array $roleNames): bool
    {
        $current = self::roleName($roleId);
        return $current !== null && in_array($current, $roleNames, true);
    }

    private static function permissionsFor(int $roleId): array
    {
        return FileCache::remember("role_permissions:{$roleId}", self::CACHE_TTL_SECONDS, function () use ($roleId) {
            $stmt = Database::raw('SELECT permissions FROM roles WHERE id = :id', ['id' => $roleId]);
            $row = $stmt->fetch();
            if ($row === false) {
                return [];
            }
            $decoded = json_decode($row['permissions'], true);
            return is_array($decoded) ? $decoded : [];
        });
    }

    /**
     * Invalidate the cache immediately after a role's permissions are
     * edited, so the change takes effect on the next request rather than
     * waiting out the cache TTL.
     */
    public static function invalidate(int $roleId): void
    {
        FileCache::forget("role_permissions:{$roleId}");
        FileCache::forget("role_name:{$roleId}");
    }
}
