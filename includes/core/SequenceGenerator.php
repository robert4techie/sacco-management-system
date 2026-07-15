<?php

declare(strict_types=1);

namespace App\Core;

/**
 * SequenceGenerator
 *
 * Allocates human-readable, gapless-under-normal-operation numbers
 * (member_no, and later loan_no / savings account_no) per tenant, backed
 * by the `tenant_sequences` table.
 *
 * Deliberately NOT implemented as "SELECT MAX(member_no)+1 FROM members" —
 * that pattern reads a value, then a second request can read the same
 * "before" value before the first request's INSERT commits, and both
 * hand out the same number. This uses SELECT ... FOR UPDATE inside a
 * transaction instead, so a second concurrent caller blocks until the
 * first one's transaction commits or rolls back, and always sees the
 * updated value — the same row-locking pattern already used for login
 * lockout counters and password-reset token consumption.
 */
final class SequenceGenerator
{
    /**
     * @param string $prefix e.g. "KPAS" — typically the tenant's slug, uppercased
     * @param int $padLength zero-padding width for the numeric portion
     */
    public static function next(int $tenantId, string $sequenceName, string $prefix, int $padLength = 6): string
    {
        Database::beginTransaction();
        try {
            // Ensure a counter row exists for this tenant+sequence without
            // erroring if it already does (first call for a brand-new
            // tenant/sequence combination).
            Database::raw(
                'INSERT IGNORE INTO tenant_sequences (tenant_id, sequence_name, next_value) VALUES (:tenant_id, :name, 1)',
                ['tenant_id' => $tenantId, 'name' => $sequenceName]
            );

            $row = Database::raw(
                'SELECT next_value FROM tenant_sequences WHERE tenant_id = :tenant_id AND sequence_name = :name FOR UPDATE',
                ['tenant_id' => $tenantId, 'name' => $sequenceName]
            )->fetch();

            $value = (int) $row['next_value'];

            Database::raw(
                'UPDATE tenant_sequences SET next_value = next_value + 1 WHERE tenant_id = :tenant_id AND sequence_name = :name',
                ['tenant_id' => $tenantId, 'name' => $sequenceName]
            );

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        return $prefix . '-' . str_pad((string) $value, $padLength, '0', STR_PAD_LEFT);
    }
}
