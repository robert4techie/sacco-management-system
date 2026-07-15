<?php

declare(strict_types=1);

/**
 * POST /loans/apply
 *
 * Captures a loan application as 'pending' (the maker step) and fires the
 * "application" notification email to the tenant's configured recipients.
 *
 * The email is sent AFTER the loan row is committed and is failure-isolated
 * inside LoanNotifier — a mail problem is logged but never rolls back or
 * fails the application, per the requirement that the loan is the source of
 * truth and a missed notification shouldn't undo real work.
 *
 * The interest rate is copied from the product onto the loan at this point,
 * so a later change to the product's rate never retroactively alters a loan
 * that's already in flight.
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
use App\Core\Money;
use App\Core\SequenceGenerator;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();
require_permission('loans.create');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_apply(string $message, array $errors = []): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', array_merge(['general' => $message], $errors));
    redirect_to('/loans/apply');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'loans.apply');
} catch (\RuntimeException $e) {
    fail_apply($e->getMessage());
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_apply('Invalid request. Please try again.');
}

$validator = new Validator($_POST);
$validator->required('member_no')->maxLength('member_no', 30);
$validator->required('product_id')->numeric('product_id');
$validator->required('amount');
$validator->required('term_months')->numeric('term_months');
$validator->optional('purpose')->maxLength('purpose', 255);

if ($validator->fails()) {
    fail_apply('Please correct the errors below.', $validator->errors());
}

$data = $validator->validated();
$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

try {
    $amount = Money::fromDecimalString((string) $data['amount'], $currency, $decimals);
} catch (\InvalidArgumentException) {
    fail_apply('Enter a valid loan amount.', ['amount' => 'Invalid amount.']);
}

$termMonths = (int) $data['term_months'];
if ($amount->minorUnits() <= 0) {
    fail_apply('Loan amount must be greater than zero.', ['amount' => 'Must be positive.']);
}
if ($termMonths <= 0) {
    fail_apply('Term must be at least one month.', ['term_months' => 'Must be positive.']);
}

$product = Database::scoped(
    "SELECT id, interest_rate_bps, max_amount_minor, max_term_months
     FROM loan_products WHERE id = :id AND status = 'active' AND {tenant_scope}",
    ['id' => (int) $data['product_id']]
)->fetch();

if ($product === false) {
    fail_apply('The selected loan product is not available.');
}

if ($amount->minorUnits() > (int) $product['max_amount_minor']) {
    fail_apply('Amount exceeds this product\'s maximum.', ['amount' => 'Above the product maximum.']);
}
if ($termMonths > (int) $product['max_term_months']) {
    fail_apply('Term exceeds this product\'s maximum.', ['term_months' => 'Above the product maximum.']);
}

$member = Database::scoped(
    "SELECT id, first_name, last_name, member_no, status FROM members WHERE member_no = :no AND {tenant_scope}",
    ['no' => $data['member_no']]
)->fetch();

if ($member === false) {
    fail_apply('No member found with that number.', ['member_no' => 'Unknown member number.']);
}
if ($member['status'] !== 'active') {
    fail_apply('Loans can only be issued to an active member.', ['member_no' => 'Member is not active.']);
}

$loanUuid = Uuid::v4();
$loanNo = SequenceGenerator::next($tenant->id(), 'loan_no', 'LN-' . strtoupper($tenant->slug()));
$loanId = 0;

try {
    Database::beginTransaction();

    // The idempotency key is claimed INSIDE the transaction that writes the loan.
    // Claiming it first and committing separately meant that if the INSERT then
    // failed, the key survived the failure — and the retry was told "already
    // submitted" when no loan had ever been created. Key and loan now live or die
    // together.
    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'loans.apply')) {
        Database::rollBack();
        flash_set('loans_success', 'This application was already submitted.');
        redirect_to('/loans/list');
    }

    Database::raw(
        'INSERT INTO loans
            (tenant_id, member_id, product_id, created_by, uuid, loan_no, principal_minor, term_months,
             interest_rate_bps, status, purpose)
         VALUES
            (:tenant_id, :member_id, :product_id, :created_by, :uuid, :loan_no, :principal, :term,
             :rate, :status, :purpose)',
        [
            'tenant_id' => $tenant->id(),
            'member_id' => $member['id'],
            'product_id' => $product['id'],
            'created_by' => SessionManager::userId(),
            'uuid' => $loanUuid,
            'loan_no' => $loanNo,
            'principal' => $amount->minorUnits(),
            'term' => $termMonths,
            'rate' => (int) $product['interest_rate_bps'],
            'status' => 'pending',
            'purpose' => $data['purpose'] ?? null,
        ]
    );

    $loanId = (int) Database::connection()->lastInsertId();
    Database::commit();
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'loans.apply']);
    fail_apply('Application failed due to a server error. Please try again.');
}

AuditLogger::log('loan.applied', 'loan', $loanId, [
    'loan_no' => $loanNo,
    'principal_minor' => $amount->minorUnits(),
]);

// Notification email — AFTER commit, failure-isolated.
LoanNotifier::notify($tenant, 'application', [
    'loan_no' => $loanNo,
    'member_name' => $member['first_name'] . ' ' . $member['last_name'],
    'member_no' => $member['member_no'],
    'amount_formatted' => $amount->format(),
    'term_months' => $termMonths,
    'actor_name' => load_actor_name(),
]);

flash_set('loans_success', "Loan application {$loanNo} submitted for approval.");
redirect_to('/loans/view?uuid=' . $loanUuid);

/**
 * Small helper: the display name of the acting user, for the notification
 * body. Kept local since only the loan actions need it.
 */
function load_actor_name(): string
{
    $tenant = TenantContext::current();
    $row = Database::raw(
        'SELECT full_name FROM users WHERE id = :id AND tenant_id = :tenant_id',
        ['id' => SessionManager::userId(), 'tenant_id' => $tenant->id()]
    )->fetch();
    return $row === false ? 'A staff member' : $row['full_name'];
}
