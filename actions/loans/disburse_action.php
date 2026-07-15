<?php

declare(strict_types=1);

/**
 * POST /loans/disburse
 *
 * Releases an approved loan: credits the principal into the member's
 * savings account, generates the repayment schedule, and marks the loan
 * disbursed — all inside one transaction via LoanService::disburse, so a
 * partial disbursement is impossible.
 *
 * Enforced server-side (not just in the UI):
 *   - the actor holds loans.disburse;
 *   - the loan is currently 'approved' (a conditional guard prevents
 *     disbursing a pending, rejected, or already-disbursed loan, and blocks
 *     a double-submit racing a second disbursement);
 *   - if the product requires guarantors, at least one 'accepted' guarantor
 *     exists — checked here, since this is the policy gate the whole
 *     "attach guarantors before disbursement" requirement hinges on.
 *
 * Fires the "disbursement" notification email after commit, failure-isolated.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\IdempotencyGuard;
use App\Core\LoanNotifier;
use App\Core\LoanService;
use App\Core\Money;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('loans.disburse');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$loanUuid = $_POST['uuid'] ?? '';

function fail_disburse(string $loanUuid, string $message): never
{
    flash_set('loans_error', $message);
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'loans.disburse');
} catch (\RuntimeException $e) {
    fail_disburse($loanUuid, $e->getMessage());
}

if (!Uuid::isValid($loanUuid)) {
    redirect_to('/loans/list');
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_disburse($loanUuid, 'Invalid request. Please try again.');
}

$tenant = TenantContext::current();
$actorId = (int) SessionManager::userId();

$loan = Database::scoped(
    "SELECT l.id, l.status, l.member_id, l.loan_no, l.principal_minor, l.term_months, l.interest_rate_bps,
            lp.interest_method, lp.requires_guarantors,
            m.first_name, m.last_name, m.member_no, m.phone, m.email, m.status AS member_status
     FROM loans l
     JOIN loan_products lp ON lp.id = l.product_id
     JOIN members m ON m.id = l.member_id
     WHERE l.uuid = :uuid AND l.{tenant_scope}",
    ['uuid' => $loanUuid]
)->fetch();

if ($loan === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

if ($loan['status'] !== 'approved') {
    fail_disburse($loanUuid, 'Only an approved loan can be disbursed.');
}

// Re-verify the borrower is still active AT DRAWDOWN.
//
// The application checked this, but that check is stale by the time anyone
// clicks disburse: a member can be suspended or closed between applying and
// receiving the money. Disbursement is the irreversible money-out event, so
// eligibility is re-confirmed here rather than assumed — the same "conditions
// precedent at drawdown" rule any real lender applies.
//
// Note the deliberate asymmetry: this gate is on money going OUT to the member.
// Repayments coming IN are never blocked by status — a suspended borrower still
// owes the SACCO, and refusing their payment would be an own-goal.
if ($loan['member_status'] !== 'active') {
    fail_disburse(
        $loanUuid,
        'This loan cannot be disbursed: the member is ' . $loan['member_status'] . ', not active. '
        . 'Reactivate the member first, or reject the loan.'
    );
}

// Guarantor policy gate.
if ((int) $loan['requires_guarantors'] === 1) {
    $accepted = Database::scoped(
        "SELECT COUNT(*) AS c FROM loan_guarantors
         WHERE loan_id = :loan_id AND status = 'accepted' AND {tenant_scope}",
        ['loan_id' => $loan['id']]
    )->fetch();

    if ((int) $accepted['c'] === 0) {
        fail_disburse($loanUuid, 'This loan requires at least one accepted guarantor before disbursement.');
    }
}

// The idempotency key is claimed INSIDE the transaction that moves the money.
//
// This was the single most dangerous bug in the module. The key used to be
// committed BEFORE LoanService::disburse ran. So when a disbursement failed for
// an ordinary reason — the member has no active savings account, say — the key
// survived the failure, and the retry hit the guard and reported
// "This loan was already disbursed" as a SUCCESS message, while the loan sat at
// 'approved' with no schedule and not one shilling moved. Nothing looked wrong,
// so the loan was quietly never disbursed and the member never got their money.
//
// Key and disbursement now share one transaction: a rollback discards both, so an
// honest retry genuinely disburses, while a true double-submit is still refused.
// Database::beginTransaction is depth-counted, so LoanService opening its own
// transaction inside this one is safe — only the outermost commit lands.
try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'loans.disburse')) {
        Database::rollBack();
        flash_set('loans_error', 'This disbursement has already been submitted.');
        redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
    }

    LoanService::disburse(
        $tenant->id(),
        (int) $loan['id'],
        (int) $loan['member_id'],
        (int) $loan['principal_minor'],
        (int) $loan['term_months'],
        (int) $loan['interest_rate_bps'],
        $loan['interest_method'],
        $actorId
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    // e.g. member has no active savings account — safe to show, and the key is
    // now released so fixing the cause and retrying actually works.
    fail_disburse($loanUuid, $e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'loans.disburse']);
    fail_disburse($loanUuid, 'Disbursement failed due to a server error. Please try again.');
}

AuditLogger::log('loan.disbursed', 'loan', (int) $loan['id'], [
    'principal_minor' => (int) $loan['principal_minor'],
]);

$actor = Database::raw('SELECT full_name FROM users WHERE id = :id', ['id' => $actorId])->fetch();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

LoanNotifier::notify($tenant, 'disbursement', [
    'loan_no' => $loan['loan_no'],
    'member_name' => $loan['first_name'] . ' ' . $loan['last_name'],
    'member_no' => $loan['member_no'],
    'amount_formatted' => Money::fromMinorUnits((int) $loan['principal_minor'], $currency, $decimals)->format(),
    'term_months' => (int) $loan['term_months'],
    'actor_name' => $actor === false ? 'A manager' : $actor['full_name'],
]);

// Notify the member directly (SMS/email) that their funds were released.
\App\Core\MemberNotifier::loanDisbursed(
    $tenant,
    ['id' => (int) $loan['member_id'], 'phone' => $loan['phone'] ?? '', 'email' => $loan['email'] ?? '', 'first_name' => $loan['first_name']],
    (string) $loan['loan_no'],
    Money::fromMinorUnits((int) $loan['principal_minor'], $currency, $decimals)->format()
);

flash_set('loans_success', 'Loan disbursed. The principal has been credited to the member\'s savings and the repayment schedule generated.');
redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
