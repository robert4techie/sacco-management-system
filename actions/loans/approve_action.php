<?php

declare(strict_types=1);

/**
 * POST /loans/approve
 *
 * Manager approves a pending loan (the checker step). Enforced server-side:
 * the approver holds loans.approve, is not the person who captured the
 * application (maker != checker), and the loan is still pending (conditional
 * UPDATE guards against a double/racing decision). Fires the "approval"
 * notification email after commit, failure-isolated.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\LoanNotifier;
use App\Core\Money;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('loans.approve');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$loanUuid = $_POST['uuid'] ?? '';

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'loans.approve');
} catch (\RuntimeException $e) {
    flash_set('loans_error', $e->getMessage());
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

if (!Uuid::isValid($loanUuid)) {
    redirect_to('/loans/list');
}

$tenant = TenantContext::current();
$approverId = (int) SessionManager::userId();

$loan = Database::scoped(
    "SELECT l.id, l.created_by, l.status, l.loan_no, l.principal_minor, l.term_months,
            m.first_name, m.last_name, m.member_no, m.status AS member_status
     FROM loans l JOIN members m ON m.id = l.member_id
     WHERE l.uuid = :uuid AND l.{tenant_scope}",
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

// The borrower must STILL be eligible at the credit decision.
//
// Status was checked when the application was captured, but a member can be
// suspended or closed while the loan sits in the queue. Approving a facility
// that could never lawfully be drawn just creates a phantom commitment on the
// books, so the decision is blocked rather than deferred to the disbursement
// gate. Reactivate the member, or reject the application.
if ($loan['member_status'] !== 'active') {
    flash_set(
        'loans_error',
        'This loan cannot be approved: the member is ' . $loan['member_status'] . ', not active. '
        . 'Reactivate the member first, or reject the application.'
    );
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

if ((int) $loan['created_by'] === $approverId) {
    AuditLogger::log('loan.approve_denied_self', 'loan', (int) $loan['id'], ['reason' => 'maker_equals_checker']);
    flash_set('loans_error', 'You cannot approve a loan you captured yourself. A different manager must approve.');
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

$stmt = Database::scoped(
    "UPDATE loans SET status = 'approved', approved_by = :approver, approved_at = NOW()
     WHERE uuid = :uuid AND status = 'pending' AND {tenant_scope}",
    ['approver' => $approverId, 'uuid' => $loanUuid]
);

if ($stmt->rowCount() === 0) {
    flash_set('loans_error', 'This loan was already actioned by someone else.');
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

AuditLogger::log('loan.approved', 'loan', (int) $loan['id']);

$actor = Database::raw('SELECT full_name FROM users WHERE id = :id', ['id' => $approverId])->fetch();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

LoanNotifier::notify($tenant, 'approval', [
    'loan_no' => $loan['loan_no'],
    'member_name' => $loan['first_name'] . ' ' . $loan['last_name'],
    'member_no' => $loan['member_no'],
    'amount_formatted' => Money::fromMinorUnits((int) $loan['principal_minor'], $currency, $decimals)->format(),
    'term_months' => (int) $loan['term_months'],
    'actor_name' => $actor === false ? 'A manager' : $actor['full_name'],
]);

flash_set('loans_success', 'Loan approved. It can now be disbursed once guarantor requirements are met.');
redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
