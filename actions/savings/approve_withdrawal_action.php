<?php

declare(strict_types=1);

/**
 * POST /savings/approve_withdrawal
 *
 * A manager approves a pending withdrawal. This is the ONLY point where an
 * over-threshold / overdrawing withdrawal actually moves money. Enforced,
 * server-side:
 *
 *   1. The approver holds savings.withdraw.approve.
 *   2. The approver is NOT the cashier who requested it (maker != checker,
 *      the same segregation-of-duties rule used for member approval).
 *   3. The whole thing runs in one transaction: the pending row is flipped
 *      to 'approved' with a conditional UPDATE (still 'pending'), and the
 *      savings_transactions row is posted, together — so a double-click or
 *      two managers acting at once can't pay out twice. $allowOverdraw is
 *      passed to postTransaction() because a manager has now consciously
 *      authorized a balance that may go negative.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\SavingsService;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('savings.withdraw.approve');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'savings.approve_withdrawal');
} catch (\RuntimeException $e) {
    flash_set('savings_error', $e->getMessage());
    redirect_to('/savings/pending_withdrawals');
}

$pendingUuid = $_POST['uuid'] ?? '';
if (!Uuid::isValid($pendingUuid)) {
    redirect_to('/savings/pending_withdrawals');
}

$tenant = TenantContext::current();
$approverId = (int) SessionManager::userId();

try {
    Database::beginTransaction();

    // Lock the pending row so a concurrent approve/reject can't race us.
    $pending = Database::raw(
        "SELECT pw.id, pw.account_id, pw.amount_minor, pw.requested_by, pw.status, pw.note,
                sa.uuid AS account_uuid
         FROM pending_withdrawals pw
         JOIN savings_accounts sa ON sa.id = pw.account_id
         WHERE pw.uuid = :uuid AND pw.tenant_id = :tenant_id
         FOR UPDATE",
        ['uuid' => $pendingUuid, 'tenant_id' => $tenant->id()]
    )->fetch();

    if ($pending === false) {
        Database::rollBack();
        flash_set('savings_error', 'Withdrawal request not found.');
        redirect_to('/savings/pending_withdrawals');
    }

    if ($pending['status'] !== 'pending') {
        Database::rollBack();
        flash_set('savings_error', 'This withdrawal was already actioned.');
        redirect_to('/savings/pending_withdrawals');
    }

    // Maker != checker.
    if ((int) $pending['requested_by'] === $approverId) {
        Database::rollBack();
        AuditLogger::log('savings.withdrawal_approve_denied_self', 'pending_withdrawal', (int) $pending['id'], ['reason' => 'maker_equals_checker']);
        flash_set('savings_error', 'You cannot approve a withdrawal you requested yourself. A different manager must approve.');
        redirect_to('/savings/pending_withdrawals');
    }

    // Post the money movement. allowOverdraw = true: the manager is
    // consciously authorizing this, which is the whole point of the
    // approval step for an overdrawing withdrawal.
    $result = SavingsService::postTransaction(
        $tenant->id(),
        (int) $pending['account_id'],
        'withdrawal',
        (int) $pending['amount_minor'],
        $approverId,
        $pending['note'],
        true
    );

    // Flip the pending row to approved, conditional on it still being
    // pending, and link it to the transaction we just posted.
    $updated = Database::raw(
        "UPDATE pending_withdrawals
         SET status = 'approved', decided_by = :approver, decided_at = NOW(), resulting_txn_id = :txn_id
         WHERE id = :id AND status = 'pending' AND tenant_id = :tenant_id",
        ['approver' => $approverId, 'txn_id' => $result['transaction_id'], 'id' => $pending['id'], 'tenant_id' => $tenant->id()]
    );

    if ($updated->rowCount() === 0) {
        // Lost a race after all — undo everything.
        Database::rollBack();
        flash_set('savings_error', 'This withdrawal was already actioned.');
        redirect_to('/savings/pending_withdrawals');
    }

    Database::commit();
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'savings.approve_withdrawal']);
    flash_set('savings_error', 'Approval failed due to a server error. Please try again.');
    redirect_to('/savings/pending_withdrawals');
}

AuditLogger::log('savings.withdrawal_approved', 'pending_withdrawal', (int) $pending['id'], [
    'amount_minor' => (int) $pending['amount_minor'],
    'transaction_id' => $result['transaction_id'],
]);

flash_set('savings_success', 'Withdrawal approved and paid out.');
redirect_to('/savings/pending_withdrawals');
