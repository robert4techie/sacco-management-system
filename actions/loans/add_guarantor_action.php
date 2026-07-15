<?php

declare(strict_types=1);

/**
 * POST /loans/add_guarantor
 *
 * Attaches a guarantor (another member) to a loan that's still pending or
 * approved. Guarantors are seeded as 'accepted' here — in this SACCO's
 * process, staff record a guarantor who has already agreed in person, so
 * there's no separate member-facing acceptance step. A guarantor cannot be
 * the borrower themselves.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Money;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();
require_permission('loans.guarantors.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$loanUuid = $_POST['loan_uuid'] ?? '';

function fail_guarantor(string $loanUuid, string $message): never
{
    flash_set('loans_error', $message);
    redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'loans.add_guarantor');
} catch (\RuntimeException $e) {
    fail_guarantor($loanUuid, $e->getMessage());
}

if (!Uuid::isValid($loanUuid)) {
    redirect_to('/loans/list');
}

$validator = new Validator($_POST);
$validator->required('guarantor_member_no')->maxLength('guarantor_member_no', 30);
$validator->required('guaranteed_amount');
if ($validator->fails()) {
    fail_guarantor($loanUuid, 'Enter a guarantor member number and amount.');
}

$data = $validator->validated();
$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

try {
    $amount = Money::fromDecimalString((string) $data['guaranteed_amount'], $currency, $decimals);
} catch (\InvalidArgumentException) {
    fail_guarantor($loanUuid, 'Enter a valid guaranteed amount.');
}

if ($amount->minorUnits() <= 0) {
    fail_guarantor($loanUuid, 'Guaranteed amount must be greater than zero.');
}

$loan = Database::scoped(
    "SELECT id, member_id, status FROM loans WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $loanUuid]
)->fetch();

if ($loan === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

if (!in_array($loan['status'], ['pending', 'approved'], true)) {
    fail_guarantor($loanUuid, 'Guarantors can only be added while a loan is pending or approved.');
}

$guarantor = Database::scoped(
    "SELECT id, status FROM members WHERE member_no = :no AND {tenant_scope}",
    ['no' => $data['guarantor_member_no']]
)->fetch();

if ($guarantor === false) {
    fail_guarantor($loanUuid, 'No member found with that guarantor number.');
}

if ($guarantor['status'] !== 'active') {
    fail_guarantor($loanUuid, 'The guarantor must be an active member.');
}

if ((int) $guarantor['id'] === (int) $loan['member_id']) {
    fail_guarantor($loanUuid, 'A member cannot guarantee their own loan.');
}

// Prevent attaching the same guarantor twice to one loan.
$existing = Database::scoped(
    "SELECT id FROM loan_guarantors WHERE loan_id = :loan_id AND guarantor_member_id = :gid AND {tenant_scope}",
    ['loan_id' => $loan['id'], 'gid' => $guarantor['id']]
)->fetch();

if ($existing !== false) {
    fail_guarantor($loanUuid, 'That member is already a guarantor on this loan.');
}

Database::raw(
    "INSERT INTO loan_guarantors (tenant_id, loan_id, guarantor_member_id, guaranteed_amount_minor, status)
     VALUES (:tenant_id, :loan_id, :gid, :amount, 'accepted')",
    [
        'tenant_id' => $tenant->id(),
        'loan_id' => $loan['id'],
        'gid' => $guarantor['id'],
        'amount' => $amount->minorUnits(),
    ]
);

AuditLogger::log('loan.guarantor_added', 'loan', (int) $loan['id'], [
    'guarantor_member_id' => (int) $guarantor['id'],
    'guaranteed_amount_minor' => $amount->minorUnits(),
]);

flash_set('loans_success', 'Guarantor added.');
redirect_to('/loans/view?uuid=' . urlencode($loanUuid));
