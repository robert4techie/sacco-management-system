<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * DividendService
 *
 * Dividends in the real cooperative model: a declaration carries a dividend
 * rate on share capital AND an interest-rebate rate on savings, distributed
 * to a chosen destination (credit savings, or capitalize into shares). The
 * flow is declare -> approve -> distribute, with separation of duties.
 *
 * Two correctness commitments:
 *   1. Per-member amounts are SNAPSHOTTED at declaration into
 *      dividend_payments, so what the approver reviews is exactly what gets
 *      distributed — no recompute between approval and payout.
 *   2. Every stage posts balanced double-entry journals through
 *      JournalService, inside the same transaction as the state change:
 *        - approve:    Dr Retained Earnings, Cr Dividends Payable
 *        - distribute: Dr Dividends Payable, Cr Member Savings (and/or
 *                      Cr Member Share Capital for the capitalized portion)
 *      so the ledger can never diverge from the distribution.
 *
 * A dividend can only be declared out of available surplus (retained
 * earnings + current-period net surplus) — you cannot distribute what you
 * have not earned. That's checked at declaration against the live ledger.
 */
final class DividendService
{
    private const ACC_RETAINED_EARNINGS = '3100';
    private const ACC_DIVIDENDS_PAYABLE = '2300';

    /**
     * Declares a dividend: computes each active member's entitlement from
     * their current share capital and savings balance, snapshots the
     * allocations, and stores the run as 'declared'. Returns the run id.
     *
     * @throws RuntimeException on invalid input or insufficient surplus.
     */
    public static function declare(
        int $tenantId,
        int $financialYear,
        int $shareRateBps,
        int $savingsRateBps,
        string $destination,
        int $declaredByUserId
    ): int {
        if ($shareRateBps < 0 || $savingsRateBps < 0) {
            throw new RuntimeException('Rates cannot be negative.');
        }
        if ($shareRateBps === 0 && $savingsRateBps === 0) {
            throw new RuntimeException('Set at least one of the dividend rates above zero.');
        }
        if (!in_array($destination, ['savings', 'shares'], true)) {
            throw new RuntimeException('Invalid destination.');
        }
        if ($financialYear < 2000 || $financialYear > 2100) {
            throw new RuntimeException('Enter a valid financial year.');
        }

        Database::beginTransaction();
        try {
            // One declaration per tenant per year (the unique key also guards
            // this, but a clean check gives a clean message).
            $existing = Database::raw(
                'SELECT id FROM dividend_runs WHERE tenant_id = :tid AND financial_year = :yr AND status <> :rejected LIMIT 1',
                ['tid' => $tenantId, 'yr' => $financialYear, 'rejected' => 'rejected']
            )->fetch();
            if ($existing !== false) {
                throw new RuntimeException('A dividend for that financial year already exists.');
            }

            // Compute each active member's share capital and savings balance.
            // Share capital = shares_held * share_value across their holdings.
            $members = Database::raw(
                "SELECT m.id AS member_id,
                        COALESCE((
                            SELECT SUM(ms.shares_held * sp.share_value_minor)
                            FROM member_shares ms JOIN share_products sp ON sp.id = ms.product_id
                            WHERE ms.member_id = m.id AND ms.tenant_id = :tid1
                        ), 0) AS share_capital_minor,
                        COALESCE((
                            SELECT SUM(sa.balance_minor)
                            FROM savings_accounts sa
                            WHERE sa.member_id = m.id AND sa.tenant_id = :tid2 AND sa.status = 'active'
                        ), 0) AS savings_balance_minor
                 FROM members m
                 WHERE m.tenant_id = :tid3 AND m.status = 'active'",
                ['tid1' => $tenantId, 'tid2' => $tenantId, 'tid3' => $tenantId]
            )->fetchAll();

            $allocations = [];
            $total = 0;
            foreach ($members as $mrow) {
                $shareCapital = (int) $mrow['share_capital_minor'];
                $savingsBalance = (int) $mrow['savings_balance_minor'];

                // bps of a minor-unit balance: floor(balance * bps / 10000).
                $shareDividend = intdiv($shareCapital * $shareRateBps, 10000);
                $savingsInterest = intdiv($savingsBalance * $savingsRateBps, 10000);
                $memberTotal = $shareDividend + $savingsInterest;

                if ($memberTotal <= 0) {
                    continue; // nothing to allocate to this member
                }

                $allocations[] = [
                    'member_id' => (int) $mrow['member_id'],
                    'share_capital_minor' => $shareCapital,
                    'savings_balance_minor' => $savingsBalance,
                    'share_dividend_minor' => $shareDividend,
                    'savings_interest_minor' => $savingsInterest,
                    'total_minor' => $memberTotal,
                ];
                $total += $memberTotal;
            }

            if ($total <= 0) {
                throw new RuntimeException('The computed dividend total is zero — nothing to declare.');
            }

            // ---- THE YEAR MUST BE CLOSED ------------------------------------
            // A dividend is an appropriation of RETAINED EARNINGS, and retained
            // earnings only exist once the year has been closed. Declaring against an
            // open year means paying out a surplus nobody has finalised — and one the
            // SACCO could still lose before December.
            if (!self::yearIsClosed($tenantId, $financialYear)) {
                throw new RuntimeException(sprintf(
                    'The %d financial year has not been closed. Close it first: the close is what moves the '
                    . 'surplus into retained earnings and sets the statutory reserve aside. Until then there is '
                    . 'nothing a dividend can legitimately be paid out of.',
                    $financialYear
                ));
            }

            // ---- EVERY MEMBER MUST HAVE SOMEWHERE TO RECEIVE IT --------------
            // Distribution refuses to pay a member who has no active savings account
            // — rightly, because silently dropping someone's dividend would be far
            // worse. But discovering that at DISTRIBUTION time means discovering it
            // after the AGM has voted and the Registrar has consented: the worst
            // possible moment, with the whole run stuck.
            //
            // So it is checked HERE, at declaration, and the members are named, so
            // the treasurer can open their accounts before anything is committed.
            //
            // This applies to a shares destination too: capitalisation awards whole
            // shares and the sub-share remainder still has to land in savings.
            $missing = Database::raw(
                "SELECT m.member_no, CONCAT(m.first_name, ' ', m.last_name) AS name
                 FROM members m
                 WHERE m.tenant_id = :tid
                   AND m.status = 'active'
                   AND NOT EXISTS (
                         SELECT 1 FROM savings_accounts sa
                         WHERE sa.member_id = m.id
                           AND sa.tenant_id = m.tenant_id
                           AND sa.status = 'active'
                       )
                 ORDER BY m.member_no",
                ['tid' => $tenantId]
            )->fetchAll();

            if ($missing !== []) {
                $names = array_map(
                    static fn (array $r): string => $r['name'] . ' (' . $r['member_no'] . ')',
                    array_slice($missing, 0, 5)
                );
                throw new RuntimeException(sprintf(
                    '%d member%s no active savings account to receive a dividend: %s%s. '
                    . 'Open their savings accounts first — otherwise the distribution would fail halfway, '
                    . 'after the AGM has already voted on it.',
                    count($missing),
                    count($missing) === 1 ? ' has' : 's have',
                    implode(', ', $names),
                    count($missing) > 5 ? ', and ' . (count($missing) - 5) . ' more' : ''
                ));
            }

            // ---- HARD BLOCK ON OVER-DISTRIBUTION ----------------------------
            // Retained earnings is what remains AFTER the mandatory statutory
            // reserve. A dividend cannot exceed it, and there is no override —
            // a ledger cannot pay out money that does not exist. Doing so would
            // drive equity negative and the SACCO would be handing some members
            // other members' savings, while calling it profit.
            $available = self::distributableSurplusMinor($tenantId);
            if ($total > $available) {
                throw new RuntimeException(sprintf(
                    'This dividend comes to %s but only %s is available in retained earnings (that is what is '
                    . 'left after the mandatory statutory reserve). A SACCO cannot distribute money it has not '
                    . 'earned — the shortfall would come out of members\' savings. Reduce the rates.',
                    self::fmt($tenantId, $total),
                    self::fmt($tenantId, $available)
                ));
            }

            $uuid = Uuid::v4();
            Database::raw(
                'INSERT INTO dividend_runs
                    (tenant_id, uuid, financial_year, total_profit_minor, payout_rate_bps,
                     share_rate_bps, savings_rate_bps, destination, total_amount_minor, created_by, status)
                 VALUES (:tid, :uuid, :yr, :profit, 0, :srate, :vrate, :dest, :total, :by, :status)',
                [
                    'tid' => $tenantId,
                    'uuid' => $uuid,
                    'yr' => $financialYear,
                    'profit' => $available,
                    'srate' => $shareRateBps,
                    'vrate' => $savingsRateBps,
                    'dest' => $destination,
                    'total' => $total,
                    'by' => $declaredByUserId,
                    'status' => 'declared',
                ]
            );
            $runId = (int) Database::connection()->lastInsertId();

            foreach ($allocations as $a) {
                Database::raw(
                    'INSERT INTO dividend_payments
                        (tenant_id, dividend_run_id, member_id, share_capital_minor, savings_balance_minor,
                         share_dividend_minor, savings_interest_minor, amount_minor, status)
                     VALUES (:tid, :run, :member, :scap, :sbal, :sdiv, :sint, :amount, :status)',
                    [
                        'tid' => $tenantId,
                        'run' => $runId,
                        'member' => $a['member_id'],
                        'scap' => $a['share_capital_minor'],
                        'sbal' => $a['savings_balance_minor'],
                        'sdiv' => $a['share_dividend_minor'],
                        'sint' => $a['savings_interest_minor'],
                        'amount' => $a['total_minor'],
                        'status' => 'pending',
                    ]
                );
            }

            Database::commit();
            return $runId;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * Approves a declared dividend (checker step; must differ from the
     * declarer). Recognizes the obligation in the ledger:
     *   Dr Retained Earnings, Cr Dividends Payable.
     */
    public static function approve(int $tenantId, int $runId, int $approverUserId): void
    {
        Database::beginTransaction();
        try {
            $run = Database::raw(
                'SELECT id, status, created_by, total_amount_minor
                 FROM dividend_runs WHERE id = :id AND tenant_id = :tid FOR UPDATE',
                ['id' => $runId, 'tid' => $tenantId]
            )->fetch();

            if ($run === false) {
                throw new RuntimeException('Dividend declaration not found.');
            }
            if ($run['status'] !== 'declared') {
                throw new RuntimeException('Only a declared dividend can be approved.');
            }
            if ((int) $run['created_by'] === $approverUserId) {
                throw new RuntimeException('You cannot approve a dividend you declared. A different approver is required.');
            }

            Database::raw(
                "UPDATE dividend_runs SET status = 'approved', approved_by = :by, approved_at = NOW()
                 WHERE id = :id AND status = 'declared'",
                ['by' => $approverUserId, 'id' => $runId]
            );

            JournalService::post(
                $tenantId,
                date('Y-m-d'),
                'Dividend declared (FY ' . self::yearOf($tenantId, $runId) . ')',
                'dividend_declaration',
                $runId,
                [
                    ['account_code' => self::ACC_RETAINED_EARNINGS, 'debit' => (int) $run['total_amount_minor']],
                    ['account_code' => self::ACC_DIVIDENDS_PAYABLE, 'credit' => (int) $run['total_amount_minor']],
                ],
                $approverUserId
            );

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * Distributes an approved dividend: moves each member's amount to the
     * chosen destination and settles the Dividends Payable liability. For
     * 'savings', the whole amount credits savings. For 'shares', whole shares
     * are capitalized and any sub-share remainder credits savings. Posts:
     *   Dr Dividends Payable (total),
     *   Cr Member Savings (savings portion) and/or Cr Member Share Capital.
     */
    public static function distribute(int $tenantId, int $runId, int $distributorUserId): void
    {
        Database::beginTransaction();
        try {
            $run = Database::raw(
                'SELECT id, status, destination, total_amount_minor
                 FROM dividend_runs WHERE id = :id AND tenant_id = :tid FOR UPDATE',
                ['id' => $runId, 'tid' => $tenantId]
            )->fetch();

            if ($run === false) {
                throw new RuntimeException('Dividend declaration not found.');
            }
            if ($run['status'] !== 'approved') {
                throw new RuntimeException('Only an approved dividend can be distributed.');
            }

            $destination = $run['destination'];
            $payments = Database::raw(
                'SELECT id, member_id, amount_minor FROM dividend_payments
                 WHERE dividend_run_id = :run AND tenant_id = :tid AND status = :pending FOR UPDATE',
                ['run' => $runId, 'tid' => $tenantId, 'pending' => 'pending']
            )->fetchAll();

            $totalToSavings = 0;
            $totalToShares = 0;

            foreach ($payments as $p) {
                $memberId = (int) $p['member_id'];
                $amount = (int) $p['amount_minor'];

                $toSavings = $amount;
                $sharesAwarded = 0;
                $remainder = 0;

                if ($destination === 'shares') {
                    $shareValue = self::memberShareValueMinor($tenantId, $memberId);
                    if ($shareValue > 0) {
                        $sharesAwarded = intdiv($amount, $shareValue);
                        $remainder = $amount - ($sharesAwarded * $shareValue);
                        $toSavings = $remainder; // sub-share remainder to savings
                        if ($sharesAwarded > 0) {
                            self::capitalizeShares($tenantId, $memberId, $sharesAwarded, $distributorUserId);
                            $totalToShares += $sharesAwarded * $shareValue;
                        }
                    }
                    // If the member has no share product/value, the whole
                    // amount falls through to savings.
                }

                if ($toSavings > 0) {
                    self::creditSavings($tenantId, $memberId, $toSavings, $distributorUserId);
                    $totalToSavings += $toSavings;
                }

                Database::raw(
                    "UPDATE dividend_payments
                     SET status = 'paid', paid_at = NOW(), shares_awarded = :shares, remainder_to_savings_minor = :rem
                     WHERE id = :id",
                    ['shares' => $sharesAwarded, 'rem' => $remainder, 'id' => $p['id']]
                );
            }

            Database::raw(
                "UPDATE dividend_runs
                 SET status = 'distributed', distributed_by = :by, distributed_at = NOW()
                 WHERE id = :id AND status = 'approved'",
                ['by' => $distributorUserId, 'id' => $runId]
            );

            // Settle the payable: Dr Dividends Payable (total), Cr the
            // destinations actually used. Lines assembled so it always
            // balances to the run total.
            $glLines = [['account_code' => self::ACC_DIVIDENDS_PAYABLE, 'debit' => (int) $run['total_amount_minor']]];
            if ($totalToSavings > 0) {
                $glLines[] = ['account_code' => JournalService::ACC_MEMBER_SAVINGS, 'credit' => $totalToSavings];
            }
            if ($totalToShares > 0) {
                $glLines[] = ['account_code' => JournalService::ACC_SHARE_CAPITAL, 'credit' => $totalToShares];
            }

            JournalService::post(
                $tenantId,
                date('Y-m-d'),
                'Dividend distributed',
                'dividend_distribution',
                $runId,
                $glLines,
                $distributorUserId
            );

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * Distributable surplus = retained earnings balance + current-period net
     * surplus (income - expenses), in minor units. Read straight from the
     * live ledger so the check reflects reality.
     */
    /**
     * What may LEGALLY be paid out as a dividend.
     *
     * This is the balance of RETAINED EARNINGS — and nothing else.
     *
     * It used to be "retained earnings + this year's surplus so far", which was
     * wrong on two counts:
     *
     *   1. THE 10% STATUTORY RESERVE WAS NEVER DEDUCTED. Uganda requires 10% of net
     *      surplus to be transferred to the statutory reserve BEFORE any dividend.
     *      On a 1,000,000 surplus the system happily allowed all 1,000,000 to be
     *      distributed, when only 900,000 was ever legally distributable. It
     *      over-distributed by exactly the reserve — the members' own buffer against
     *      future losses, quietly paid away.
     *
     *   2. IT COUNTED AN UNCLOSED, UNAUDITED YEAR. A dividend is declared at the AGM
     *      out of the surplus of a year that has ENDED and been CLOSED. Paying out a
     *      part-year surplus means paying out money the SACCO might still lose
     *      before December.
     *
     * Both problems dissolve once the year-end close exists: the close is what moves
     * surplus into retained earnings, and it takes the statutory reserve out on the
     * way. So the balance of retained earnings is, by construction, exactly what is
     * left over after the reserve — the one legitimate source of a dividend.
     */
    public static function distributableSurplusMinor(int $tenantId): int
    {
        return JournalService::accountBalanceByCode($tenantId, self::ACC_RETAINED_EARNINGS);
    }

    /**
     * Whether the financial year being paid out has actually been closed. A dividend
     * for a year that is still open is a dividend out of a surplus nobody has
     * finalised.
     */
    public static function yearIsClosed(int $tenantId, int $year): bool
    {
        return YearEndService::closeFor($tenantId, $year) !== null;
    }

    /** Formats minor units for an error message the treasurer can actually act on. */
    private static function fmt(int $tenantId, int $minor): string
    {
        $tenant = TenantContext::current();

        return Money::fromMinorUnits(
            $minor,
            (string) $tenant->setting('currency_code', 'UGX'),
            (int) $tenant->setting('currency_minor_units', 2)
        )->format();
    }

    private static function memberShareValueMinor(int $tenantId, int $memberId): int
    {
        // Use the default share product's value; capitalization awards shares
        // of that product.
        $row = Database::raw(
            "SELECT share_value_minor FROM share_products
             WHERE tenant_id = :tid AND status = 'active' ORDER BY id LIMIT 1",
            ['tid' => $tenantId]
        )->fetch();
        return $row === false ? 0 : (int) $row['share_value_minor'];
    }

    private static function capitalizeShares(int $tenantId, int $memberId, int $shares, int $userId): void
    {
        $product = Database::raw(
            "SELECT id FROM share_products WHERE tenant_id = :tid AND status = 'active' ORDER BY id LIMIT 1",
            ['tid' => $tenantId]
        )->fetch();
        if ($product === false) {
            throw new RuntimeException('No active share product to capitalize into.');
        }
        ShareService::applyDelta($tenantId, $memberId, (int) $product['id'], $shares);
    }

    private static function creditSavings(int $tenantId, int $memberId, int $amountMinor, int $userId): void
    {
        $account = Database::raw(
            "SELECT id FROM savings_accounts
             WHERE member_id = :mid AND tenant_id = :tid AND status = 'active' ORDER BY id LIMIT 1",
            ['mid' => $memberId, 'tid' => $tenantId]
        )->fetch();
        if ($account === false) {
            throw new RuntimeException('A member has no active savings account to receive the dividend.');
        }
        // glMode 'none' — the dividend distribution posts its own GL entry.
        SavingsService::postTransaction(
            $tenantId,
            (int) $account['id'],
            'deposit',
            $amountMinor,
            $userId,
            'Dividend',
            false,
            'none'
        );
    }

    private static function yearOf(int $tenantId, int $runId): int
    {
        $row = Database::raw(
            'SELECT financial_year FROM dividend_runs WHERE id = :id AND tenant_id = :tid',
            ['id' => $runId, 'tid' => $tenantId]
        )->fetch();
        return $row === false ? 0 : (int) $row['financial_year'];
    }
}
