<?php

declare(strict_types=1);

/**
 * POST /loans/reject
 *
 * Manager rejects a pending loan. Same guards as approval (permission,
 * maker != checker, still-pending conditional UPDATE), plus a required
 * reason recorded on the loan and in the audit trail. No notification email
 * — the configured recipients are for the positive lifecycle stages
 * (application, approval, disbursement); a rejection is handled internally.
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
require_permission('loans.approve');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$loanUuid = $_POST['uuid'] ?? '';

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'loans.reject');
} catch (\RuntimeException $e) {
    flash_set('loans_error', $e->getMessage());
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

if (!Uuid::isValid($loanUuid)) {
    redirect_to('/loans/list');
}

$validator = new Validator($_POST);
$validator->required('reason')->maxLength('reason', 255);
if ($validator->fails()) {
    flash_set('loans_error', 'A rejection reason is required.');
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

$tenant = TenantContext::current();
$approverId = (int) SessionManager::userId();
$reason = $validator->validated()['reason'];

$loan = Database::scoped(
    "SELECT id, created_by, status FROM loans WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $loanUuid]
)->fetch();

if ($loan === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

if ($loan['status'] !== 'pending') {
    flash_set('loans_error', 'This loan is not awaiting approval.');
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

if ((int) $loan['created_by'] === $approverId) {
    AuditLogger::log('loan.reject_denied_self', 'loan', (int) $loan['id'], ['reason' => 'maker_equals_checker']);
    flash_set('loans_error', 'You cannot reject a loan you captured yourself. A different manager must review.');
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

$stmt = Database::scoped(
    "UPDATE loans SET status = 'rejected', rejected_by = :approver, rejected_at = NOW(), rejection_reason = :reason
     WHERE uuid = :uuid AND status = 'pending' AND {tenant_scope}",
    ['approver' => $approverId, 'reason' => $reason, 'uuid' => $loanUuid]
);

if ($stmt->rowCount() === 0) {
    flash_set('loans_error', 'This loan was already actioned by someone else.');
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

AuditLogger::log('loan.rejected', 'loan', (int) $loan['id'], ['reason' => $reason]);

flash_set('loans_success', 'Loan application rejected.');
redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
