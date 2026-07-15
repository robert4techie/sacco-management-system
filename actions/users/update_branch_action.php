<?php

declare(strict_types=1);

/**
 * POST /users/update_branch — move a staff member to another branch.
 *
 * This did not exist. users.branch_id has been in the schema all along, and the branch
 * list has a "Staff" column that counts it — but NO SCREEN ANYWHERE SET IT. Every staff
 * account created in production would have been branch-less forever, and that column
 * would have read zero for all time.
 *
 * It is also what makes closing a branch possible at all: the branches module now
 * refuses to deactivate a branch that still has people in it, and this is how you move
 * them out first.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('users.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = (string) ($_POST['uuid'] ?? '');

function back_to_user_branch(string $uuid, string $key, string $message): never
{
    flash_set($key, $message);
    redirect_to('/users/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'users.update_branch');
} catch (\RuntimeException $e) {
    back_to_user_branch($uuid, 'users_error', $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/users/list');
}

$branchId = filter_var($_POST['branch_id'] ?? '', FILTER_VALIDATE_INT);
if ($branchId === false || $branchId <= 0) {
    back_to_user_branch($uuid, 'users_error', 'Choose a valid branch.');
}

$tenant = TenantContext::current();

$user = Database::scoped(
    "SELECT id, full_name, branch_id FROM users WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($user === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

// The branch must belong to this SACCO and still be open. Moving someone INTO a closed
// branch would recreate exactly the orphan that closing a branch now refuses to create.
$branch = Database::scoped(
    "SELECT id, name FROM branches WHERE id = :id AND status = 'active' AND {tenant_scope}",
    ['id' => $branchId]
)->fetch();
if ($branch === false) {
    back_to_user_branch($uuid, 'users_error', 'That branch does not exist, or is no longer active.');
}

if ((int) $user['branch_id'] === $branchId) {
    back_to_user_branch($uuid, 'users_success', 'No change — they are already based at ' . $branch['name'] . '.');
}

Database::scoped(
    "UPDATE users SET branch_id = :bid WHERE uuid = :uuid AND {tenant_scope}",
    ['bid' => $branchId, 'uuid' => $uuid]
);

AuditLogger::log('user.branch_changed', 'user', (int) $user['id'], [
    'from_branch_id' => $user['branch_id'] !== null ? (int) $user['branch_id'] : null,
    'to_branch_id' => $branchId,
]);

back_to_user_branch($uuid, 'users_success', $user['full_name'] . ' is now based at ' . $branch['name'] . '.');
