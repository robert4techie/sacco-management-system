<?php

declare(strict_types=1);

namespace App\Core;

/**
 * LoginThrottle
 *
 * Enforces account lockout after repeated failed login attempts, backed
 * by the `users` table (fast path: failed_login_count / locked_until)
 * rather than an in-memory or file-based rate limiter. This matters
 * operationally: with no Redis available, a file- or memory-based counter
 * would reset on every deploy and wouldn't be shared correctly across
 * multiple PHP-FPM workers under concurrent load, while a DB row is
 * authoritative regardless of which worker or server handles the request.
 *
 * Lockout is per-account, not per-IP: an attacker distributing guesses
 * across many IPs still hits the same account lockout. IP-level context
 * is still recorded (in login_attempts) for forensic review, but is not
 * used to gate access on its own, since blocking by IP alone is trivially
 * bypassed and can lock out legitimate users behind a shared NAT/proxy.
 */
final class LoginThrottle
{
    private const MAX_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 15;

    /**
     * @return int|null Minutes remaining if currently locked out, else null.
     *
     * Deliberately compares timestamps entirely in SQL via UTC_TIMESTAMP()
     * rather than fetching locked_until and comparing against a PHP
     * DateTimeImmutable. Mixing MySQL's naive datetime strings with PHP's
     * DateTimeImmutable (interpreted in APP_TIMEZONE, e.g. Africa/Kampala)
     * is exactly how a lockout silently expires hours early or late — the
     * two sides must agree on a single clock, so this keeps the whole
     * comparison on the database's clock instead.
     */
    public static function checkLocked(int $userId): ?int
    {
        $stmt = Database::raw(
            'SELECT
                locked_until,
                (locked_until IS NOT NULL AND locked_until > UTC_TIMESTAMP()) AS is_locked,
                TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), locked_until) AS seconds_remaining
             FROM users
             WHERE id = :id',
            ['id' => $userId]
        );
        $row = $stmt->fetch();

        if ($row === false || !$row['is_locked']) {
            if ($row !== false && $row['locked_until'] !== null) {
                // Lock has expired — clear it lazily on next check rather
                // than requiring a cron job just to unset a timestamp.
                self::clearLock($userId);
            }
            return null;
        }

        return (int) ceil(((int) $row['seconds_remaining']) / 60);
    }

    /**
     * Uses SELECT ... FOR UPDATE inside a transaction rather than a bare
     * UPDATE ... SET x = x + 1: two concurrent failed attempts against the
     * same account (plausible — a scripted attacker fires requests in
     * parallel) must not both read the same "before" count and each
     * decide independently whether the threshold was crossed. The row
     * lock serializes them so the count and the lockout decision are
     * always based on the true latest value (Race Condition mitigation).
     */
    public static function recordFailure(int $userId): void
    {
        Database::beginTransaction();
        try {
            $stmt = Database::raw(
                'SELECT failed_login_count FROM users WHERE id = :id FOR UPDATE',
                ['id' => $userId]
            );
            $row = $stmt->fetch();
            $newCount = ((int) ($row['failed_login_count'] ?? 0)) + 1;

            if ($newCount >= self::MAX_ATTEMPTS) {
                Database::raw(
                    'UPDATE users SET failed_login_count = :count, locked_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL :minutes MINUTE) WHERE id = :id',
                    ['count' => $newCount, 'minutes' => self::LOCKOUT_MINUTES, 'id' => $userId]
                );
            } else {
                Database::raw(
                    'UPDATE users SET failed_login_count = :count WHERE id = :id',
                    ['count' => $newCount, 'id' => $userId]
                );
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    public static function recordSuccess(int $userId): void
    {
        Database::raw(
            'UPDATE users SET failed_login_count = 0, locked_until = NULL WHERE id = :id',
            ['id' => $userId]
        );
    }

    private static function clearLock(int $userId): void
    {
        Database::raw(
            'UPDATE users SET failed_login_count = 0, locked_until = NULL WHERE id = :id',
            ['id' => $userId]
        );
    }

    /**
     * Records every attempt (successful or not) to login_attempts for
     * forensic review, independent of the account-level lockout above.
     * Always call this — including when the email doesn't match any
     * user — so enumeration attempts against unknown emails are visible
     * in the audit trail too.
     */
    public static function logAttempt(
        ?int $tenantId,
        string $email,
        string $ipAddress,
        ?string $userAgent,
        bool $successful,
        ?string $reason = null
    ): void {
        Database::raw(
            'INSERT INTO login_attempts (tenant_id, email, ip_address, user_agent, successful, reason)
             VALUES (:tenant_id, :email, :ip_address, :user_agent, :successful, :reason)',
            [
                'tenant_id' => $tenantId,
                'email' => $email,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent !== null ? substr($userAgent, 0, 255) : null,
                'successful' => $successful ? 1 : 0,
                'reason' => $reason,
            ]
        );
    }
}
