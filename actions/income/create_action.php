<?php

declare(strict_types=1);

/**
 * POST /income/create — record other income and post it to the ledger via
 * OperationsService (Dr Cash/Bank, Cr the income account for the category),
 * atomically. The category → income-account mapping is fixed and validated
 * server-side.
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
use App\Core\OperationsService;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('income.record');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_income(string $message): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', ['general' => $message]);
    redirect_to('/income/create');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'income.create');
} catch (\RuntimeException $e) {
    fail_income($e->getMessage());
}

// Income posts to the ledger IMMEDIATELY — there is no approval step to catch a
// duplicate. Without a key, a double-click (or a browser resubmit) recorded the
// same 100,000 fee TWICE: two income records, two journal entries, and the books
// then claimed the SACCO was holding cash it never received and had earned income
// it never earned. Proven live before this was added.
$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_income('Invalid request. Please reload the form and try again.');
}

// The category -> GL account mapping now lives in OperationsService, so that a
// reversal can look up where the original posting went. A reversal that credits the
// wrong account does not reverse anything — it just makes a second error.
$category = $_POST['category'] ?? '';
$validCategories = ['membership_fee', 'loan_processing_fee', 'fine', 'other'];
if (!in_array($category, $validCategories, true)) {
    fail_income('Choose a valid income category.');
}

$receivedInto = $_POST['received_into'] ?? '';
if (!in_array($receivedInto, ['cash', 'bank'], true)) {
    fail_income('Choose a valid destination.');
}

// A REAL date. The old check used strtotime(), which happily accepts 2026-02-31 —
// a day that does not exist — and rolled it forward, so the record blew up with a
// generic server error instead of a plain "enter a valid date". checkdate() is the
// right tool.
$receivedOn = FinancialPeriod::validDate($_POST['received_on'] ?? null);
if ($receivedOn === null) {
    fail_income('Enter a valid date.');
}

// And never in the future. Income dated 30 days out used to post straight to the
// ledger as a future-dated entry: money the SACCO has NOT received, already sitting
// in its accounts, quietly corrupting every "as at" report. You cannot receive money
// you have not received.
if ($receivedOn > date('Y-m-d')) {
    fail_income('Income cannot be dated in the future — the SACCO has not received it yet.');
}

$description = trim((string) ($_POST['description'] ?? '')) ?: null;

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

try {
    $amount = Money::fromDecimalString((string) ($_POST['amount'] ?? ''), $currency, $decimals);
} catch (\InvalidArgumentException) {
    fail_income('Enter a valid amount.');
}
if ($amount->minorUnits() <= 0) {
    fail_income('Amount must be greater than zero.');
}

// The key is claimed INSIDE the transaction that posts the money, so a failed
// attempt releases it and a corrected retry actually works — while a genuine
// double-submit is still refused. beginTransaction is depth-counted, so the service
// opening its own transaction inside this one is safe.
try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'income.create')) {
        Database::rollBack();
        flash_set('income_error', 'This income has already been recorded.');
        redirect_to('/income/list');
    }

    $result = OperationsService::recordIncome(
        $tenant->id(),
        $category,
        OperationsService::incomeAccountCodeFor($category),
        $amount->minorUnits(),
        $receivedInto,
        $receivedOn,
        $description,
        (int) SessionManager::userId()
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    fail_income($e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'income.create']);
    fail_income('Failed to record income due to a server error.');
}

AuditLogger::log('income.recorded', 'income', $result['income_id'], [
    'category' => $category, 'amount_minor' => $amount->minorUnits(),
]);

flash_set('income_success', 'Income recorded and posted to the ledger.');
redirect_to('/income/list');
