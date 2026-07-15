<?php

declare(strict_types=1);

/**
 * POST /platform/create_tenant
 *
 * Provisions a whole new SACCO: the tenant row, its HQ branch, the standard
 * role set, and a first admin user (with a generated temporary password that
 * must be changed on first login). All in one transaction — a half-created
 * SACCO (tenant with no admin, or roles but no tenant) would be worse than
 * none, so it's all-or-nothing.
 *
 * The generated password is shown to the platform admin exactly once, via a
 * flash message, and never stored in plaintext.
 */

require_once __DIR__ . '/../../includes/platform_config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/functions.php';

use App\Core\Database;
use App\Core\PasswordHasher;
use App\Core\PlatformAuditLogger;
use App\Core\TenantProvisioningService;
use App\Core\PlatformAuth;
use App\Core\Uuid;
use App\Core\Validator;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

if (!PlatformAuth::isAuthenticated()) {
    http_response_code(401);
    exit('Authentication required.');
}

function fail_create_tenant(string $message, array $errors = []): never
{
    flash_set('platform_error', $message);
    flash_set('old_input', $_POST);
    if ($errors !== []) {
        flash_set('errors', $errors);
    }
    redirect_to('/platform/dashboard');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'platform.create_tenant');
} catch (\RuntimeException $e) {
    fail_create_tenant($e->getMessage());
}

$validator = new Validator($_POST);
$validator->required('name')->maxLength('name', 150);
$validator->required('slug')->maxLength('slug', 63);
$validator->required('admin_email')->email('admin_email');
$validator->required('admin_name')->maxLength('admin_name', 150);

if ($validator->fails()) {
    fail_create_tenant('Please correct the errors below.', $validator->errors());
}

$data = $validator->validated();

// Slug must be a clean DNS label — it becomes a subdomain.
$slug = strtolower(trim($data['slug']));
if (!preg_match('/^[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?$/', $slug)) {
    fail_create_tenant('Slug must be a valid subdomain (lowercase letters, digits, hyphens).', ['slug' => 'Invalid slug.']);
}

// Uniqueness check up front (also enforced by the unique key, but a clean
// message is friendlier than a constraint violation).
$existing = Database::raw('SELECT id FROM tenants WHERE slug = :slug', ['slug' => $slug])->fetch();
if ($existing !== false) {
    fail_create_tenant('A SACCO with that slug already exists.', ['slug' => 'Already taken.']);
}

// Generate a temporary password: shown once, hashed at rest.
$tempPassword = base64_encode(random_bytes(9)); // ~12 chars, URL-safe-ish
$tempPassword = rtrim(strtr($tempPassword, '+/', 'AB'), '=') . '9!'; // ensure it clears the policy

$tenantUuid = Uuid::v4();
$roleAdminUuid = Uuid::v4();

try {
    Database::beginTransaction();

    Database::raw(
        "INSERT INTO tenants (uuid, slug, name, currency_code, currency_minor_units, status, settings)
         VALUES (:uuid, :slug, :name, 'UGX', 2, 'active', JSON_OBJECT('financial_year_start_month', 1, 'statutory_reserve_pct', 10))",
        ['uuid' => $tenantUuid, 'slug' => $slug, 'name' => $data['name']]
    );
    $tenantId = (int) Database::connection()->lastInsertId();

    // HQ branch.
    Database::raw(
        "INSERT INTO branches (tenant_id, uuid, name, is_hq, status) VALUES (:tid, :uuid, 'Head Office', 1, 'active')",
        ['tid' => $tenantId, 'uuid' => Uuid::v4()]
    );

    // Standard role set (mirrors the seed). Admin first so we can attach the
    // first user to it.
    $roles = [
        ['admin', json_encode(['*'])],
        ['manager', json_encode(['members.*', 'loans.*', 'savings.*', 'shares.*', 'branches.*', 'assets.*', 'expenses.request', 'expenses.view', 'income.record', 'income.view', 'notifications.view', 'notifications.manage', 'reports.view', 'reports.financial', 'documents.view', 'documents.manage', 'guarantors.view', 'repayments.view'])],
        ['loan_officer', json_encode(['loans.create', 'loans.view', 'loans.guarantors.manage', 'members.view', 'members.register', 'guarantors.view'])],
        ['cashier', json_encode(['savings.deposit', 'savings.withdraw.request', 'savings.view', 'shares.purchase.request', 'shares.transfer.request', 'shares.view', 'members.view', 'loans.view', 'repayments.record', 'repayments.view'])],
        ['accountant', json_encode(['accounting.*', 'expenses.*', 'income.*', 'assets.*', 'dividends.*', 'reports.view', 'reports.financial', 'documents.view', 'repayments.view'])],
        ['auditor', json_encode(['reports.view', 'audit_logs.view', 'documents.view', 'guarantors.view', 'repayments.view'])],
    ];

    $adminRoleId = null;
    foreach ($roles as [$roleName, $perms]) {
        Database::raw(
            'INSERT INTO roles (tenant_id, name, permissions, is_system) VALUES (:tid, :name, :perms, 1)',
            ['tid' => $tenantId, 'name' => $roleName, 'perms' => $perms]
        );
        if ($roleName === 'admin') {
            $adminRoleId = (int) Database::connection()->lastInsertId();
        }
    }

    // First admin user — forced to change password on first login.
    Database::raw(
        "INSERT INTO users (tenant_id, uuid, role_id, email, full_name, password_hash, status, must_change_password)
         VALUES (:tid, :uuid, :role_id, :email, :name, :hash, 'active', 1)",
        [
            'tid' => $tenantId,
            'uuid' => Uuid::v4(),
            'role_id' => $adminRoleId,
            'email' => $data['admin_email'],
            'name' => $data['admin_name'],
            'hash' => PasswordHasher::hash($tempPassword),
        ]
    );

    // Sequence counters this tenant will need.
    foreach (['member_no', 'savings_account_no', 'loan_no'] as $seq) {
        Database::raw(
            'INSERT INTO tenant_sequences (tenant_id, sequence_name, next_value) VALUES (:tid, :name, 1)',
            ['tid' => $tenantId, 'name' => $seq]
        );
    }

    // ---------------------------------------------------------------------------
    // WITHOUT THIS THE SACCO IS BORN BROKEN.
    //
    // Provisioning used to stop at the tenant, the HQ branch, the roles and the first
    // admin — and hand over a SACCO with ZERO chart of accounts and ZERO products.
    // Every module in this system posts a double entry: savings, loans, shares, fees,
    // expenses. With no accounts to post to, the first cashier to take the first
    // deposit fails. The SACCO could be signed into, and nothing else.
    //
    // A SACCO cannot open its doors without a general ledger. It gets one here.
    // ---------------------------------------------------------------------------
    TenantProvisioningService::seedChartOfAccounts($tenantId);
    TenantProvisioningService::seedProducts($tenantId);

    // Refuse to hand over a SACCO that cannot record a transaction. Inside the
    // transaction, so a failure rolls the whole thing back rather than leaving a
    // broken tenant that someone can log into and try to work in.
    TenantProvisioningService::assertUsable($tenantId);

    Database::commit();
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'platform.create_tenant']);
    fail_create_tenant('Failed to create the SACCO due to a server error. Please try again.');
}

PlatformAuditLogger::log('tenant.created', 'tenant', $tenantId, $tenantId, [
    'slug' => $slug,
    'admin_email' => $data['admin_email'],
]);

flash_set('platform_success', sprintf(
    'SACCO "%s" created. First admin: %s — temporary password: %s  (shown once; they must change it on first login.)',
    $data['name'],
    $data['admin_email'],
    $tempPassword
));
redirect_to('/platform/dashboard');
