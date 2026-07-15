<?php

declare(strict_types=1);

/**
 * POST /expenses/approve
 *
 * Approves a pending expense (checker step; must differ from the requester)
 * and posts it to the ledger via OperationsService — Dr expense account, Cr
 * cash/bank — marking it paid, all in one transaction. Idempotency-guarded so
 * a double-submit can't post it twice.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\IdempotencyGuard;
use App\Core\JournalService;
use App\Core\Money;
use App\Core\OperationsService;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('expenses.approve');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = $_POST['uuid'] ?? '';

function fail_approve(string $uuid, string $message): never
{
    flash_set('expenses_error', $message);
    redirect_to('/expenses/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'expenses.approve');
} catch (\RuntimeException $e) {
    fail_approve($uuid, $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/expenses/list');
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_approve($uuid, 'Invalid request. Please try again.');
}

$tenant = TenantContext::current();
$userId = (int) SessionManager::userId();

$expense = Database::scoped(
    "SELECT id, status, requested_by, gl_account_code, amount_minor, paid_from, category, incurred_on
     FROM expenses WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($expense === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}
if ($expense['status'] !== 'pending_approval') {
    fail_approve($uuid, 'This expense is not awaiting approval.');
}
if ((int) $expense['requested_by'] === $userId) {
    AuditLogger::log('expense.approve_denied_self', 'expense', (int) $expense['id']);
    fail_approve($uuid, 'You cannot approve an expense you requested.');
}
if (empty($expense['gl_account_code'])) {
    fail_approve($uuid, 'This expense has no ledger account set.');
}

// You cannot pay out money you are not holding.
//
// Approving an expense credits Cash or Bank. If the SACCO does not actually have
// the funds in that account, the posting would drive it NEGATIVE — a till holding
// minus 200,000 shillings, which is not a thing that can exist. In a SACCO the
// money in the till is largely members' savings, so overspending it is not a
// bookkeeping curiosity; it is spending money that belongs to members.
$fundingCode = $expense['paid_from'] === 'bank' ? '1020' : '1010';
$available = JournalService::accountBalanceByCode($tenant->id(), $fundingCode);
$amountMinor = (int) $expense['amount_minor'];

if ($available < $amountMinor) {
    $decimals = (int) $tenant->setting('currency_minor_units', 2);
    $currency = (string) $tenant->setting('currency_code', 'UGX');
    fail_approve($uuid, sprintf(
        'Not enough money in %s to pay this. It holds %s and the expense is %s.',
        $expense['paid_from'] === 'bank' ? 'the bank account' : 'cash on hand',
        Money::fromMinorUnits($available, $currency, $decimals)->format(),
        Money::fromMinorUnits($amountMinor, $currency, $decimals)->format()
    ));
}

// The idempotency key is claimed INSIDE the transaction that moves the money.
//
// It used to be claimed before it, in autocommit — so a FAILED approval committed
// the key anyway. The approver would fix whatever went wrong, resubmit the same
// form, and be told "This expense was already approved" as a GREEN SUCCESS while
// the expense sat pending, no journal entry existed, and nobody had been paid.
// Claiming it inside means a failure rolls the key back with everything else, so a
// corrected retry actually works — while a genuine double-submit is still refused.
// Database::beginTransaction is depth-counted, so the service opening its own
// transaction within this one is safe.
try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'expenses.approve')) {
        Database::rollBack();
        flash_set('expenses_success', 'This expense was already approved.');
        redirect_to('/expenses/view?uuid=' . urlencode($uuid));
    }

    // The approval trail and the GL entry are written together or not at all.
    Database::raw(
        "UPDATE expenses SET status = 'approved', approved_by = :by, approved_at = NOW()
         WHERE id = :id AND tenant_id = :tid AND status = 'pending_approval'",
        ['by' => $userId, 'id' => (int) $expense['id'], 'tid' => $tenant->id()]
    );

    OperationsService::postExpensePayment(
        $tenant->id(),
        (int) $expense['id'],
        $expense['gl_account_code'],
        $amountMinor,
        $expense['paid_from'],
        $userId,
        'Expense: ' . $expense['category'],
        // Post it in the period it was INCURRED, not the day it happened to be
        // approved. Anything else misstates the income statement.
        (string) $expense['incurred_on']
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    fail_approve($uuid, $e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'expenses.approve']);
    fail_approve($uuid, 'Approval failed due to a server error.');
}

AuditLogger::log('expense.approved', 'expense', (int) $expense['id']);
flash_set('expenses_success', 'Expense approved, paid, and posted to the ledger.');
redirect_to('/expenses/view?uuid=' . urlencode($uuid));
