<?php

declare(strict_types=1);

/**
 * POST /portal/loan_apply — a member submits a loan application from the
 * portal. Creates a 'pending' loan tied to THIS member (from the portal
 * session — never a member id from the request), with request_channel =
 * member_portal and no staff maker. It then enters the normal staff approval
 * queue. Amount/term are validated against the chosen active product.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\SequenceGenerator;
use App\Core\TenantContext;
use App\Core\Uuid;

require_member_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_portal_loan(string $message): never
{
    $scalars = array_filter($_POST, 'is_scalar');
    unset($scalars['_csrf_token']);
    flash_set('old_input', $scalars);
    flash_set('portal_loan_error', $message);
    redirect_to('/portal/loan_apply');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'portal.loan_apply');
} catch (\RuntimeException $e) {
    fail_portal_loan($e->getMessage());
}

$tenant = TenantContext::current();
$member = load_current_member();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

// Only active members may apply.
if (($member['status'] ?? '') !== 'active') {
    fail_portal_loan('Your membership must be active to apply for a loan.');
}

$productId = (int) ($_POST['product_id'] ?? 0);
$termMonths = (int) ($_POST['term_months'] ?? 0);
$purpose = trim((string) ($_POST['purpose'] ?? ''));

if ($productId <= 0) {
    fail_portal_loan('Please choose a loan product.');
}
if ($termMonths <= 0) {
    fail_portal_loan('Enter a valid term in months.');
}
if (mb_strlen($purpose) > 255) {
    fail_portal_loan('Purpose is too long.');
}

try {
    $amount = Money::fromDecimalString((string) ($_POST['amount'] ?? ''), $currency, $decimals);
} catch (\Throwable $e) {
    fail_portal_loan('Enter a valid amount.');
}
if ($amount->minorUnits() <= 0) {
    fail_portal_loan('Enter an amount greater than zero.');
}

$product = Database::scoped(
    "SELECT id, interest_rate_bps, max_amount_minor, max_term_months
     FROM loan_products WHERE id = :id AND status = 'active' AND {tenant_scope}",
    ['id' => $productId]
)->fetch();
if ($product === false) {
    fail_portal_loan('That loan product is not available.');
}
if ($amount->minorUnits() > (int) $product['max_amount_minor']) {
    fail_portal_loan('Amount exceeds this product\'s maximum of '
        . Money::fromMinorUnits((int) $product['max_amount_minor'], $currency, $decimals)->format() . '.');
}
if ($termMonths > (int) $product['max_term_months']) {
    fail_portal_loan('Term exceeds this product\'s maximum of ' . (int) $product['max_term_months'] . ' months.');
}

// Prevent a member stacking duplicate pending applications.
$existingPending = Database::scoped(
    "SELECT id FROM loans WHERE member_id = :mid AND status = 'pending' AND {tenant_scope} LIMIT 1",
    ['mid' => (int) $member['id']]
)->fetch();
if ($existingPending !== false) {
    fail_portal_loan('You already have a loan application awaiting review.');
}

$loanNo = SequenceGenerator::next($tenant->id(), 'loan_no', 'LN-' . strtoupper($tenant->slug()));
$loanUuid = Uuid::v4();

try {
    Database::raw(
        "INSERT INTO loans
            (tenant_id, member_id, product_id, created_by, uuid, loan_no, principal_minor, term_months,
             interest_rate_bps, status, request_channel, purpose, applied_at)
         VALUES
            (:tid, :mid, :pid, NULL, :uuid, :loan_no, :principal, :term,
             :rate, 'pending', 'member_portal', :purpose, NOW())",
        [
            'tid' => $tenant->id(),
            'mid' => (int) $member['id'],
            'pid' => $productId,
            'uuid' => $loanUuid,
            'loan_no' => $loanNo,
            'principal' => $amount->minorUnits(),
            'term' => $termMonths,
            'rate' => (int) $product['interest_rate_bps'],
            'purpose' => $purpose !== '' ? $purpose : null,
        ]
    );
} catch (\Throwable $e) {
    \App\Core\Logger::exception($e, ['context' => 'portal.loan_apply']);
    fail_portal_loan('We could not submit your application due to a server error. Please try again.');
}

\App\Core\AuditLogger::log('loan.applied_via_portal', 'loan', null, ['loan_no' => $loanNo, 'member_id' => (int) $member['id']]);

flash_set('portal_flash', 'Your loan application (' . $loanNo . ') has been submitted for review.');
redirect_to('/portal/loans');
