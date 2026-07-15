<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * RepaymentService
 *
 * The single place a loan repayment moves money and mutates schedule state.
 * Like the other financial services, all arithmetic is integer minor units.
 *
 * Design (per the configured policy):
 *   - The cashier targets a SPECIFIC installment (schedule row).
 *   - A payment may be PARTIAL. It is capped at that installment's own
 *     remaining balance (interest still due + principal still due on it),
 *     and separately rejected if it would exceed the loan's TOTAL
 *     outstanding. Overpayment beyond outstanding is refused.
 *   - Within an installment, a partial payment settles INTEREST first, then
 *     principal — the standard convention, so interest is never silently
 *     skipped while principal is paid down.
 *   - The money source is chosen per payment: 'savings' debits the member's
 *     savings account (and fails if that would overdraw — a repayment can't
 *     push savings negative), or 'cash' records an externally-received
 *     payment with no savings movement.
 *
 * Everything happens in one transaction. The installment row is locked
 * FOR UPDATE so two concurrent payments against the same installment can't
 * both read the same "remaining" and double-apply.
 */
final class RepaymentService
{
    /**
     * @param string $source 'savings' | 'cash'
     * @return array{
     *   repayment_id:int, interest_component_minor:int, principal_component_minor:int,
     *   applied_minor:int, installment_status:string, loan_status:string,
     *   loan_outstanding_minor:int
     * }
     */
    public static function record(
        int $tenantId,
        int $loanId,
        int $scheduleId,
        int $amountMinor,
        string $source,
        int $receivedByUserId,
        ?string $reference,
        string $repaymentUuid
    ): array {
        if ($amountMinor <= 0) {
            throw new RuntimeException('Repayment amount must be greater than zero.');
        }
        if (!in_array($source, ['savings', 'cash'], true)) {
            throw new RuntimeException('Invalid payment source.');
        }

        Database::beginTransaction();
        try {
            // Lock the loan and the target installment together.
            $loan = Database::raw(
                "SELECT id, member_id, status, outstanding_minor
                 FROM loans WHERE id = :id AND tenant_id = :tid FOR UPDATE",
                ['id' => $loanId, 'tid' => $tenantId]
            )->fetch();

            if ($loan === false) {
                throw new RuntimeException('Loan not found.');
            }
            if (!in_array($loan['status'], ['disbursed', 'active'], true)) {
                throw new RuntimeException('Repayments can only be recorded against a disbursed loan.');
            }

            $inst = Database::raw(
                "SELECT id, installment_no, principal_due_minor, principal_paid_minor,
                        interest_due_minor, interest_paid_minor, status
                 FROM loan_schedules
                 WHERE id = :sid AND loan_id = :lid AND tenant_id = :tid FOR UPDATE",
                ['sid' => $scheduleId, 'lid' => $loanId, 'tid' => $tenantId]
            )->fetch();

            if ($inst === false) {
                throw new RuntimeException('That installment does not belong to this loan.');
            }

            $interestRemaining = (int) $inst['interest_due_minor'] - (int) $inst['interest_paid_minor'];
            $principalRemaining = (int) $inst['principal_due_minor'] - (int) $inst['principal_paid_minor'];
            $installmentRemaining = $interestRemaining + $principalRemaining;

            if ($installmentRemaining <= 0) {
                throw new RuntimeException('That installment is already fully paid.');
            }

            // Reject overpayment beyond the loan's total outstanding.
            if ($amountMinor > (int) $loan['outstanding_minor']) {
                throw new RuntimeException('Payment exceeds the loan\'s outstanding balance.');
            }

            // Cap the payment at this installment's remaining balance. Paying
            // more than one installment owes must be done as separate
            // payments against each installment (the cashier picks).
            if ($amountMinor > $installmentRemaining) {
                throw new RuntimeException(sprintf(
                    'Payment exceeds this installment\'s remaining balance (%d minor units). Pay another installment separately.',
                    $installmentRemaining
                ));
            }

            // Split: interest first, then principal.
            $interestComponent = min($amountMinor, $interestRemaining);
            $principalComponent = $amountMinor - $interestComponent;

            // Move the money if it comes from savings.
            $savingsTxnId = null;
            if ($source === 'savings') {
                $account = Database::raw(
                    "SELECT id FROM savings_accounts
                     WHERE member_id = :mid AND tenant_id = :tid AND status = 'active'
                     ORDER BY id LIMIT 1",
                    ['mid' => $loan['member_id'], 'tid' => $tenantId]
                )->fetch();

                if ($account === false) {
                    throw new RuntimeException('The member has no active savings account to debit.');
                }

                // Withdrawal for the repayment; allowOverdraw = false so a
                // repayment can never push the member's savings negative.
                // glMode 'none' — the repayment posts its own GL entry below
                // (the savings debit is one leg of that entry).
                $txn = SavingsService::postTransaction(
                    $tenantId,
                    (int) $account['id'],
                    'withdrawal',
                    $amountMinor,
                    $receivedByUserId,
                    'Loan repayment' . ($reference !== null ? ' — ' . $reference : ''),
                    false,
                    'none'
                );
                $savingsTxnId = $txn['transaction_id'];
            }

            // Record the repayment.
            Database::raw(
                "INSERT INTO loan_repayments
                    (tenant_id, loan_id, schedule_id, uuid, amount_paid_minor,
                     principal_component_minor, interest_component_minor, penalty_component_minor,
                     source, savings_transaction_id, reference, received_by)
                 VALUES
                    (:tid, :lid, :sid, :uuid, :amount,
                     :principal, :interest, 0,
                     :source, :savings_txn, :reference, :by)",
                [
                    'tid' => $tenantId,
                    'lid' => $loanId,
                    'sid' => $scheduleId,
                    'uuid' => $repaymentUuid,
                    'amount' => $amountMinor,
                    'principal' => $principalComponent,
                    'interest' => $interestComponent,
                    'source' => $source,
                    'savings_txn' => $savingsTxnId,
                    'reference' => $reference,
                    'by' => $receivedByUserId,
                ]
            );
            $repaymentId = (int) Database::connection()->lastInsertId();

            // Update the installment's paid amounts and status.
            $newInterestPaid = (int) $inst['interest_paid_minor'] + $interestComponent;
            $newPrincipalPaid = (int) $inst['principal_paid_minor'] + $principalComponent;
            $fullyPaid = ($newInterestPaid >= (int) $inst['interest_due_minor'])
                && ($newPrincipalPaid >= (int) $inst['principal_due_minor']);
            $installmentStatus = $fullyPaid ? 'paid' : 'partially_paid';

            Database::raw(
                "UPDATE loan_schedules
                 SET interest_paid_minor = :ip, principal_paid_minor = :pp, status = :status
                 WHERE id = :sid",
                ['ip' => $newInterestPaid, 'pp' => $newPrincipalPaid, 'status' => $installmentStatus, 'sid' => $scheduleId]
            );

            // Decrement the loan's outstanding balance and close it if zero.
            $newOutstanding = (int) $loan['outstanding_minor'] - $amountMinor;
            $loanStatus = $loan['status'];
            if ($newOutstanding <= 0) {
                $newOutstanding = 0;
                $loanStatus = 'closed';
            } elseif ($loan['status'] === 'disbursed') {
                // First repayment moves a disbursed loan into 'active'.
                $loanStatus = 'active';
            }

            Database::raw(
                "UPDATE loans SET outstanding_minor = :out, status = :status WHERE id = :id",
                ['out' => $newOutstanding, 'status' => $loanStatus, 'id' => $loanId]
            );

            // General ledger. A repayment reduces the loan receivable by its
            // principal component and books its interest component as income.
            // The money side depends on the source: cash increases Cash on
            // Hand; savings decreases the member's savings liability. Lines
            // are assembled so debits and credits always balance to the total.
            $debitLeg = $source === 'savings'
                ? ['account_code' => JournalService::ACC_MEMBER_SAVINGS, 'debit' => $amountMinor]
                : ['account_code' => JournalService::ACC_CASH, 'debit' => $amountMinor];

            $glLines = [$debitLeg];
            if ($principalComponent > 0) {
                $glLines[] = ['account_code' => JournalService::ACC_LOANS_RECEIVABLE, 'credit' => $principalComponent];
            }
            if ($interestComponent > 0) {
                $glLines[] = ['account_code' => JournalService::ACC_INTEREST_INCOME, 'credit' => $interestComponent];
            }

            JournalService::post(
                $tenantId,
                date('Y-m-d'),
                'Loan repayment (' . $source . ')',
                'loan_repayment',
                $repaymentId,
                $glLines,
                $receivedByUserId
            );

            Database::commit();

            return [
                'repayment_id' => $repaymentId,
                'interest_component_minor' => $interestComponent,
                'principal_component_minor' => $principalComponent,
                'applied_minor' => $amountMinor,
                'installment_status' => $installmentStatus,
                'loan_status' => $loanStatus,
                'loan_outstanding_minor' => $newOutstanding,
            ];
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }
}
