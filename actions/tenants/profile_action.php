<?php

declare(strict_types=1);

/**
 * POST /tenants/profile — update the SACCO's own organization profile: name
 * and registration number (columns), plus contact email/phone/address (kept
 * on the tenant settings JSON). Currency and slug are intentionally NOT
 * editable here. Admin-only (settings.manage).
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\TenantContext;
use App\Core\Validator;

require_login();
require_permission('settings.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_tenant_profile(string $message): never
{
    flash_set('tenant_profile_error', $message);
    redirect_to('/tenants/profile');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'tenants.profile');
} catch (\RuntimeException $e) {
    fail_tenant_profile($e->getMessage());
}

$validator = new Validator($_POST);
$validator->required('name')->maxLength('name', 150);
$validator->optional('registration_no')->maxLength('registration_no', 100);
$validator->optional('contact_email')->email('contact_email')->maxLength('contact_email', 150);
$validator->optional('contact_phone')->maxLength('contact_phone', 30);
$validator->optional('physical_address')->maxLength('physical_address', 255);

if ($validator->fails()) {
    // Keep the per-field errors so the form can mark the offending field, rather than
    // showing one generic banner and leaving the admin to guess which box is wrong.
    flash_set('errors', $validator->errors());
    flash_set('old_input', $_POST);
    fail_tenant_profile('Please correct the highlighted fields.');
}
$data = $validator->validated();
$tenant = TenantContext::current();

// The contact fields go through TenantContext::updateSettings(), which now writes each
// key INDEPENDENTLY with JSON_SET.
//
// This file used to do its own read-modify-write of the whole settings JSON — and so
// did the Settings page. Two writers, each holding a snapshot from the moment their
// request began. An admin saving a phone number here would write back a blob that
// predated someone else's change to the statutory reserve, and silently erase it. The
// same thing happened to a single admin with two tabs open.
//
// Now only the three keys below are touched. Nothing else in the settings can be lost.
$tenant->updateSettings([
    'contact_email' => trim((string) ($data['contact_email'] ?? '')),
    'contact_phone' => trim((string) ($data['contact_phone'] ?? '')),
    'physical_address' => trim((string) ($data['physical_address'] ?? '')),
]);

// The name and registration number are real COLUMNS, so they are written directly.
Database::raw(
    "UPDATE tenants SET name = :name, registration_no = :reg WHERE id = :id",
    [
        'name' => trim($data['name']),
        'reg' => ($data['registration_no'] ?? '') !== '' ? trim($data['registration_no']) : null,
        'id' => $tenant->id(),
    ]
);

AuditLogger::log('tenant.profile_updated', 'tenant', $tenant->id());
flash_set('tenant_profile_success', 'SACCO profile updated.');
redirect_to('/tenants/profile');
