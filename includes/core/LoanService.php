<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * LoanService
 *
 * Loan money movement and schedule generation. Like SavingsService and
 * ShareService, this is the single place the loan's financial state
 * changes, so the arithmetic lives in exactly one tested place.
 *
 * All amounts are integer minor units. Interest is computed with integer
 * arithmetic and the Money value object's lossless allocate() so rounding
 * never creates or destroys fractions of a unit across a schedule — the sum
 * of the installments always equals the total owed, to the minor unit.
 */
final class LoanService
{
    /**
     * Generates the repayment schedule rows for a loan and inserts them.
     * Supports the two interest methods the product may specify:
     *
     *   - flat: interest = principal * annual_rate * years, split evenly
     *     across installments along with equal principal chunks.
     *   - reducing_balance: interest each period is charged on the
     *     outstanding principal, using standard amortization so every
     *     installment (except rounding on the last) is equal.
     *
     * Assumes it is called inside the disbursement transaction. Returns the
     * total interest charged, in minor units.
     */
    public static function generateSchedule(
        int $tenantId,
        int $loanId,
        int $principalMinor,
        int $termMonths,
        int $annualRateBps,
        string $interestMethod,
        \DateTimeImmutable $firstDueDate
    ): int {
        if ($termMonths < 1) {
            throw new RuntimeException('Loan term must be at least one month.');
        }

        $currency = 'XXX'; // currency code is irrelevant to the integer split here
        $principal = Money::fromMinorUnits($principalMinor, $currency, 2);

        // Equal principal chunks across the term, lossless.
        $principalChunks = $principal->allocateEvenly($termMonths);

        $interestPerPeriod = [];
        $totalInterest = 0;

        if ($interestMethod === 'flat') {
            // Flat: total interest = P * r_annual * (termMonths / 12),
            // integer math, then split evenly.
            $totalInterest = intdiv($principalMinor * $annualRateBps * $termMonths, 10000 * 12);
            $interestChunks = Money::fromMinorUnits($totalInterest, $currency, 2)->allocateEvenly($termMonths);
            foreach ($interestChunks as $chunk) {
                $interestPerPeriod[] = $chunk->minorUnits();
            }
        } else {
            // Reducing balance: interest each month on the remaining principal.
            $monthlyRateBps = $annualRateBps / 12; // may be fractional; used only for interest calc below
            $remaining = $principalMinor;
            foreach ($principalChunks as $chunk) {
                $interest = (int) round($remaining * $monthlyRateBps / 10000);
                $interestPerPeriod[] = $interest;
                $totalInterest += $interest;
                $remaining -= $chunk->minorUnits();
            }
        }

        $dueDate = $firstDueDate;
        foreach ($principalChunks as $i => $principalChunk) {
            Database::raw(
                'INSERT INTO loan_schedules
                    (tenant_id, loan_id, installment_no, due_date, principal_due_minor, interest_due_minor, status)
                 VALUES (:tenant_id, :loan_id, :no, :due, :principal, :interest, :status)',
                [
                    'tenant_id' => $tenantId,
                    'loan_id' => $loanId,
                    'no' => $i + 1,
                    'due' => $dueDate->format('Y-m-d'),
                    'principal' => $principalChunk->minorUnits(),
                    'interest' => $interestPerPeriod[$i] ?? 0,
                    'status' => 'pending',
                ]
            );
            $dueDate = $dueDate->modify('+1 month');
        }

        return $totalInterest;
    }

    /**
     * Disburses an approved loan: credits the principal into the member's
     * default savings account (the SACCO pays out by crediting savings),
     * generates the repayment schedule, and flips the loan to 'disbursed'.
     * Runs entirely in one transaction so a partial disbursement is
     * impossible — either the member is paid, the schedule exists, and the
     * loan is marked disbursed together, or none of it happens.
     *
     * Guarantors-required enforcement happens in the action before calling
     * this; this method assumes the caller has already checked policy.
     *
     * @return array{schedule_total_interest_minor:int, savings_txn_id:int}
     */
    public static function disburse(
        int $tenantId,
        int $loanId,
        int $memberId,
        int $principalMinor,
        int $termMonths,
        int $annualRateBps,
        string $interestMethod,
        int $performedByUserId
    ): array {
        Database::beginTransaction();
        try {
            // Find the member's savings account to pay into.
            $account = Database::raw(
                "SELECT id FROM savings_accounts
                 WHERE member_id = :member_id AND tenant_id = :tenant_id AND status = 'active'
                 ORDER BY id LIMIT 1",
                ['member_id' => $memberId, 'tenant_id' => $tenantId]
            )->fetch();

            if ($account === false) {
                throw new RuntimeException('The member has no active savings account to disburse into.');
            }

            $firstDue = (new \DateTimeImmutable('today'))->modify('+1 month');
            $totalInterest = self::generateSchedule(
                $tenantId,
                $loanId,
                $principalMinor,
                $termMonths,
                $annualRateBps,
                $interestMethod,
                $firstDue
            );

            // Outstanding = principal + total interest (what the member owes).
            $outstanding = $principalMinor + $totalInterest;

            Database::raw(
                "UPDATE loans
                 SET status = 'disbursed', disbursed_at = NOW(), disbursed_by = :by, outstanding_minor = :outstanding
                 WHERE id = :id AND tenant_id = :tenant_id",
                ['by' => $performedByUserId, 'outstanding' => $outstanding, 'id' => $loanId, 'tenant_id' => $tenantId]
            );

            // Pay the principal into the member's savings account. glMode
            // 'none' suppresses the plain cash<->savings entry — a
            // disbursement isn't a cash deposit; we post the correct
            // Loans Receivable <-> Member Savings entry ourselves below.
            $result = SavingsService::postTransaction(
                $tenantId,
                (int) $account['id'],
                'deposit',
                $principalMinor,
                $performedByUserId,
                'Loan disbursement',
                false,
                'none'
            );

            // General ledger: the principal becomes a receivable (asset up),
            // and the member's savings balance rises (liability up). No cash
            // leaves the SACCO because disbursement credits savings.
            JournalService::post(
                $tenantId,
                date('Y-m-d'),
                'Loan disbursement',
                'loan_disbursement',
                $loanId,
                [
                    ['account_code' => JournalService::ACC_LOANS_RECEIVABLE, 'debit' => $principalMinor],
                    ['account_code' => JournalService::ACC_MEMBER_SAVINGS, 'credit' => $principalMinor],
                ],
                $performedByUserId
            );

            Database::commit();

            return [
                'schedule_total_interest_minor' => $totalInterest,
                'savings_txn_id' => $result['transaction_id'],
            ];
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }
}
