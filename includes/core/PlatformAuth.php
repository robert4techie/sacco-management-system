<?php

declare(strict_types=1);

namespace App\Core;

/**
 * PlatformAuth
 *
 * Authentication for platform super-admins, who exist OUTSIDE any tenant
 * (in the platform_admins table). This is intentionally separate from the
 * tenant-scoped SessionManager/login flow: a platform admin is not a
 * `users` row and must never be resolvable through tenant RBAC. Keeping the
 * two authentication paths physically separate is what prevents a bug in
 * one from granting the other's privileges.
 *
 * Platform sessions use their own session name (cookie), so a platform
 * admin and a tenant user session can't collide or be confused, and an
 * impersonation can layer a tenant session on top without clobbering the
 * platform login underneath.
 *
 * Reuses the same password hashing (Argon2id) and lockout discipline as
 * tenant users — platform accounts are higher-value, not lower-security.
 */
final class PlatformAuth
{
    private const SESSION_NAME = 'sacco_platform_session';
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 15;

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        session_name(self::SESSION_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => (($_ENV['FORCE_HTTPS'] ?? 'false') === 'true'),
        ]);
        session_start();
    }

    /**
     * Attempts a login. Returns the platform_admins row on success, or null
     * on any failure (wrong credentials, unknown email, locked, suspended).
     * Deliberately does not distinguish these to the caller — no account
     * enumeration, same as the tenant login flow.
     *
     * Lockout comparisons are done in SQL against UTC_TIMESTAMP() to avoid
     * the PHP/MySQL timezone mismatch class of bug fixed earlier in the
     * tenant login path.
     */
    public static function attemptLogin(string $email, string $password): ?array
    {
        $admin = Database::raw(
            'SELECT id, email, full_name, password_hash, status, totp_enabled,
                    (locked_until IS NOT NULL AND locked_until > UTC_TIMESTAMP()) AS is_locked
             FROM platform_admins WHERE email = :email LIMIT 1',
            ['email' => $email]
        )->fetch();

        // Uniform work even when the account doesn't exist, to blunt timing
        // differences between "no such account" and "wrong password".
        $hashToCheck = $admin !== false
            ? $admin['password_hash']
            : '$argon2id$v=19$m=65536,t=4,p=1$ZmFrZXNhbHRmYWtlc2E$0000000000000000000000000000000000000000000';

        $passwordOk = PasswordHasher::verify($password, $hashToCheck);

        if ($admin === false || (int) $admin['is_locked'] === 1 || $admin['status'] !== 'active' || !$passwordOk) {
            if ($admin !== false && $admin['status'] === 'active' && (int) $admin['is_locked'] === 0) {
                self::registerFailedAttempt((int) $admin['id']);
            }
            return null;
        }

        // Success — reset the failure counter.
        Database::raw(
            'UPDATE platform_admins SET failed_login_count = 0, locked_until = NULL, last_login_at = NOW() WHERE id = :id',
            ['id' => $admin['id']]
        );

        return $admin;
    }

    private static function registerFailedAttempt(int $adminId): void
    {
        // Row-lock the counter so concurrent failed attempts can't race past
        // the lockout threshold — same FOR UPDATE discipline as tenant login.
        Database::beginTransaction();
        try {
            $row = Database::raw(
                'SELECT failed_login_count FROM platform_admins WHERE id = :id FOR UPDATE',
                ['id' => $adminId]
            )->fetch();

            $newCount = (int) $row['failed_login_count'] + 1;

            if ($newCount >= self::MAX_FAILED_ATTEMPTS) {
                Database::raw(
                    'UPDATE platform_admins
                     SET failed_login_count = :count,
                         locked_until = UTC_TIMESTAMP() + INTERVAL :mins MINUTE
                     WHERE id = :id',
                    ['count' => $newCount, 'mins' => self::LOCKOUT_MINUTES, 'id' => $adminId]
                );
            } else {
                Database::raw(
                    'UPDATE platform_admins SET failed_login_count = :count WHERE id = :id',
                    ['count' => $newCount, 'id' => $adminId]
                );
            }

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    public static function login(int $platformAdminId): void
    {
        session_regenerate_id(true); // fixation protection
        $_SESSION['platform_admin_id'] = $platformAdminId;
        $_SESSION['platform_authenticated_at'] = time();
        $_SESSION['platform_last_activity'] = time();
    }

    public static function platformAdminId(): ?int
    {
        return $_SESSION['platform_admin_id'] ?? null;
    }

    public static function isAuthenticated(): bool
    {
        return isset($_SESSION['platform_admin_id']);
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        session_destroy();
    }

    /**
     * Loads the current platform admin record, or null if not authenticated
     * or the record has since been suspended/deleted (a suspended admin is
     * logged out rather than trusted from a stale session).
     */
    public static function current(): ?array
    {
        $id = self::platformAdminId();
        if ($id === null) {
            return null;
        }

        $admin = Database::raw(
            "SELECT id, uuid, email, full_name, status FROM platform_admins WHERE id = :id AND status = 'active'",
            ['id' => $id]
        )->fetch();

        return $admin === false ? null : $admin;
    }
}
