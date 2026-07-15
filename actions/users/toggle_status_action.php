<?php

declare(strict_types=1);

/**
 * POST /users/toggle_status
 *
 * Suspends or reactivates a user. Suspension is a soft state change (the
 * user's records and history are kept; they simply can't sign in) — users
 * are never hard-deleted, which keeps audit trails and foreign keys intact.
 * An admin cannot suspend their OWN account.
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

function back_to_user_status(string $uuid, string $key, string $message): never
{
    flash_set($key, $message);
    redirect_to('/users/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'users.toggle_status');
} catch (\RuntimeException $e) {
    back_to_user_status($uuid, 'users_error', $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/users/list');
}

$action = $_POST['action'] ?? '';
if (!in_array($action, ['suspend', 'reactivate'], true)) {
    back_to_user_status($uuid, 'users_error', 'Invalid action.');
}

$tenant = TenantContext::current();

$user = Database::scoped(
    "SELECT id, status FROM users WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($user === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

// Self-protection: can't suspend yourself.
if ((int) $user['id'] === (int) SessionManager::userId()) {
    back_to_user_status($uuid, 'users_error', 'You cannot change your own account status.');
}

$newStatus = $action === 'suspend' ? 'suspended' : 'active';
if ($user['status'] === $newStatus) {
    back_to_user_status($uuid, 'users_success', 'No change — the user is already ' . $newStatus . '.');
}

// THE SACCO MUST ALWAYS HAVE AN ADMINISTRATOR.
// Self-protection already stopped you suspending yourself — but nothing stopped you
// suspending the OTHER admin. A SACCO with no active administrator has no way back
// in: nobody can create a user, reset a password, or restore a role. Recovery would
// need a developer editing the database by hand, which on shared hosting could mean
// days of downtime with members' money locked inside.
if ($newStatus === 'suspended') {
    try {
        AdminGuard::assertCanSuspend($tenant->id(), (int) $user['id']);
    } catch (\RuntimeException $e) {
        back_to_user_status($uuid, 'users_error', $e->getMessage());
    }
}

// SUSPENDING NOW ENDS THEIR LIVE SESSION.
//
// It used to change a database column and nothing else. The user stayed logged in —
// a cashier dismissed for theft went on taking money, while the admin was reassured
// that "they can no longer sign in". True, and worthless: he never had to sign in
// again.
//
// sessions_invalidated_at is the kill switch. require_login() re-validates against it
// on every request, so the suspended user is thrown out on their very next click.
Database::scoped(
    "UPDATE users
        SET status = :status,
            sessions_invalidated_at = CASE WHEN :status2 = 'suspended' THEN NOW() ELSE sessions_invalidated_at END
      WHERE uuid = :uuid AND {tenant_scope}",
    ['status' => $newStatus, 'status2' => $newStatus, 'uuid' => $uuid]
);

// Also revoke any "remember me" tokens, or the browser would silently log them
// straight back in.
if ($newStatus === 'suspended') {
    SessionManager::revokeAllSessionsForUser($tenant->id(), (int) $user['id']);
}

AuditLogger::log('user.status_changed', 'user', (int) $user['id'], [
    'from' => $user['status'],
    'to' => $newStatus,
]);

back_to_user_status(
    $uuid,
    'users_success',
    $action === 'suspend'
        ? 'Suspended. They have been signed out immediately — their session ended on their next click, and they cannot sign in again.'
        : 'Reactivated. They can sign in again.'
);
