<?php

declare(strict_types=1);

/**
 * POST /expenses/create — request an operating expense (pending_approval).
 * The chosen GL account is validated to be a real expense account of this
 * tenant; nothing posts to the ledger until approval.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\FinancialPeriod;
use App\Core\IdempotencyGuard;
use App\Core\Money;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('expenses.request');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_expense(string $message): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', ['general' => $message]);
    redirect_to('/expenses/create');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'expenses.create');
} catch (\RuntimeException $e) {
    fail_expense($e->getMessage());
}

// Without a key, a double-submit files the same expense twice — and since a
// duplicate looks exactly like a real second expense, an approver has no way to
// tell them apart and may well pay both.
$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!\App\Core\Uuid::isValid($idempotencyKey)) {
    fail_expense('Invalid request. Please reload the form and try again.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

$accountCode = $_POST['gl_account_code'] ?? '';
$paidFrom = $_POST['paid_from'] ?? '';
$incurredOn = $_POST['incurred_on'] ?? '';
$description = trim((string) ($_POST['description'] ?? '')) ?: null;

if (!in_array($paidFrom, ['cash', 'bank'], true)) {
    fail_expense('Choose a valid funding source.');
}
// A real date ('2026-99-99' has the right shape but is not a date), and never in
// the future. The expense posts to the ledger on the date it was incurred, and the
// ledger refuses future-dated entries — so accepting one here would only create an
// expense that could never be approved.
$incurredOn = FinancialPeriod::validDate($incurredOn);
if ($incurredOn === null) {
    fail_expense('Enter a valid date.');
}
if ($incurredOn > date('Y-m-d')) {
    fail_expense('An expense cannot be dated in the future. You cannot have incurred it yet.');
}

// Amount → minor units.
try {
    $amount = Money::fromDecimalString((string) ($_POST['amount'] ?? ''), $currency, $decimals);
} catch (\InvalidArgumentException) {
    fail_expense('Enter a valid amount.');
}
if ($amount->minorUnits() <= 0) {
    fail_expense('Amount must be greater than zero.');
}

// The account must be an expense account belonging to this tenant.
$account = Database::scoped(
    "SELECT name FROM chart_of_accounts WHERE code = :code AND account_type = 'expense' AND status = 'active' AND {tenant_scope}",
    ['code' => $accountCode]
)->fetch();
if ($account === false) {
    fail_expense('Choose a valid expense account.');
}

$uuid = Uuid::v4();

if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'expenses.create')) {
    flash_set('expenses_error', 'This expense has already been submitted.');
    redirect_to('/expenses/list');
}

Database::insertScoped('expenses', [
    'uuid' => $uuid,
    'category' => $account['name'],
    'gl_account_code' => $accountCode,
    'amount_minor' => $amount->minorUnits(),
    'paid_from' => $paidFrom,
    'description' => $description,
    'status' => 'pending_approval',
    'requested_by' => (int) SessionManager::userId(),
    'incurred_on' => $incurredOn,
]);

AuditLogger::log('expense.requested', 'expense', null, [
    'uuid' => $uuid, 'amount_minor' => $amount->minorUnits(), 'account' => $accountCode,
]);

flash_set('expenses_success', 'Expense submitted for approval.');
redirect_to('/expenses/view?uuid=' . urlencode($uuid));
