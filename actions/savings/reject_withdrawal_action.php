<?php

declare(strict_types=1);

/**
 * POST /savings/reject_withdrawal
 *
 * A manager rejects a pending withdrawal. No money moves (none ever did —
 * the pending row was never a real transaction). Same guards as approval:
 * permission, maker != checker, and a conditional UPDATE so a concurrent
 * decision can't double-action. A reason is required and recorded.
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
require_permission('savings.withdraw.approve');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'savings.reject_withdrawal');
} catch (\RuntimeException $e) {
    flash_set('savings_error', $e->getMessage());
    redirect_to('/savings/pending_withdrawals');
}

$pendingUuid = $_POST['uuid'] ?? '';
if (!Uuid::isValid($pendingUuid)) {
    redirect_to('/savings/pending_withdrawals');
}

$validator = new Validator($_POST);
$validator->required('decision_note')->maxLength('decision_note', 255);
if ($validator->fails()) {
    flash_set('savings_error', 'A rejection reason is required.');
    redirect_to('/savings/pending_withdrawals');
}

$tenant = TenantContext::current();
$approverId = (int) SessionManager::userId();
$decisionNote = $validator->validated()['decision_note'];

$pending = Database::scoped(
    'SELECT id, requested_by, status FROM pending_withdrawals WHERE uuid = :uuid AND {tenant_scope}',
    ['uuid' => $pendingUuid]
)->fetch();

if ($pending === false) {
    flash_set('savings_error', 'Withdrawal request not found.');
    redirect_to('/savings/pending_withdrawals');
}

if ($pending['status'] !== 'pending') {
    flash_set('savings_error', 'This withdrawal was already actioned.');
    redirect_to('/savings/pending_withdrawals');
}

if ((int) $pending['requested_by'] === $approverId) {
    AuditLogger::log('savings.withdrawal_reject_denied_self', 'pending_withdrawal', (int) $pending['id'], ['reason' => 'maker_equals_checker']);
    flash_set('savings_error', 'You cannot reject a withdrawal you requested yourself. A different manager must review.');
    redirect_to('/savings/pending_withdrawals');
}

$stmt = Database::scoped(
    "UPDATE pending_withdrawals
     SET status = 'rejected', decided_by = :approver, decided_at = NOW(), decision_note = :note
     WHERE uuid = :uuid AND status = 'pending' AND {tenant_scope}",
    ['approver' => $approverId, 'note' => $decisionNote, 'uuid' => $pendingUuid]
);

if ($stmt->rowCount() === 0) {
    flash_set('savings_error', 'This withdrawal was already actioned.');
    redirect_to('/savings/pending_withdrawals');
}

AuditLogger::log('savings.withdrawal_rejected', 'pending_withdrawal', (int) $pending['id'], ['reason' => $decisionNote]);

flash_set('savings_success', 'Withdrawal request rejected.');
redirect_to('/savings/pending_withdrawals');
