<?php

declare(strict_types=1);

/**
 * POST /savings/withdraw
 *
 * A withdrawal posts instantly ONLY if it's within the balance AND below
 * the product's approval threshold. Otherwise — if it would overdraw, or
 * is at/above the threshold — it is NOT posted; instead a pending_withdrawal
 * row is created for a manager to approve or reject (see approve_withdrawal
 * / reject_withdrawal actions). The money only moves once a manager
 * approves, so the transactions ledger never contains a withdrawal that
 * might still be reversed.
 *
 * The approval decision (SavingsService::withdrawalApprovalReason) is computed
 * against a freshly ROW-LOCKED balance inside the same transaction that posts
 * the money. That matters: previously the balance was read with a plain SELECT
 * before any lock was taken, so two concurrent withdrawals could each see the
 * same balance, each conclude "within funds", and both head for an instant post.
 * The second one then lost the row-lock race inside postTransaction, could not
 * overdraw (the invariant held — money was never at risk), and died with
 * "Withdrawal failed due to a server error". That was a lie: the correct
 * outcome was to route it to a manager as 'would_overdraw'. It now does exactly
 * that, both by deciding under the lock and by catching the race-loser
 * (InsufficientBalanceException) and converting it into a pending approval.
 *
 * The idempotency key is claimed in the SAME transaction as the money, so a
 * failure rolls the key back and an honest retry can proceed — rather than the
 * old behaviour, where a failed attempt burned the key and a retry falsely
 * reported "already recorded".
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\DormantAccountException;
use App\Core\InsufficientBalanceException;
use App\Core\IdempotencyGuard;
use App\Core\Money;
use App\Core\SavingsService;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('savings.withdraw.request');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$accountUuid = $_POST['account_uuid'] ?? '';

function fail_withdraw(string $accountUuid, string $message): never
{
    flash_set('savings_error', $message);
    redirect_to('/savings/view?uuid=' . urlencode($accountUuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'savings.withdraw');
} catch (\RuntimeException $e) {
    fail_withdraw($accountUuid, $e->getMessage());
}

if (!Uuid::isValid($accountUuid)) {
    redirect_to('/savings/accounts');
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_withdraw($accountUuid, 'Invalid request. Please try again.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

try {
    $amount = Money::fromDecimalString((string) ($_POST['amount'] ?? ''), $currency, $decimals);
} catch (\InvalidArgumentException) {
    fail_withdraw($accountUuid, 'Enter a valid amount.');
}

if ($amount->minorUnits() <= 0) {
    fail_withdraw($accountUuid, 'Amount must be greater than zero.');
}

$account = Database::scoped(
    "SELECT sa.id, sa.status, sa.balance_minor, sp.withdrawal_approval_threshold_minor
     FROM savings_accounts sa
     JOIN savings_products sp ON sp.id = sa.product_id
     WHERE sa.uuid = :uuid AND sa.{tenant_scope}",
    ['uuid' => $accountUuid]
)->fetch();

if ($account === false) {
    fail_withdraw($accountUuid, 'Savings account not found.');
}

if ($account['status'] === 'closed') {
    fail_withdraw($accountUuid, 'This account is closed.');
}

if ($account['status'] === 'dormant') {
    fail_withdraw($accountUuid, 'This account is dormant. A manager must reactivate it before you can record a withdrawal.');
}

$note = trim((string) ($_POST['note'] ?? '')) ?: null;
$threshold = $account['withdrawal_approval_threshold_minor'] !== null
    ? (int) $account['withdrawal_approval_threshold_minor']
    : null;

$alreadyRecorded = false;
$pendingApproval = null;   // set to the reason code when routed for approval
$result = null;

try {
    Database::beginTransaction();

    // Claim idempotency inside the transaction: a rollback below discards the
    // key along with the money, so a retry after a genuine failure is allowed
    // to re-attempt, while a true double-submit is still refused exactly once.
    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'savings.withdraw')) {
        Database::rollBack();
        $alreadyRecorded = true;
    } else {
        // Lock the account row BEFORE deciding. The approval decision and the
        // money movement must see the same balance; reading it unlocked (as the
        // previous version did) lets two concurrent withdrawals each believe
        // they are within funds.
        $locked = Database::raw(
            'SELECT balance_minor, status FROM savings_accounts
             WHERE id = :id AND tenant_id = :tenant_id
             FOR UPDATE',
            ['id' => (int) $account['id'], 'tenant_id' => $tenant->id()]
        )->fetch();

        if ($locked === false) {
            throw new \RuntimeException('Savings account disappeared mid-transaction.');
        }
        if ($locked['status'] === 'closed') {
            throw new \RuntimeException('This savings account is closed.');
        }
        if ($locked['status'] === 'dormant') {
            throw new DormantAccountException(
                'This account is dormant. A manager must reactivate it before you can record a withdrawal.'
            );
        }

        $approvalReason = SavingsService::withdrawalApprovalReason(
            (int) $locked['balance_minor'],
            $amount->minorUnits(),
            $threshold
        );

        if ($approvalReason !== null) {
            // Needs manager approval — record the request, move no money.
            $pendingUuid = Uuid::v4();
            Database::raw(
                'INSERT INTO pending_withdrawals
                    (tenant_id, account_id, uuid, amount_minor, reason_code, note, requested_by)
                 VALUES (:tenant_id, :account_id, :uuid, :amount, :reason, :note, :requested_by)',
                [
                    'tenant_id' => $tenant->id(),
                    'account_id' => (int) $account['id'],
                    'uuid' => $pendingUuid,
                    'amount' => $amount->minorUnits(),
                    'reason' => $approvalReason,
                    'note' => $note,
                    'requested_by' => SessionManager::userId(),
                ]
            );

            AuditLogger::log('savings.withdrawal_pending', 'savings_account', (int) $account['id'], [
                'amount_minor' => $amount->minorUnits(),
                'reason' => $approvalReason,
                'pending_uuid' => $pendingUuid,
            ]);

            $pendingApproval = $approvalReason;
            Database::commit();
        } else {
            // Within funds and below threshold — post it.
            $result = SavingsService::postTransaction(
                $tenant->id(),
                (int) $account['id'],
                'withdrawal',
                $amount->minorUnits(),
                (int) SessionManager::userId(),
                $note
            );

            IdempotencyGuard::storeResult($tenant->id(), $idempotencyKey, $result);
            Database::commit();
        }
    }
} catch (InsufficientBalanceException) {
    // The race-loser lands here: between our decision and the posting, another
    // withdrawal took the balance below what this one needs. This is NOT an
    // error — it is exactly the 'would_overdraw' condition, so route it to a
    // manager rather than failing. Roll back first: the failed attempt (and its
    // idempotency claim) must leave no trace before we re-claim below.
    Database::rollBack();

    try {
        Database::beginTransaction();

        // Re-claim idempotency for the pending request. If the key is now taken,
        // a concurrent retry already handled this request — don't queue twice.
        if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'savings.withdraw')) {
            Database::rollBack();
            $alreadyRecorded = true;
        } else {
            $pendingUuid = Uuid::v4();
            Database::raw(
                'INSERT INTO pending_withdrawals
                    (tenant_id, account_id, uuid, amount_minor, reason_code, note, requested_by)
                 VALUES (:tenant_id, :account_id, :uuid, :amount, :reason, :note, :requested_by)',
                [
                    'tenant_id' => $tenant->id(),
                    'account_id' => (int) $account['id'],
                    'uuid' => $pendingUuid,
                    'amount' => $amount->minorUnits(),
                    'reason' => 'would_overdraw',
                    'note' => $note,
                    'requested_by' => SessionManager::userId(),
                ]
            );

            AuditLogger::log('savings.withdrawal_pending', 'savings_account', (int) $account['id'], [
                'amount_minor' => $amount->minorUnits(),
                'reason' => 'would_overdraw',
                'pending_uuid' => $pendingUuid,
                'via' => 'concurrent_balance_race',
            ]);

            $pendingApproval = 'would_overdraw';
            Database::commit();
        }
    } catch (\Throwable $e) {
        Database::rollBack();
        \App\Core\Logger::exception($e, ['context' => 'savings.withdraw.race_to_pending']);
        fail_withdraw($accountUuid, 'Withdrawal failed due to a server error. Please try again.');
    }
} catch (DormantAccountException $e) {
    Database::rollBack();
    fail_withdraw($accountUuid, $e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'savings.withdraw']);
    fail_withdraw($accountUuid, 'Withdrawal failed due to a server error. Please try again.');
}

if ($alreadyRecorded) {
    flash_set('savings_success', 'This withdrawal was already recorded.');
    redirect_to('/savings/view?uuid=' . urlencode($accountUuid));
}

if ($pendingApproval !== null) {
    flash_set('savings_pending', 'This withdrawal of ' . $amount->format() .
        ' requires manager approval and has been submitted for review.');
    redirect_to('/savings/view?uuid=' . urlencode($accountUuid));
}

AuditLogger::log('savings.withdrawal', 'savings_account', (int) $account['id'], [
    'amount_minor' => $amount->minorUnits(),
    'transaction_id' => $result['transaction_id'],
]);

flash_set('savings_success', 'Withdrawal of ' . $amount->format() . ' recorded. New balance: ' .
    Money::fromMinorUnits($result['balance_after_minor'], $currency, $decimals)->format() . '.');
redirect_to('/savings/view?uuid=' . urlencode($accountUuid));
