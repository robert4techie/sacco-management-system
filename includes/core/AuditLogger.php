<?php

declare(strict_types=1);

namespace App\Core;

/**
 * AuditLogger
 *
 * Writes to the append-only `audit_logs` table. This is distinct from
 * Logger (which writes operational/debug logs to disk for developers) —
 * AuditLogger records business-meaningful events for compliance and
 * incident review ("who approved this loan", "who changed this user's
 * role"), scoped per tenant, queryable by staff with the audit_logs.view
 * permission.
 *
 * By convention, no action file in this codebase issues UPDATE or DELETE
 * against audit_logs — treat it as write-once. If a mistaken entry needs
 * correcting, log a new corrective entry rather than editing history.
 */
final class AuditLogger
{
    public static function log(
        string $action,
        ?string $entityType = null,
        ?int $entityId = null,
        array $metadata = []
    ): void {
        $tenantId = null;
        try {
            $tenantId = TenantContext::current()->id();
        } catch (\Throwable) {
            // No tenant resolved (e.g. a platform-level action) — leave null.
        }

        Database::raw(
            'INSERT INTO audit_logs (tenant_id, user_id, action, entity_type, entity_id, metadata, ip_address)
             VALUES (:tenant_id, :user_id, :action, :entity_type, :entity_id, :metadata, :ip_address)',
            [
                'tenant_id' => $tenantId,
                'user_id' => $_SESSION['user_id'] ?? null,
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'metadata' => $metadata !== [] ? json_encode($metadata) : null,
                'ip_address' => self::clientIp(),
            ]
        );
    }

    /**
     * Resolves the client IP with basic proxy-header awareness. Only
     * trusts X-Forwarded-For when TRUSTED_PROXY is configured — blindly
     * trusting this header lets a client spoof its own IP in the audit
     * trail, which defeats the purpose of recording it.
     */
    public static function clientIp(): string
    {
        if (($_ENV['TRUSTED_PROXY'] ?? '') !== '' && isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $forwardedFor = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0];
            return trim($forwardedFor);
        }

        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }
}
