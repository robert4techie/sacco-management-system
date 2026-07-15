<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * Database
 *
 * Thin wrapper around PDO that makes tenant isolation the default rather
 * than something each action file has to remember to do.
 *
 * Two ways to query:
 *
 *   1. scoped()  — for any table that has a tenant_id column (members,
 *      savings_accounts, loans, ...). Automatically adds
 *      "AND tenant_id = :__tenant_id" to the WHERE clause and injects the
 *      current tenant's id as a bound parameter. This is the method almost
 *      all application code should use.
 *
 *   2. raw()     — for genuinely tenant-agnostic queries only (the `tenants`
 *      table itself, platform-level super-admin reports, migrations). Used
 *      sparingly and reviewed carefully in code review, since a raw() query
 *      against a tenant-scoped table is a data leak waiting to happen.
 *
 * A single PDO connection is shared across the request (one DB per platform,
 * not one DB per tenant) — this keeps operations (backups, migrations,
 * cross-tenant platform reporting) simple at the scale a SACCO platform like
 * this typically runs at. If a specific tenant ever needs full physical
 * isolation (e.g. a regulatory requirement), that tenant can be migrated to
 * its own database without changing any application code, since this class
 * is the only place that knows how connections are obtained.
 */
final class Database
{
    private static ?PDO $connection = null;

    public static function connection(): PDO
    {
        if (self::$connection === null) {
            self::$connection = self::connect();
        }
        return self::$connection;
    }

    private static function connect(): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $_ENV['DB_HOST'],
            $_ENV['DB_PORT'] ?? '3306',
            $_ENV['DB_NAME'],
            $_ENV['DB_CHARSET'] ?? 'utf8mb4'
        );

        try {
            $pdo = new PDO($dsn, $_ENV['DB_USER'], $_ENV['DB_PASS'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);

            // Align the DB session clock with the application timezone so that
            // MySQL NOW() and PHP date() agree. Without this, timestamps
            // written by PHP (app tz) and compared against NOW() (server tz)
            // can be hours apart — e.g. queued jobs would never look "due".
            // We pass a numeric ±HH:MM offset (not a named zone) so it works
            // even where MySQL's named-timezone tables aren't loaded.
            $offset = (new \DateTime('now', new \DateTimeZone($_ENV['APP_TIMEZONE'] ?? 'UTC')))->format('P');
            $stmt = $pdo->prepare('SET time_zone = ?');
            $stmt->execute([$offset]);

            return $pdo;
        } catch (PDOException $e) {
            // Never leak DSN/credentials into logs or responses.
            error_log('[Database] Connection failed: ' . $e->getMessage());
            throw new RuntimeException('Database connection failed.');
        }
    }

    /**
     * Run a tenant-scoped SELECT/UPDATE/DELETE. $sql must contain a
     * {tenant_scope} placeholder in the WHERE clause, e.g.:
     *
     *   Database::scoped(
     *       "SELECT * FROM loans WHERE status = :status AND {tenant_scope}",
     *       ['status' => 'active']
     *   );
     *
     * which is expanded to "... AND tenant_id = :__tenant_id" with the
     * current tenant's id bound automatically. This makes the scoping
     * visible in the SQL at the call site (so it's obvious in review) while
     * making it impossible to forget the bound parameter.
     */
    public static function scoped(string $sql, array $params = []): PDOStatement
    {
        $tenantId = TenantContext::current()->id();

        $sql = str_replace('{tenant_scope}', 'tenant_id = :__tenant_id', $sql);
        $params['__tenant_id'] = $tenantId;

        $stmt = self::connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /**
     * For inserts into tenant-scoped tables: merges tenant_id into the
     * column list automatically so it can never be omitted by accident.
     *
     *   Database::insertScoped('members', [
     *       'first_name' => 'Jane',
     *       'last_name'  => 'Doe',
     *   ]);
     */
    public static function insertScoped(string $table, array $columns): string
    {
        $columns['tenant_id'] = TenantContext::current()->id();

        $fields = array_keys($columns);
        $placeholders = array_map(fn ($f) => ":{$f}", $fields);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $fields),
            implode(', ', $placeholders)
        );

        $stmt = self::connection()->prepare($sql);
        $stmt->execute($columns);

        return self::connection()->lastInsertId();
    }

    /**
     * Tenant-agnostic query. Use only for platform tables (tenants,
     * platform_admins) or cross-tenant aggregate reporting explicitly
     * intended to span SACCOs. Do not use this as a shortcut around scoped().
     */
    public static function raw(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /**
     * Transaction depth counter. MySQL/InnoDB does not support truly
     * nested transactions, so if a helper that manages its own
     * transaction (e.g. SequenceGenerator) is called from within a
     * larger transaction already opened by an action file, a naive second
     * beginTransaction() throws "There is already an active transaction".
     *
     * These wrappers make nesting safe by counting depth: only the
     * outermost beginTransaction() actually opens a DB transaction, and
     * only the matching outermost commit() actually commits. An inner
     * rollBack() marks the whole transaction as doomed so the outer
     * commit() can't accidentally persist a partial result. This gives
     * callers simple, composable begin/commit/rollBack semantics without
     * every one of them having to know whether it's the outermost caller.
     */
    private static int $transactionDepth = 0;
    private static bool $transactionRollbackOnly = false;

    public static function beginTransaction(): void
    {
        if (self::$transactionDepth === 0) {
            self::connection()->beginTransaction();
            self::$transactionRollbackOnly = false;
        }
        self::$transactionDepth++;
    }

    public static function commit(): void
    {
        if (self::$transactionDepth === 0) {
            throw new \RuntimeException('commit() called with no active transaction.');
        }

        self::$transactionDepth--;

        if (self::$transactionDepth === 0) {
            if (self::$transactionRollbackOnly) {
                // An inner rollBack() doomed the transaction — honor it
                // rather than committing a partial result.
                self::connection()->rollBack();
                self::$transactionRollbackOnly = false;
                throw new \RuntimeException('Transaction was marked rollback-only by an inner scope.');
            }
            self::connection()->commit();
        }
    }

    public static function rollBack(): void
    {
        if (self::$transactionDepth === 0) {
            return;
        }

        self::$transactionDepth--;

        if (self::$transactionDepth === 0) {
            self::connection()->rollBack();
            self::$transactionRollbackOnly = false;
        } else {
            // Inner scope rolled back: the outer transaction can no longer
            // be safely committed, so mark it doomed.
            self::$transactionRollbackOnly = true;
        }
    }

    /**
     * Runs a closure inside a transaction, committing if it returns and
     * rolling back if it throws. Composes with the depth counter, so it's
     * safe to nest and safe to call from within an already-open transaction.
     * The closure's return value is passed through.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function transactional(callable $fn): mixed
    {
        self::beginTransaction();
        try {
            $result = $fn();
            self::commit();
            return $result;
        } catch (\Throwable $e) {
            self::rollBack();
            throw $e;
        }
    }
}
