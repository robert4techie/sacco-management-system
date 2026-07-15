<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * TenantContext
 *
 * Resolves and holds the identity of the SACCO (tenant) that the current
 * HTTP request belongs to. This is the single source of truth for "which
 * tenant am I operating as" — every other tenant-aware class (Database,
 * AuditLogger, SessionManager, etc.) reads from here rather than resolving
 * tenancy independently, so there is exactly one place this logic can go wrong.
 *
 * Resolution order (configurable via TENANT_RESOLUTION_MODE):
 *   - subdomain: kpas.saccosystem.co.ug           -> slug "kpas"
 *   - path:      saccosystem.co.ug/kpas/dashboard  -> slug "kpas"
 *   - header:    X-Tenant-Slug: kpas               -> slug "kpas" (API clients)
 *
 * The resolved slug is validated against the `tenants` table and rejected if
 * the tenant does not exist or is suspended, so a malformed/forged host or
 * header can never grant access to another SACCO's data.
 */
final class TenantContext
{
    private static ?TenantContext $instance = null;

    private int $tenantId;
    private string $tenantUuid;
    private string $tenantSlug;
    private string $tenantName;
    private string $status;
    private array $settings;

    private function __construct(array $tenantRow)
    {
        $this->tenantId = (int) $tenantRow['id'];
        $this->tenantUuid = $tenantRow['uuid'];
        $this->tenantSlug = $tenantRow['slug'];
        $this->tenantName = $tenantRow['name'];
        $this->status = $tenantRow['status'];
        $this->settings = $tenantRow['settings'] ?? [];

        // THE CURRENCY COLUMNS WERE DEAD.
        //
        // Roughly a hundred places across this system read the currency like this:
        //
        //     $tenant->setting('currency_code', 'UGX')
        //     $tenant->setting('currency_minor_units', 2)
        //
        // But the currency lives in COLUMNS on the tenants table, not in the settings
        // JSON — so every one of those calls found nothing and silently fell back to
        // the hardcoded 'UGX' default. The columns were never read by anything.
        //
        // It looked fine only because KPAS happens to be in shillings. Set a tenant's
        // currency_code to KES and every page in the system would still have printed
        // UGX — on statements, receipts, the balance sheet, everything.
        //
        // Folding the columns into the settings map here fixes all ~100 call sites at
        // once, rather than editing a hundred files and hoping none was missed. An
        // explicit settings entry still wins, so nothing that was deliberately
        // overridden changes behaviour.
        if (!isset($this->settings['currency_code']) && isset($tenantRow['currency_code'])) {
            $this->settings['currency_code'] = (string) $tenantRow['currency_code'];
        }
        if (!isset($this->settings['currency_minor_units']) && isset($tenantRow['currency_minor_units'])) {
            $this->settings['currency_minor_units'] = (int) $tenantRow['currency_minor_units'];
        }
    }

    /**
     * Resolve the tenant for the current request and cache it for the
     * remainder of the request lifecycle. Call this once, early, from the
     * front controller (public/index.php) before any tenant-scoped code runs.
     *
     * @throws RuntimeException if no tenant can be resolved or it is inactive
     */
    public static function resolve(\PDO $rawConnection): self
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $slug = self::extractSlugFromRequest();

        if ($slug === null || $slug === '') {
            throw new RuntimeException('Unable to determine SACCO (tenant) from request.');
        }

        $stmt = $rawConnection->prepare(
            'SELECT id, uuid, slug, name, status, settings, currency_code, currency_minor_units
             FROM tenants WHERE slug = :slug LIMIT 1'
        );
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            throw new RuntimeException("Unknown SACCO tenant: {$slug}");
        }

        if ($row['status'] !== 'active') {
            throw new RuntimeException("This SACCO account is currently {$row['status']}.");
        }

        $row['settings'] = $row['settings'] ? json_decode($row['settings'], true) : [];

        self::$instance = new self($row);
        return self::$instance;
    }

    /**
     * Used by tests and background jobs (cron) where there is no HTTP
     * request to resolve tenancy from — the tenant is set explicitly.
     */
    public static function setForJob(array $tenantRow): self
    {
        $tenantRow['settings'] = $tenantRow['settings'] ?? [];
        self::$instance = new self($tenantRow);
        return self::$instance;
    }

    public static function current(): self
    {
        if (self::$instance === null) {
            throw new RuntimeException('TenantContext has not been resolved yet.');
        }
        return self::$instance;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    private static function extractSlugFromRequest(): ?string
    {
        $mode = $_ENV['TENANT_RESOLUTION_MODE'] ?? 'subdomain';

        switch ($mode) {
            case 'subdomain':
                $host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
                $baseDomain = strtolower($_ENV['TENANT_BASE_DOMAIN'] ?? '');
                if ($baseDomain !== '' && str_ends_with($host, $baseDomain)) {
                    $sub = rtrim(substr($host, 0, -strlen($baseDomain)), '.');
                    return $sub !== '' ? $sub : null;
                }
                return null;

            case 'path':
                $uri = trim($_SERVER['REQUEST_URI'] ?? '', '/');
                $segments = explode('/', $uri);
                return $segments[0] ?? null;

            case 'header':
                return $_SERVER['HTTP_X_TENANT_SLUG'] ?? null;

            default:
                throw new RuntimeException("Unsupported TENANT_RESOLUTION_MODE: {$mode}");
        }
    }

    public function id(): int
    {
        return $this->tenantId;
    }

    public function uuid(): string
    {
        return $this->tenantUuid;
    }

    public function slug(): string
    {
        return $this->tenantSlug;
    }

    public function name(): string
    {
        return $this->tenantName;
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    /**
     * Persists a change to this tenant's settings JSON and updates the
     * in-memory copy. Merges over existing settings rather than replacing
     * the whole blob, so a caller updating one key can't accidentally wipe
     * the others. Writes are scoped to this tenant's id, so one tenant can
     * never modify another's settings even if a bug passed the wrong id.
     */
    /**
     * Write settings, one key at a time, IN THE DATABASE.
     *
     * THE LOST UPDATE THIS FIXES.
     * This used to read the whole settings JSON into PHP, merge, and write the whole
     * blob back. So did actions/tenants/profile_action.php, separately. Two writers,
     * each holding a snapshot taken when their request began.
     *
     * Admin A opens Settings. Admin B opens the SACCO profile. A saves the statutory
     * reserve. B saves the phone number — writing back the blob B read BEFORE A's
     * change existed. A's reserve change is gone. No error, no conflict, no trace. The
     * same happens to one admin with two tabs open.
     *
     * JSON_SET writes only the keys actually being changed, and the database does the
     * merge. Two writers touching different keys can no longer erase each other.
     *
     * Key names are validated against a strict pattern because they are interpolated
     * into the JSON path — they can never be bound as parameters.
     */
    public function updateSettings(array $changes): void
    {
        if ($changes === []) {
            return;
        }

        $assignments = [];
        $params = ['id' => $this->tenantId];
        $i = 0;

        foreach ($changes as $key => $value) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
                throw new RuntimeException('Invalid settings key: ' . (string) $key);
            }

            $i++;
            $placeholder = 'v' . $i;

            // JSON_EXTRACT(?, '$') turns the encoded string into a real JSON value, so
            // integers stay integers, booleans stay booleans, and arrays stay arrays
            // rather than all becoming quoted strings.
            $assignments[] = sprintf("'$.%s', JSON_EXTRACT(:%s, '$')", $key, $placeholder);
            $params[$placeholder] = json_encode($value, JSON_THROW_ON_ERROR);
        }

        Database::raw(
            'UPDATE tenants
                SET settings = JSON_SET(COALESCE(settings, JSON_OBJECT()), ' . implode(', ', $assignments) . ')
              WHERE id = :id',
            $params
        );

        $this->settings = array_merge($this->settings, $changes);
    }
}
