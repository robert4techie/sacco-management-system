<?php

declare(strict_types=1);

namespace App\Core;

/**
 * MemberAuth
 *
 * Authentication context for the member self-service portal. This is
 * DELIBERATELY SEPARATE from SessionManager (which authenticates staff
 * users): members authenticate against their own row in the members table and
 * their session is keyed under distinct names ('portal_member_id', ...), so a
 * member session can never be mistaken for a staff session or carry any staff
 * permission. The two contexts can even coexist in one browser without
 * privilege confusion.
 *
 * Security properties mirror the staff login: lockout is checked BEFORE the
 * password hash is verified (so a locked account leaks no timing signal),
 * errors are generic (no member-enumeration oracle), the session id is
 * regenerated on login, and failures increment a lockout counter.
 */
final class MemberAuth
{
    private const MAX_FAILED = 5;
    private const LOCKOUT_MINUTES = 15;
    private const IDLE_TIMEOUT_SECONDS = 1800; // 30 minutes

    /**
     * Attempts a portal login for the current tenant. Returns the member's id
     * on success, or null on any failure (unknown identifier, wrong password,
     * portal disabled, inactive membership, or locked out — all
     * indistinguishable to the caller).
     *
     * $identifier may be the member number or the member's email.
     */
    public static function attemptLogin(int $tenantId, string $identifier, string $password): ?int
    {
        $identifier = trim($identifier);
        if ($identifier === '' || $password === '') {
            return null;
        }

        // Look the member up by member_no OR email, within the tenant.
        $member = Database::raw(
            "SELECT id, portal_enabled, portal_password_hash, portal_must_change_password,
                    status, portal_failed_login_count, portal_locked_until
             FROM members
             WHERE tenant_id = :tid AND (member_no = :id OR (email IS NOT NULL AND email = :id2))
             LIMIT 1",
            ['tid' => $tenantId, 'id' => $identifier, 'id2' => $identifier]
        )->fetch();

        if ($member === false) {
            return null;
        }

        // Lockout check BEFORE any password work.
        if ($member['portal_locked_until'] !== null && strtotime($member['portal_locked_until']) > time()) {
            return null;
        }

        // Portal must be enabled, membership active, and a hash must exist.
        $eligible = (int) $member['portal_enabled'] === 1
            && $member['status'] === 'active'
            && $member['portal_password_hash'] !== null;

        if (!$eligible || !PasswordHasher::verify($password, $member['portal_password_hash'])) {
            self::recordFailure($tenantId, (int) $member['id'], (int) $member['portal_failed_login_count']);
            return null;
        }

        // Success: reset counters, rehash if needed.
        if (PasswordHasher::needsRehash($member['portal_password_hash'])) {
            Database::raw(
                "UPDATE members SET portal_password_hash = :h WHERE id = :id AND tenant_id = :tid",
                ['h' => PasswordHasher::hash($password), 'id' => (int) $member['id'], 'tid' => $tenantId]
            );
        }

        Database::raw(
            "UPDATE members
             SET portal_failed_login_count = 0, portal_locked_until = NULL,
                 portal_last_login_at = NOW(), portal_last_login_ip = :ip
             WHERE id = :id AND tenant_id = :tid",
            ['ip' => substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45), 'id' => (int) $member['id'], 'tid' => $tenantId]
        );

        return (int) $member['id'];
    }

    private static function recordFailure(int $tenantId, int $memberId, int $currentCount): void
    {
        $newCount = $currentCount + 1;
        $lockClause = '';
        $params = ['count' => $newCount, 'id' => $memberId, 'tid' => $tenantId];

        if ($newCount >= self::MAX_FAILED) {
            $lockClause = ', portal_locked_until = (NOW() + INTERVAL :mins MINUTE)';
            $params['mins'] = self::LOCKOUT_MINUTES;
        }

        Database::raw(
            "UPDATE members SET portal_failed_login_count = :count{$lockClause} WHERE id = :id AND tenant_id = :tid",
            $params
        );
    }

    /**
     * Establishes an authenticated portal session. Regenerates the session id
     * to prevent fixation. Records whether a forced password change is due.
     */
    public static function establishSession(int $memberId, int $tenantId, bool $mustChangePassword): void
    {
        session_regenerate_id(true);
        $_SESSION['portal_member_id'] = $memberId;
        $_SESSION['portal_tenant_id'] = $tenantId;
        $_SESSION['portal_must_change_password'] = $mustChangePassword;
        $_SESSION['portal_last_activity'] = time();
        $_SESSION['portal_authenticated_at'] = time();
    }

    /** True if a member (not a staff user) is authenticated for this tenant. */
    public static function check(int $tenantId): bool
    {
        if (!isset($_SESSION['portal_member_id'], $_SESSION['portal_tenant_id'])) {
            return false;
        }
        if ((int) $_SESSION['portal_tenant_id'] !== $tenantId) {
            return false;
        }
        // Idle timeout.
        if (isset($_SESSION['portal_last_activity'])
            && (time() - (int) $_SESSION['portal_last_activity']) > self::IDLE_TIMEOUT_SECONDS) {
            self::logout();
            return false;
        }
        $_SESSION['portal_last_activity'] = time();
        return true;
    }

    public static function memberId(): ?int
    {
        return isset($_SESSION['portal_member_id']) ? (int) $_SESSION['portal_member_id'] : null;
    }

    public static function mustChangePassword(): bool
    {
        return (bool) ($_SESSION['portal_must_change_password'] ?? false);
    }

    public static function clearMustChangePassword(): void
    {
        $_SESSION['portal_must_change_password'] = false;
    }

    /** Clears only the portal session keys (leaves any staff session intact). */
    public static function logout(): void
    {
        unset(
            $_SESSION['portal_member_id'],
            $_SESSION['portal_tenant_id'],
            $_SESSION['portal_must_change_password'],
            $_SESSION['portal_last_activity'],
            $_SESSION['portal_authenticated_at']
        );
    }
}
