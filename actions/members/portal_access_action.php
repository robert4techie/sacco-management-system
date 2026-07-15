<?php

declare(strict_types=1);

/**
 * POST /members/portal_access — reset a member's portal password, or disable
 * their portal access, depending on the "action" field. Reset generates a new
 * one-time password (shown once) and forces a change; disable turns access off
 * and clears the stored hash.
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

function back_member_pa(string $uuid, string $key, string $message): never
{
    flash_set($key, $message);
    redirect_to('/members/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'members.portal_access');
} catch (\RuntimeException $e) {
    back_member_pa($uuid, 'members_error', $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/members/list');
}

$action = $_POST['action'] ?? '';
if (!in_array($action, ['reset', 'disable'], true)) {
    back_member_pa($uuid, 'members_error', 'Invalid action.');
}

$tenant = TenantContext::current();

$member = Database::scoped(
    "SELECT id, portal_enabled, email, member_no FROM members WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($member === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}
if ((int) $member['portal_enabled'] !== 1) {
    back_member_pa($uuid, 'members_error', 'Portal access is not enabled for this member.');
}

if ($action === 'disable') {
    Database::scoped(
        "UPDATE members
         SET portal_enabled = 0, portal_password_hash = NULL, portal_must_change_password = 0,
             portal_failed_login_count = 0, portal_locked_until = NULL
         WHERE uuid = :uuid AND {tenant_scope}",
        ['uuid' => $uuid]
    );
    AuditLogger::log('member.portal_disabled', 'member', (int) $member['id']);
    back_member_pa($uuid, 'members_success', 'Portal access disabled.');
}

// action === 'reset'
$tempPassword = rtrim(strtr(base64_encode(random_bytes(9)), '+/', 'AB'), '=') . '9!';
Database::scoped(
    "UPDATE members
     SET portal_password_hash = :hash, portal_must_change_password = 1,
         portal_failed_login_count = 0, portal_locked_until = NULL, portal_password_changed_at = NULL
     WHERE uuid = :uuid AND {tenant_scope}",
    ['hash' => PasswordHasher::hash($tempPassword), 'uuid' => $uuid]
);
AuditLogger::log('member.portal_password_reset', 'member', (int) $member['id']);

flash_set('members_portal_credentials', [
    'login' => $member['email'] ?: $member['member_no'],
    'password' => $tempPassword,
]);
back_member_pa($uuid, 'members_success', 'Portal password reset. Share the new temporary password shown below.');
