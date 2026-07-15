<?php

declare(strict_types=1);

/**
 * POST /members/enable_portal
 *
 * Staff enable self-service portal access for an ACTIVE member. Generates a
 * one-time temporary password (shown once), stores only its Argon2id hash,
 * and forces a change on first sign-in. Only active members are eligible —
 * pending/suspended members can't be given portal access.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\PasswordHasher;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('members.manage_portal');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = $_POST['uuid'] ?? '';

function back_member(string $uuid, string $key, string $message): never
{
    flash_set($key, $message);
    redirect_to('/members/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'members.enable_portal');
} catch (\RuntimeException $e) {
    back_member($uuid, 'members_error', $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/members/list');
}

$tenant = TenantContext::current();

$member = Database::scoped(
    "SELECT id, status, portal_enabled, email, member_no FROM members WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($member === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}
if ($member['status'] !== 'active') {
    back_member($uuid, 'members_error', 'Only active members can be given portal access.');
}

// Temporary password: shown once, hashed at rest, must be changed on first
// sign-in. Same construction as the staff users module.
$tempPassword = rtrim(strtr(base64_encode(random_bytes(9)), '+/', 'AB'), '=') . '9!';

Database::scoped(
    "UPDATE members
     SET portal_enabled = 1, portal_password_hash = :hash, portal_must_change_password = 1,
         portal_failed_login_count = 0, portal_locked_until = NULL, portal_password_changed_at = NULL
     WHERE uuid = :uuid AND {tenant_scope}",
    ['hash' => PasswordHasher::hash($tempPassword), 'uuid' => $uuid]
);

AuditLogger::log('member.portal_enabled', 'member', (int) $member['id']);

flash_set('members_portal_credentials', [
    'login' => $member['email'] ?: $member['member_no'],
    'password' => $tempPassword,
]);
back_member($uuid, 'members_success', 'Portal access enabled. Share the temporary password shown below.');
