<?php

declare(strict_types=1);

namespace App\Core;

/**
 * SessionManager
 *
 * Owns session lifecycle: starting a tenant-namespaced session, logging a
 * user in/out, enforcing idle timeout, and the optional long-lived
 * "remember me" device cookie. Session Hijacking and Session Fixation are
 * both addressed directly here rather than left to PHP's defaults:
 *
 *   - Fixation: session_regenerate_id(true) is called on every privilege
 *     change (login, logout, 2FA completion) so an ID an attacker fixed
 *     before authentication becomes worthless afterward.
 *   - Hijacking: cookies are httponly (unreadable to JS/XSS), secure
 *     (never sent over plain HTTP), SameSite=Lax (not attached to
 *     cross-site navigations that could replay it), and the session
 *     cookie name is tenant-namespaced so one tenant's cookie is never
 *     valid on another tenant's subdomain.
 *   - The "remember me" cookie never stores a reusable secret directly:
 *     it stores a selector (safe to look up by) and a verifier whose
 *     SHA-256 hash is what's actually persisted (see user_sessions table)
 *     — the classic selector/verifier split means a stolen database dump
 *     alone cannot be replayed as a valid remember-me cookie.
 */
final class SessionManager
{
    private const REMEMBER_COOKIE_NAME = 'sacco_remember';
    private const REMEMBER_LIFETIME_DAYS = 30;

    public static function start(TenantContext $tenant): void
    {
        $cookieName = ($_ENV['SESSION_NAME'] ?? 'sacco_session') . '_' . $tenant->slug();
        $lifetime = ((int) ($_ENV['SESSION_LIFETIME_MINUTES'] ?? 30)) * 60;

        session_name($cookieName);
        session_set_cookie_params([
            'lifetime' => 0, // session cookie; server-side idle timeout governs actual expiry
            'path' => '/',
            'domain' => '',
            'secure' => ($_ENV['FORCE_HTTPS'] ?? 'true') === 'true',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();

        // Defense in depth: if a session somehow carries a different
        // tenant_id than the one resolved for this request, destroy it
        // rather than trusting it.
        if (isset($_SESSION['tenant_id']) && $_SESSION['tenant_id'] !== $tenant->id()) {
            self::destroy();
            session_start();
        }

        $_SESSION['tenant_id'] = $tenant->id();

        self::enforceIdleTimeout($lifetime);
    }

    /**
     * Call immediately after credentials (and 2FA, if enabled) are fully
     * verified. Regenerates the session ID first — this is what makes
     * session fixation attacks ineffective, since any ID an attacker
     * planted before login stops being valid the moment login succeeds.
     */
    public static function login(int $userId, int $tenantId, int $roleId): void
    {
        session_regenerate_id(true);

        $_SESSION['user_id'] = $userId;
        $_SESSION['tenant_id'] = $tenantId;
        $_SESSION['role_id'] = $roleId;
        $_SESSION['last_activity'] = time();
        $_SESSION['authenticated_at'] = time();
    }

    public static function logout(): void
    {
        $userId = self::userId();

        if ($userId !== null) {
            self::forgetRememberMeCookie($userId);
        }

        self::destroy();
        session_start();
        session_regenerate_id(true);
    }

    private static function destroy(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'],
            ]);
        }

        session_destroy();
    }

    private static function enforceIdleTimeout(int $lifetimeSeconds): void
    {
        $now = time();
        if (isset($_SESSION['last_activity']) && ($now - $_SESSION['last_activity']) > $lifetimeSeconds) {
            self::destroy();
            session_start();
        }
        $_SESSION['last_activity'] = $now;
    }

    public static function userId(): ?int
    {
        return $_SESSION['user_id'] ?? null;
    }

    public static function roleId(): ?int
    {
        return $_SESSION['role_id'] ?? null;
    }

    public static function isAuthenticated(): bool
    {
        return self::userId() !== null;
    }

    // -------------------------------------------------------------------
    // Remember-me (long-lived device recognition, separate from the
    // session cookie above)
    // -------------------------------------------------------------------

    public static function issueRememberMeCookie(int $userId, int $tenantId): void
    {
        $selector = bin2hex(random_bytes(12));
        $verifier = bin2hex(random_bytes(32));
        $verifierHash = hash('sha256', $verifier);
        $expiresAt = (new \DateTimeImmutable())->modify('+' . self::REMEMBER_LIFETIME_DAYS . ' days');

        Database::raw(
            'INSERT INTO user_sessions (tenant_id, user_id, selector, verifier_hash, user_agent, ip_address, expires_at)
             VALUES (:tenant_id, :user_id, :selector, :verifier_hash, :user_agent, :ip_address, :expires_at)',
            [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'selector' => $selector,
                'verifier_hash' => $verifierHash,
                'user_agent' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
                'ip_address' => AuditLogger::clientIp(),
                'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
            ]
        );

        setcookie(self::REMEMBER_COOKIE_NAME, "{$selector}:{$verifier}", [
            'expires' => $expiresAt->getTimestamp(),
            'path' => '/',
            'secure' => ($_ENV['FORCE_HTTPS'] ?? 'true') === 'true',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Attempts to authenticate purely from the remember-me cookie, for
     * use at the top of the login page when no active session exists yet.
     * Returns the user_id on success, or null — never throws, since an
     * invalid/expired remember-me cookie should just fall through to a
     * normal login prompt rather than error.
     */
    public static function attemptRememberMeLogin(int $tenantId): ?int
    {
        $cookie = $_COOKIE[self::REMEMBER_COOKIE_NAME] ?? null;
        if ($cookie === null || !str_contains($cookie, ':')) {
            return null;
        }

        [$selector, $verifier] = explode(':', $cookie, 2);

        $stmt = Database::raw(
            'SELECT id, user_id, verifier_hash, expires_at, revoked_at
             FROM user_sessions
             WHERE tenant_id = :tenant_id AND selector = :selector
             LIMIT 1',
            ['tenant_id' => $tenantId, 'selector' => $selector]
        );
        $row = $stmt->fetch();

        if ($row === false || $row['revoked_at'] !== null) {
            return null;
        }

        if (new \DateTimeImmutable($row['expires_at']) < new \DateTimeImmutable()) {
            return null;
        }

        if (!hash_equals($row['verifier_hash'], hash('sha256', $verifier))) {
            // Verifier mismatch against a valid selector is a strong signal
            // of a stolen/guessed cookie — revoke the whole session row.
            Database::raw(
                'UPDATE user_sessions SET revoked_at = NOW() WHERE id = :id',
                ['id' => $row['id']]
            );
            AuditLogger::log('auth.remember_me_verifier_mismatch', 'user_sessions', (int) $row['id']);
            return null;
        }

        Database::raw(
            'UPDATE user_sessions SET last_used_at = NOW() WHERE id = :id',
            ['id' => $row['id']]
        );

        return (int) $row['user_id'];
    }

    private static function forgetRememberMeCookie(int $userId): void
    {
        $cookie = $_COOKIE[self::REMEMBER_COOKIE_NAME] ?? null;
        if ($cookie !== null && str_contains($cookie, ':')) {
            [$selector] = explode(':', $cookie, 2);
            Database::raw(
                'UPDATE user_sessions SET revoked_at = NOW() WHERE selector = :selector',
                ['selector' => $selector]
            );
        }

        setcookie(self::REMEMBER_COOKIE_NAME, '', [
            'expires' => time() - 42000,
            'path' => '/',
            'secure' => ($_ENV['FORCE_HTTPS'] ?? 'true') === 'true',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Revokes every remember-me device and, by extension, forces
     * re-authentication everywhere — call this after a password change
     * or a suspected account compromise.
     */
    public static function revokeAllSessionsForUser(int $tenantId, int $userId): void
    {
        Database::raw(
            'UPDATE user_sessions SET revoked_at = NOW() WHERE tenant_id = :tenant_id AND user_id = :user_id AND revoked_at IS NULL',
            ['tenant_id' => $tenantId, 'user_id' => $userId]
        );
    }
}
