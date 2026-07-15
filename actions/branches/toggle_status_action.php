<?php

declare(strict_types=1);

/**
 * POST /branches/toggle_status — activate/deactivate a branch. The HQ branch
 * can't be deactivated (there must always be a head office).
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
require_permission('branches.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = $_POST['uuid'] ?? '';

function back_toggle(string $uuid, string $key, string $message): never
{
    flash_set($key, $message);
    redirect_to('/branches/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'branches.toggle_status');
} catch (\RuntimeException $e) {
    back_toggle($uuid, 'branches_error', $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/branches/list');
}

$action = $_POST['action'] ?? '';
if (!in_array($action, ['activate', 'deactivate'], true)) {
    back_toggle($uuid, 'branches_error', 'Invalid action.');
}

$tenant = TenantContext::current();

$branch = Database::scoped(
    "SELECT id, name, is_hq, status FROM branches WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($branch === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

if ($action === 'deactivate' && (int) $branch['is_hq'] === 1) {
    back_toggle($uuid, 'branches_error', 'The HQ branch cannot be deactivated — a SACCO must always have a head office.');
}

// A BRANCH WITH PEOPLE STILL IN IT CANNOT BE CLOSED.
//
// Deactivating used to be a single UPDATE. The staff and members attached to the
// branch were simply left pointing at a closed office: a cashier still assigned to a
// branch that no longer exists, members whose records name a branch nobody can select
// any more. Nothing broke loudly — the rows just quietly became wrong, and every
// branch report from then on was missing them.
//
// Closing a branch in the real world means MOVING ITS PEOPLE FIRST. The system now
// insists on the same order.
if ($action === 'deactivate') {
    // Database::raw, not scoped(): scoped() injects :__tenant_id into a {tenant_scope}
    // placeholder, and this query has none to inject it into — PDO then refuses to bind
    // an undefined parameter (HY093) and the whole request dies. The tenant is scoped
    // explicitly here instead, which is what the subqueries need anyway.
    $counts = Database::raw(
        "SELECT
            (SELECT COUNT(*) FROM users u
              WHERE u.branch_id = :bid1 AND u.tenant_id = :tid1 AND u.status = 'active') AS staff,
            (SELECT COUNT(*) FROM members m
              WHERE m.branch_id = :bid2 AND m.tenant_id = :tid2 AND m.status = 'active') AS members",
        [
            'bid1' => (int) $branch['id'], 'tid1' => $tenant->id(),
            'bid2' => (int) $branch['id'], 'tid2' => $tenant->id(),
        ]
    )->fetch();

    $staff = (int) $counts['staff'];
    $members = (int) $counts['members'];

    if ($staff > 0 || $members > 0) {
        $parts = [];
        if ($staff > 0) {
            $parts[] = $staff . ' ' . ($staff === 1 ? 'staff member' : 'staff members');
        }
        if ($members > 0) {
            $parts[] = $members . ' ' . ($members === 1 ? 'SACCO member' : 'SACCO members');
        }

        back_toggle(
            $uuid,
            'branches_error',
            $branch['name'] . ' still has ' . implode(' and ', $parts) . ' assigned to it. Move them to another '
            . 'branch first — otherwise they would be left pointing at a branch that no longer operates, and every '
            . 'branch report from then on would quietly omit them.'
        );
    }
}

$newStatus = $action === 'deactivate' ? 'inactive' : 'active';
Database::scoped(
    "UPDATE branches SET status = :status WHERE uuid = :uuid AND {tenant_scope}",
    ['status' => $newStatus, 'uuid' => $uuid]
);

AuditLogger::log('branch.status_changed', 'branch', (int) $branch['id'], ['to' => $newStatus]);
back_toggle($uuid, 'branches_success', $action === 'deactivate' ? 'Branch deactivated.' : 'Branch reactivated.');
