<?php

declare(strict_types=1);

/**
 * POST /expenses/reject — reject a pending expense with a required reason
 * (checker step; must differ from the requester). No ledger posting.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();
require_permission('expenses.approve');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = $_POST['uuid'] ?? '';

function fail_reject(string $uuid, string $message): never
{
    flash_set('expenses_error', $message);
    redirect_to('/expenses/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'expenses.reject');
} catch (\RuntimeException $e) {
    fail_reject($uuid, $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/expenses/list');
}

$validator = new Validator($_POST);
$validator->required('reason')->maxLength('reason', 255);
if ($validator->fails()) {
    fail_reject($uuid, 'A rejection reason is required.');
}
$reason = $validator->validated()['reason'];

$tenant = TenantContext::current();
$userId = (int) SessionManager::userId();

$expense = Database::scoped(
    "SELECT id, status, requested_by FROM expenses WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($expense === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}
if ($expense['status'] !== 'pending_approval') {
    fail_reject($uuid, 'This expense is not awaiting approval.');
}
if ((int) $expense['requested_by'] === $userId) {
    fail_reject($uuid, 'You cannot reject an expense you requested.');
}

$stmt = Database::scoped(
    "UPDATE expenses SET status = 'rejected', rejected_by = :by, rejected_at = NOW(), rejection_reason = :reason
     WHERE uuid = :uuid AND status = 'pending_approval' AND {tenant_scope}",
    ['by' => $userId, 'reason' => $reason, 'uuid' => $uuid]
);
if ($stmt->rowCount() === 0) {
    fail_reject($uuid, 'This expense was already actioned.');
}

AuditLogger::log('expense.rejected', 'expense', (int) $expense['id'], ['reason' => $reason]);
flash_set('expenses_success', 'Expense rejected.');
redirect_to('/expenses/view?uuid=' . urlencode($uuid));
