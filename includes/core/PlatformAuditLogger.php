<?php

declare(strict_types=1);

namespace App\Core;

/**
 * PlatformAuditLogger
 *
 * Append-only audit trail for platform-level actions (creating SACCOs,
 * starting/ending impersonation, suspending tenants). Separate from the
 * tenant AuditLogger because those actions belong to no single tenant —
 * audit_logs.tenant_id is NOT NULL, so platform events can't live there.
 *
 * Every write records which platform admin acted and, where relevant, which
 * tenant was targeted, so a reviewer can answer both "what did this admin
 * do" and "who from the platform touched this SACCO".
 */
final class PlatformAuditLogger
{
    public static function log(
        string $action,
        ?string $entityType = null,
        ?int $entityId = null,
        ?int $targetTenantId = null,
        array $metadata = []
    ): void {
        $adminId = PlatformAuth::platformAdminId();

        Database::raw(
            'INSERT INTO platform_audit_logs
                (platform_admin_id, action, entity_type, entity_id, target_tenant_id, metadata, ip_address)
             VALUES (:admin_id, :action, :entity_type, :entity_id, :target_tenant, :metadata, :ip)',
            [
                'admin_id' => $adminId,
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'target_tenant' => $targetTenantId,
                'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
                'ip' => self::clientIp(),
            ]
        );
    }

    private static function clientIp(): ?string
    {
        return $_SERVER['REMOTE_ADDR'] ?? null;
    }
}
