<?php

declare(strict_types=1);

/**
 * POST /savings/deposit
 *
 * Deposits post instantly (per the configured workflow — the cashier is
 * trusted to record cash received). Protected by both the one-time CSRF token
 * AND an idempotency key: a deposit is exactly the kind of action where an
 * accidental double-submit (or a retried request after a timeout) must not
 * double-credit the account, so a replayed idempotency_key short-circuits
 * before any money moves.
 *
 * IDEMPOTENCY IS CLAIMED INSIDE THE SAME TRANSACTION AS THE MONEY.
 * Previously the key was inserted (and committed) before postTransaction ran.
 * If the posting then failed, the key survived — so a retry of the same request
 * saw a duplicate key and reported "This deposit was already recorded" even
 * though no money had moved. The cashier would believe the deposit was banked
 * and the member would be short. Claiming the key in the same transaction means
 * a rollback discards the key with the money: a genuine retry is allowed to
 * re-attempt, while a true double-submit is still refused exactly once.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\DormantAccountException;
use App\Core\IdempotencyGuard;
use App\Core\Money;
use App\Core\SavingsService;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('savings.deposit');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$accountUuid = $_POST['account_uuid'] ?? '';

function fail_deposit(string $accountUuid, string $message): never
{
    flash_set('savings_error', $message);
    redirect_to('/savings/view?uuid=' . urlencode($accountUuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'savings.deposit');
} catch (\RuntimeException $e) {
    fail_deposit($accountUuid, $e->getMessage());
}

if (!Uuid::isValid($accountUuid)) {
    redirect_to('/savings/accounts');
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_deposit($accountUuid, 'Invalid request. Please try again.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

// Parse the amount via Money (never float) — rejects malformed input.
try {
    $amount = Money::fromDecimalString((string) ($_POST['amount'] ?? ''), $currency, $decimals);
} catch (\InvalidArgumentException) {
    fail_deposit($accountUuid, 'Enter a valid amount.');
}

if ($amount->minorUnits() <= 0) {
    fail_deposit($accountUuid, 'Amount must be greater than zero.');
}

$account = Database::scoped(
    "SELECT id, status FROM savings_accounts WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $accountUuid]
)->fetch();

if ($account === false) {
    fail_deposit($accountUuid, 'Savings account not found.');
}

if ($account['status'] === 'closed') {
    fail_deposit($accountUuid, 'This account is closed.');
}

if ($account['status'] === 'dormant') {
    fail_deposit($accountUuid, 'This account is dormant. A manager must reactivate it before you can record a deposit.');
}

$reference = trim((string) ($_POST['reference'] ?? '')) ?: null;

// The idempotency claim and the money movement share ONE transaction. If the
// posting fails, the rollback takes the key with it, so an honest retry can try
// again — while a genuine double-submit still finds the key committed and is
// refused. (SavingsService::postTransaction opens its own transaction; Database
// reference-counts, so this nests correctly and only the outer commit lands.)
$alreadyRecorded = false;

try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'savings.deposit')) {
        // This exact request already succeeded. Nothing to undo — just report it.
        Database::rollBack();
        $alreadyRecorded = true;
    } else {
        $result = SavingsService::postTransaction(
            $tenant->id(),
            (int) $account['id'],
            'deposit',
            $amount->minorUnits(),
            (int) SessionManager::userId(),
            $reference
        );

        IdempotencyGuard::storeResult($tenant->id(), $idempotencyKey, $result);

        Database::commit();
    }
} catch (DormantAccountException $e) {
    Database::rollBack();
    fail_deposit($accountUuid, $e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'savings.deposit']);
    fail_deposit($accountUuid, 'Deposit failed due to a server error. Please try again.');
}

if ($alreadyRecorded) {
    flash_set('savings_success', 'This deposit was already recorded.');
    redirect_to('/savings/view?uuid=' . urlencode($accountUuid));
}

AuditLogger::log('savings.deposit', 'savings_account', (int) $account['id'], [
    'amount_minor' => $amount->minorUnits(),
    'transaction_id' => $result['transaction_id'],
]);

flash_set('savings_success', 'Deposit of ' . $amount->format() . ' recorded. New balance: ' .
    Money::fromMinorUnits($result['balance_after_minor'], $currency, $decimals)->format() . '.');
redirect_to('/savings/view?uuid=' . urlencode($accountUuid));
