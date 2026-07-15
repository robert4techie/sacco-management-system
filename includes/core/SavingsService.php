<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * SavingsService
 *
 * The single place where a savings balance ever changes. Deposit,
 * withdrawal, and pending-withdrawal-approval all funnel through
 * postTransaction() here rather than each writing their own balance
 * update — because money movement is exactly the kind of logic that must
 * not be subtly different in three places.
 *
 * Every balance mutation:
 *   - runs inside a transaction and takes a row lock on the account
 *     (SELECT ... FOR UPDATE) so two concurrent transactions on the same
 *     account serialize; without this, two simultaneous withdrawals could
 *     both read the same starting balance and each "succeed", overdrawing
 *     the account (a classic race condition on financial data);
 *   - recomputes the new balance from the freshly-locked value, never from
 *     a balance the caller read earlier and passed in;
 *   - writes both the savings_transactions ledger row (the source of
 *     truth) and the denormalized savings_accounts.balance_minor in the
 *     same transaction, so they can never drift apart;
 *   - stores a balance_after snapshot on the ledger row so statements can
 *     be rendered without recomputing a running balance across the whole
 *     history.
 *
 * All amounts are integer minor units. This class never sees a float.
 */
final class SavingsService
{
    /**
     * Posts a deposit/withdrawal/interest/fee against an account and
     * returns the new transaction's id and resulting balance. Caller is
     * responsible for having already decided the transaction is allowed
     * (e.g. that a withdrawal doesn't need approval) — this method moves
     * the money; it does not adjudicate policy, except for the invariant
     * that a posted balance may not go below zero unless $allowOverdraw
     * is explicitly passed (used only by the approve-withdrawal path,
     * where a manager has consciously authorized it).
     *
     * @return array{transaction_id:int, balance_after_minor:int}
     */
    public static function postTransaction(
        int $tenantId,
        int $accountId,
        string $type,
        int $amountMinor,
        int $performedByUserId,
        ?string $reference = null,
        bool $allowOverdraw = false,
        string $glMode = 'cash'
    ): array {
        if ($amountMinor <= 0) {
            throw new RuntimeException('Transaction amount must be positive.');
        }

        if (!in_array($type, ['deposit', 'withdrawal', 'interest', 'fee'], true)) {
            throw new RuntimeException("Invalid transaction type: {$type}");
        }

        if (!in_array($glMode, ['cash', 'none'], true)) {
            throw new RuntimeException("Invalid GL mode: {$glMode}");
        }

        Database::beginTransaction();
        try {
            $account = Database::raw(
                'SELECT id, balance_minor, status FROM savings_accounts
                 WHERE id = :id AND tenant_id = :tenant_id FOR UPDATE',
                ['id' => $accountId, 'tenant_id' => $tenantId]
            )->fetch();

            if ($account === false) {
                throw new RuntimeException('Savings account not found.');
            }

            if ($account['status'] === 'closed') {
                throw new RuntimeException('This savings account is closed.');
            }

            // A dormant account is frozen: no member-facing money moves in or
            // out until a manager reactivates it. This is enforced HERE, in the
            // one chokepoint every movement passes through, rather than only in
            // the actions — otherwise a new caller (portal, import, cron) would
            // silently bypass it.
            //
            // 'interest' and 'fee' are deliberately still allowed: those are
            // system postings the SACCO applies to the account, not activity by
            // the member, and suspending interest accrual on a dormant account
            // would quietly shortchange them.
            if ($account['status'] === 'dormant' && in_array($type, ['deposit', 'withdrawal'], true)) {
                throw new DormantAccountException(
                    'This account is dormant. A manager must reactivate it before deposits or withdrawals can be recorded.'
                );
            }

            $isCredit = in_array($type, ['deposit', 'interest'], true);
            $currentBalance = (int) $account['balance_minor'];
            $newBalance = $isCredit
                ? $currentBalance + $amountMinor
                : $currentBalance - $amountMinor;

            if (!$isCredit && $newBalance < 0 && !$allowOverdraw) {
                // Guard rail: a debit that would overdraw must never post
                // through the normal path — the withdrawal action routes those
                // to approval instead.
                //
                // This is also the race-loser's landing spot: two concurrent
                // withdrawals can both read a balance that looked sufficient,
                // but only one holds the row lock at a time. The second one
                // arrives here. A TYPED exception lets the caller recognise
                // that and route the request to approval, instead of reporting
                // a server error for what is a normal, expected outcome.
                throw new InsufficientBalanceException('Insufficient balance.');
            }

            $transactionUuid = Uuid::v4();

            Database::raw(
                'INSERT INTO savings_transactions
                    (tenant_id, account_id, uuid, type, amount_minor, balance_after_minor, reference, performed_by)
                 VALUES
                    (:tenant_id, :account_id, :uuid, :type, :amount, :balance_after, :reference, :performed_by)',
                [
                    'tenant_id' => $tenantId,
                    'account_id' => $accountId,
                    'uuid' => $transactionUuid,
                    'type' => $type,
                    'amount' => $amountMinor,
                    'balance_after' => $newBalance,
                    'reference' => $reference,
                    'performed_by' => $performedByUserId,
                ]
            );

            $transactionId = (int) Database::connection()->lastInsertId();

            Database::raw(
                'UPDATE savings_accounts SET balance_minor = :balance WHERE id = :id AND tenant_id = :tenant_id',
                ['balance' => $newBalance, 'id' => $accountId, 'tenant_id' => $tenantId]
            );

            // Auto-post to the general ledger, inside this same transaction so
            // the ledger can never diverge from the savings movement. glMode
            // 'none' is used by callers (loan disbursement, repayment) that
            // post their own business-appropriate entry instead of the plain
            // teller cash<->savings one.
            if ($glMode === 'cash' && in_array($type, ['deposit', 'withdrawal'], true)) {
                $cash = ['account_code' => JournalService::ACC_CASH];
                $savings = ['account_code' => JournalService::ACC_MEMBER_SAVINGS];

                if ($type === 'deposit') {
                    // Member pays cash in; our cash rises, our liability to
                    // them rises.
                    $lines = [
                        $cash + ['debit' => $amountMinor],
                        $savings + ['credit' => $amountMinor],
                    ];
                    $memo = 'Savings deposit';
                } else {
                    // Member takes cash out; liability falls, cash falls.
                    $lines = [
                        $savings + ['debit' => $amountMinor],
                        $cash + ['credit' => $amountMinor],
                    ];
                    $memo = 'Savings withdrawal';
                }

                JournalService::post(
                    $tenantId,
                    date('Y-m-d'),
                    $memo,
                    'savings_transaction',
                    $transactionId,
                    $lines,
                    $performedByUserId
                );
            }

            Database::commit();

            return ['transaction_id' => $transactionId, 'balance_after_minor' => $newBalance];
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * Opens a savings account for a member on a given product, allocating
     * the next account number atomically. Idempotent-ish by intent: the
     * caller (member approval) should only call this once, but the unique
     * constraint on (tenant_id, account_no) plus the sequence generator
     * means a duplicate account number can't be produced even under a race.
     *
     * @return array{account_id:int, account_uuid:string, account_no:string}
     */
    public static function openAccount(
        int $tenantId,
        string $tenantSlug,
        int $memberId,
        int $productId
    ): array {
        $accountNo = SequenceGenerator::next($tenantId, 'savings_account_no', 'SA-' . strtoupper($tenantSlug));
        $accountUuid = Uuid::v4();

        Database::raw(
            'INSERT INTO savings_accounts (tenant_id, member_id, product_id, uuid, account_no, balance_minor, status)
             VALUES (:tenant_id, :member_id, :product_id, :uuid, :account_no, 0, :status)',
            [
                'tenant_id' => $tenantId,
                'member_id' => $memberId,
                'product_id' => $productId,
                'uuid' => $accountUuid,
                'account_no' => $accountNo,
                'status' => 'active',
            ]
        );

        $accountId = (int) Database::connection()->lastInsertId();

        return ['account_id' => $accountId, 'account_uuid' => $accountUuid, 'account_no' => $accountNo];
    }

    /**
     * Determines whether a proposed withdrawal needs manager approval, and
     * if so why. Returns null if it may post instantly. Pure decision
     * logic — reads state, changes nothing — so the withdrawal action can
     * call it to branch, and it can be unit-tested in isolation.
     *
     * @return string|null one of 'over_threshold', 'would_overdraw',
     *                     'both', or null (no approval needed)
     */
    public static function withdrawalApprovalReason(
        int $currentBalanceMinor,
        int $amountMinor,
        ?int $thresholdMinor
    ): ?string {
        $overThreshold = $thresholdMinor !== null && $amountMinor >= $thresholdMinor;
        $wouldOverdraw = $amountMinor > $currentBalanceMinor;

        if ($overThreshold && $wouldOverdraw) {
            return 'both';
        }
        if ($overThreshold) {
            return 'over_threshold';
        }
        if ($wouldOverdraw) {
            return 'would_overdraw';
        }
        return null;
    }
}
