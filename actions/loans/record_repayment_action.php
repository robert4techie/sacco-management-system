<?php

declare(strict_types=1);

/**
 * POST /loans/record_repayment
 *
 * Records a repayment against a specific installment (the cashier picks
 * which). The heavy lifting — validating against the installment's
 * remaining balance and the loan's outstanding, splitting interest-first,
 * optionally debiting savings, and updating schedule + loan state — is all
 * in RepaymentService::record, in one locked transaction.
 *
 * Guarded by an idempotency key so a double-submit can't post the payment
 * twice.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\IdempotencyGuard;
use App\Core\Money;
use App\Core\RepaymentService;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('repayments.record');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$loanUuid = $_POST['loan_uuid'] ?? '';

function fail_repayment(string $loanUuid, string $message): never
{
    flash_set('loans_error', $message);
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'loans.record_repayment');
} catch (\RuntimeException $e) {
    fail_repayment($loanUuid, $e->getMessage());
}

if (!Uuid::isValid($loanUuid)) {
    redirect_to('/loans/list');
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_repayment($loanUuid, 'Invalid request. Please try again.');
}

$scheduleId = filter_var($_POST['schedule_id'] ?? '', FILTER_VALIDATE_INT);
if ($scheduleId === false || $scheduleId <= 0) {
    fail_repayment($loanUuid, 'Choose a valid installment.');
}

$source = $_POST['source'] ?? '';
if (!in_array($source, ['savings', 'cash'], true)) {
    fail_repayment($loanUuid, 'Choose a valid payment source.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

try {
    $amount = Money::fromDecimalString((string) ($_POST['amount'] ?? ''), $currency, $decimals);
} catch (\InvalidArgumentException) {
    fail_repayment($loanUuid, 'Enter a valid repayment amount.');
}

if ($amount->minorUnits() <= 0) {
    fail_repayment($loanUuid, 'Repayment amount must be greater than zero.');
}

// Resolve the loan (tenant-scoped) to get its id.
$loan = Database::scoped(
    "SELECT l.id, l.loan_no, l.member_id, m.phone, m.email, m.first_name
     FROM loans l JOIN members m ON m.id = l.member_id
     WHERE l.uuid = :uuid AND l.{tenant_scope}",
    ['uuid' => $loanUuid]
)->fetch();

if ($loan === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

$repaymentUuid = Uuid::v4();

// The idempotency key is claimed INSIDE the transaction that posts the payment.
// Committing it first meant a failed repayment (overpayment, dormant savings
// account, wrong installment) burned the key: the cashier corrected the amount,
// resubmitted, and was told "This repayment was already recorded" — while no
// payment existed. Key and payment now live or die together, so a corrected
// retry posts for real and a genuine double-submit is still refused once.
// beginTransaction is depth-counted, so RepaymentService's own transaction
// nests safely inside this one.
try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'loans.record_repayment')) {
        Database::rollBack();
        flash_set('loans_error', 'This repayment has already been submitted.');
        redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
    }

    $result = RepaymentService::record(
        $tenant->id(),
        (int) $loan['id'],
        $scheduleId,
        $amount->minorUnits(),
        $source,
        (int) SessionManager::userId(),
        null,
        $repaymentUuid
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    // Domain errors (overpayment, wrong installment, overdraw, etc.) are safe to
    // show — and the key is released, so correcting and retrying actually works.
    fail_repayment($loanUuid, $e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'loans.record_repayment']);
    fail_repayment($loanUuid, 'Repayment failed due to a server error. Please try again.');
}

AuditLogger::log('loan.repayment_recorded', 'loan', (int) $loan['id'], [
    'repayment_id' => $result['repayment_id'],
    'amount_minor' => $amount->minorUnits(),
    'interest_minor' => $result['interest_component_minor'],
    'principal_minor' => $result['principal_component_minor'],
    'source' => $source,
    'loan_status' => $result['loan_status'],
]);

$outstanding = Money::fromMinorUnits($result['loan_outstanding_minor'], $currency, $decimals);

// Notify the member their payment landed (SMS/email, best-effort).
\App\Core\MemberNotifier::repaymentReceived(
    $tenant,
    ['id' => (int) $loan['member_id'], 'phone' => $loan['phone'] ?? '', 'email' => $loan['email'] ?? '', 'first_name' => $loan['first_name']],
    (string) $loan['loan_no'],
    $amount->format(),
    $outstanding->format()
);

$paidMsg = 'Repayment of ' . $amount->format() . ' recorded ('
    . Money::fromMinorUnits($result['interest_component_minor'], $currency, $decimals)->format() . ' interest, '
    . Money::fromMinorUnits($result['principal_component_minor'], $currency, $decimals)->format() . ' principal). ';
$paidMsg .= $result['loan_status'] === 'closed'
    ? 'The loan is now fully paid and closed.'
    : 'Outstanding balance: ' . $outstanding->format() . '.';

flash_set('loans_success', $paidMsg);
redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
