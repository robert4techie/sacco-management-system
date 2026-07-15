<?php

declare(strict_types=1);

/**
 * POST /users/update_role
 *
 * Changes a user's role. Guards: the target must belong to this tenant, the
 * new role must belong to this tenant, and an admin cannot change their OWN
 * role (which could strip their own access and lock everyone out of user
 * administration).
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AdminGuard;
use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('users.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = $_POST['uuid'] ?? '';

function back_to_user(string $uuid, string $key, string $message): never
{
    flash_set($key, $message);
    redirect_to('/users/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'users.update_role');
} catch (\RuntimeException $e) {
    back_to_user($uuid, 'users_error', $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/users/list');
}

$roleId = filter_var($_POST['role_id'] ?? '', FILTER_VALIDATE_INT);
if ($roleId === false || $roleId <= 0) {
    back_to_user($uuid, 'users_error', 'Choose a valid role.');
}

$tenant = TenantContext::current();

$user = Database::scoped(
    "SELECT id, role_id FROM users WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($user === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

// Self-protection: can't change your own role.
if ((int) $user['id'] === (int) SessionManager::userId()) {
    back_to_user($uuid, 'users_error', 'You cannot change your own role.');
}

// The role must belong to this tenant.
$role = Database::scoped("SELECT id FROM roles WHERE id = :id AND {tenant_scope}", ['id' => $roleId])->fetch();
if ($role === false) {
    back_to_user($uuid, 'users_error', 'That role does not exist.');
}

if ((int) $user['role_id'] === $roleId) {
    back_to_user($uuid, 'users_success', 'No change — the user already has that role.');
}

// THE SACCO MUST ALWAYS HAVE AN ADMINISTRATOR.
// Demoting the last admin would leave nobody able to create users, reset passwords, or
// restore access — with no way back in short of a developer editing the database by
// hand. Every real system refuses this; so does this one.
try {
    AdminGuard::assertCanChangeRole($tenant->id(), (int) $user['id'], (int) $roleId);
} catch (\RuntimeException $e) {
    back_to_user($uuid, 'users_error', $e->getMessage());
}

// NOTE: no session invalidation here, and that is deliberate. require_login() now
// re-reads the user's role from the database on EVERY request, so the new permissions
// take effect on their very next click. Forcing a logout would be a worse experience
// for no extra security — the old role is already dead the instant this commits.
Database::scoped(
    "UPDATE users SET role_id = :role_id WHERE uuid = :uuid AND {tenant_scope}",
    ['role_id' => $roleId, 'uuid' => $uuid]
);

AuditLogger::log('user.role_changed', 'user', (int) $user['id'], [
    'from_role_id' => (int) $user['role_id'],
    'to_role_id' => $roleId,
]);

back_to_user($uuid, 'users_success', 'Role updated.');
