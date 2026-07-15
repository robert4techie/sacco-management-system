<?php

declare(strict_types=1);

namespace App\Core;

/**
 * IdempotencyGuard
 *
 * A second, independent layer against duplicate processing, on top of
 * the CSRF one-time-token check (Csrf::verify already prevents most
 * accidental double-submissions). This guard is for the cases where that
 * isn't enough on its own:
 *
 *   - A request that legitimately succeeded server-side, but the response
 *     never reached the client (timeout, dropped connection) — the user
 *     or their browser retries with a fresh CSRF token, which would sail
 *     past the CSRF check and reprocess the transaction.
 *   - An API client (mobile app, integration) retrying a POST after not
 *     receiving a response, which has no session-bound CSRF token at all.
 *
 * The caller generates one idempotency key per logical operation
 * (typically a UUID rendered into a hidden form field, distinct from the
 * CSRF token) and passes it to begin(). The UNIQUE KEY on
 * (tenant_id, idempotency_key) makes a second attempt fail the INSERT
 * immediately — begin() catches that specific failure and returns false,
 * so the caller can short-circuit and return the original cached result
 * instead of, say, disbursing a loan twice.
 */
final class IdempotencyGuard
{
    /**
     * @return bool true if this is the first time this key has been seen
     *              (caller should proceed), false if it's a replay
     *              (caller should return the cached response, if any).
     */
    public static function begin(int $tenantId, string $idempotencyKey, string $action): bool
    {
        try {
            Database::raw(
                'INSERT INTO idempotency_keys (tenant_id, idempotency_key, action) VALUES (:tenant_id, :key, :action)',
                ['tenant_id' => $tenantId, 'key' => $idempotencyKey, 'action' => $action]
            );
            return true;
        } catch (\PDOException $e) {
            // SQLSTATE 23000 = integrity constraint violation (duplicate key).
            // Any other error is a real failure and must propagate normally.
            if ($e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }
    }

    public static function storeResult(int $tenantId, string $idempotencyKey, array $result): void
    {
        Database::raw(
            'UPDATE idempotency_keys SET response_snapshot = :snapshot WHERE tenant_id = :tenant_id AND idempotency_key = :key',
            ['snapshot' => json_encode($result), 'tenant_id' => $tenantId, 'key' => $idempotencyKey]
        );
    }

    public static function cachedResult(int $tenantId, string $idempotencyKey): ?array
    {
        $stmt = Database::raw(
            'SELECT response_snapshot FROM idempotency_keys WHERE tenant_id = :tenant_id AND idempotency_key = :key',
            ['tenant_id' => $tenantId, 'key' => $idempotencyKey]
        );
        $row = $stmt->fetch();

        if ($row === false || $row['response_snapshot'] === null) {
            return null;
        }

        return json_decode($row['response_snapshot'], true);
    }
}
