<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * ImpersonationService
 *
 * Lets a platform admin assume a tenant user's identity — the highest-risk
 * capability in the system, so every part of it is designed to be visible,
 * auditable, and reversible, never silent.
 *
 * Why a handoff token? The platform area and each SACCO live on different
 * hosts (admin.<domain> vs <slug>.<domain>), and session cookies do not
 * cross hosts. So impersonation can't just set $_SESSION on the platform
 * host and expect the tenant app to see it. Instead:
 *
 *   1. start() (on the platform host) records an impersonation_sessions row
 *      and a ONE-TIME, short-lived handoff token (only its SHA-256 hash is
 *      stored), then hands back the raw token + target slug so the platform
 *      action can redirect to the tenant subdomain.
 *   2. activateFromHandoff() (on the TENANT host) exchanges that token,
 *      within its few-second window, for a real tenant session marked as an
 *      impersonation. The token is single-use — consumed under a row lock so
 *      a replay can't establish a second session.
 *   3. enforceTimeCap() runs on every impersonated tenant request; the
 *      30-minute hard cap is authoritative here, not merely displayed.
 *   4. stop() closes the audit row and strips the tenant session.
 *
 * Actions taken while impersonating are attributed in the tenant audit log
 * to the impersonated user (that's who the app sees); the impersonation
 * itself — who really did it and the window — lives in platform_audit_logs
 * and impersonation_sessions. Together they always reconstruct the truth.
 */
final class ImpersonationService
{
    private const MAX_MINUTES = 30;
    private const HANDOFF_TTL_SECONDS = 30;

    /**
     * Begins impersonation from the PLATFORM host. Records the session and a
     * one-time handoff token; does NOT touch $_SESSION (we're on the wrong
     * host for that). Returns the data the caller needs to redirect the
     * admin to the tenant subdomain.
     *
     * @return array{raw_token:string, tenant_slug:string, impersonation_uuid:string}
     */
    public static function start(int $platformAdminId, int $tenantId, int $impersonatedUserId, ?string $reason): array
    {
        $target = Database::raw(
            'SELECT u.id, t.slug AS tenant_slug
             FROM users u JOIN tenants t ON t.id = u.tenant_id
             WHERE u.id = :uid AND u.tenant_id = :tid AND u.status = :active LIMIT 1',
            ['uid' => $impersonatedUserId, 'tid' => $tenantId, 'active' => 'active']
        )->fetch();

        if ($target === false) {
            throw new RuntimeException('That user does not belong to the selected SACCO, or is not active.');
        }

        $uuid = Uuid::v4();
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        Database::raw(
            'INSERT INTO impersonation_sessions
                (uuid, platform_admin_id, tenant_id, impersonated_user_id, reason,
                 handoff_token_hash, handoff_expires_at, expires_at, ip_address)
             VALUES (:uuid, :admin, :tenant, :user, :reason,
                     :token_hash, UTC_TIMESTAMP() + INTERVAL :ttl SECOND,
                     UTC_TIMESTAMP() + INTERVAL :mins MINUTE, :ip)',
            [
                'uuid' => $uuid,
                'admin' => $platformAdminId,
                'tenant' => $tenantId,
                'user' => $impersonatedUserId,
                'reason' => $reason,
                'token_hash' => $tokenHash,
                'ttl' => self::HANDOFF_TTL_SECONDS,
                'mins' => self::MAX_MINUTES,
                'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            ]
        );

        PlatformAuditLogger::log(
            'impersonation.started',
            'user',
            $impersonatedUserId,
            $tenantId,
            ['impersonation_uuid' => $uuid, 'reason' => $reason]
        );

        return [
            'raw_token' => $rawToken,
            'tenant_slug' => $target['tenant_slug'],
            'impersonation_uuid' => $uuid,
        ];
    }

    /**
     * Consumes a handoff token on the TENANT host and establishes the
     * impersonated tenant session. Must be called after the tenant session
     * has been started (SessionManager::start) for the resolved tenant.
     * Single-use and time-boxed: the token row is locked, verified unexpired
     * and unconsumed, then its hash is cleared so it can't be replayed.
     *
     * @throws RuntimeException if the token is invalid, expired, already
     *         used, or doesn't match the resolved tenant.
     */
    public static function activateFromHandoff(string $rawToken, int $resolvedTenantId): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
            throw new RuntimeException('Invalid impersonation handoff.');
        }

        $tokenHash = hash('sha256', $rawToken);

        Database::beginTransaction();
        try {
            $row = Database::raw(
                'SELECT id, platform_admin_id, tenant_id, impersonated_user_id
                 FROM impersonation_sessions
                 WHERE handoff_token_hash = :hash
                   AND handoff_expires_at > UTC_TIMESTAMP()
                   AND activated_at IS NULL
                   AND ended_at IS NULL
                 FOR UPDATE',
                ['hash' => $tokenHash]
            )->fetch();

            if ($row === false) {
                throw new RuntimeException('This impersonation link is invalid or has expired.');
            }

            // The token must be redeemed on the tenant it was issued for —
            // a token for SACCO A can't establish a session on SACCO B.
            if ((int) $row['tenant_id'] !== $resolvedTenantId) {
                throw new RuntimeException('This impersonation link does not match this SACCO.');
            }

            $user = Database::raw(
                'SELECT id, role_id, full_name FROM users WHERE id = :uid AND tenant_id = :tid AND status = :active LIMIT 1',
                ['uid' => $row['impersonated_user_id'], 'tid' => $resolvedTenantId, 'active' => 'active']
            )->fetch();

            if ($user === false) {
                throw new RuntimeException('The impersonated user is no longer available.');
            }

            $tenant = Database::raw(
                'SELECT slug, name FROM tenants WHERE id = :id',
                ['id' => $resolvedTenantId]
            )->fetch();

            // Consume the token (clear the hash) and record activation.
            Database::raw(
                'UPDATE impersonation_sessions
                 SET handoff_token_hash = NULL, activated_at = NOW()
                 WHERE id = :id',
                ['id' => $row['id']]
            );

            Database::commit();

            // Establish the tenant session, marked as impersonation. Fixation
            // defense at the moment of privilege assumption.
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $user['id'];
            $_SESSION['tenant_id'] = $resolvedTenantId;
            $_SESSION['role_id'] = (int) $user['role_id'];
            $_SESSION['last_activity'] = time();
            $_SESSION['authenticated_at'] = time();
            $_SESSION['impersonation'] = [
                'session_id' => (int) $row['id'],
                'platform_admin_id' => (int) $row['platform_admin_id'],
                'tenant_name' => $tenant === false ? '' : $tenant['name'],
                'impersonated_user_name' => $user['full_name'],
            ];
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    public static function isImpersonating(): bool
    {
        return isset($_SESSION['impersonation']);
    }

    public static function current(): ?array
    {
        return $_SESSION['impersonation'] ?? null;
    }

    /**
     * Enforces the hard time cap on the TENANT host. Called on every request
     * while impersonating. If the stored expiry has passed (or the row was
     * ended elsewhere), the tenant session is stripped and false is returned
     * so the caller can bounce the user out.
     */
    public static function enforceTimeCap(): bool
    {
        $marker = self::current();
        if ($marker === null) {
            return true;
        }

        $row = Database::raw(
            'SELECT (expires_at <= UTC_TIMESTAMP()) AS expired, ended_at
             FROM impersonation_sessions WHERE id = :id',
            ['id' => $marker['session_id']]
        )->fetch();

        if ($row === false || $row['ended_at'] !== null || (int) $row['expired'] === 1) {
            self::stop('expired');
            return false;
        }

        return true;
    }

    /**
     * Ends the current impersonation (TENANT host) and strips the tenant
     * session. Safe to call when not impersonating (no-op).
     *
     * @param string $reason one of 'explicit', 'expired', 'logout'
     */
    public static function stop(string $reason = 'explicit'): void
    {
        $marker = self::current();
        if ($marker === null) {
            return;
        }

        Database::raw(
            'UPDATE impersonation_sessions
             SET ended_at = NOW(), ended_reason = :reason
             WHERE id = :id AND ended_at IS NULL',
            ['reason' => $reason, 'id' => $marker['session_id']]
        );

        // Tenant-side audit note so there's a trail of the exit on the
        // tenant side too; never let an audit hiccup block teardown.
        try {
            AuditLogger::log('impersonation.ended', 'user', (int) ($_SESSION['user_id'] ?? 0), [
                'ended_reason' => $reason,
                'platform_admin_id' => $marker['platform_admin_id'] ?? null,
            ]);
        } catch (\Throwable) {
        }

        unset(
            $_SESSION['user_id'],
            $_SESSION['tenant_id'],
            $_SESSION['role_id'],
            $_SESSION['impersonation']
        );
        session_regenerate_id(true);
    }
}
