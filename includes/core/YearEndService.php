<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * THE YEAR-END CLOSE.
 *
 * Income and expense accounts are TEMPORARY. They exist to measure ONE year's
 * trading, and at the end of that year they must be emptied so the next year starts
 * from zero. What they net out to — the surplus — is transferred into Retained
 * Earnings, which is PERMANENT: the SACCO's accumulated, undistributed earnings.
 *
 * This system never did that. Retained Earnings sat permanently at zero, income and
 * expense accounts accumulated forever, and every "income statement for 2026" was
 * really a since-inception statement wearing a costume.
 *
 * It also left dividends with no legitimate source. A dividend is an APPROPRIATION
 * OF RETAINED EARNINGS — you distribute what the SACCO has actually accumulated and
 * kept. With no close, there was nothing there to appropriate from.
 *
 * THE SEQUENCE (Uganda, Cooperative Societies Act / Regulations, Tier 4):
 *
 *   1. Close income accounts       Dr each income account, by its balance
 *   2. Close expense accounts      Cr each expense account, by its balance
 *   3. The net difference          Cr Retained Earnings   (a surplus)
 *                               or Dr Retained Earnings   (a deficit)
 *   4. STATUTORY RESERVE           Dr Retained Earnings   10% of the net surplus
 *                                  Cr Statutory Reserve
 *      MANDATORY, and BEFORE any dividend. Not optional, not a board decision, and
 *      not something a members' vote can waive. The reserve is the members' own
 *      buffer against future losses. On a DEFICIT there is no transfer — you cannot
 *      reserve 10% of a loss.
 *   5. Only what remains in Retained Earnings may be paid out as a dividend, and
 *      only with the Registrar's prior written consent.
 *
 * Everything is posted ON THE LAST DAY OF THE YEAR being closed, so it lands in that
 * year and not in whichever month someone happened to run it.
 */
final class YearEndService
{
    public const ACC_RETAINED_EARNINGS = '3100';
    public const ACC_STATUTORY_RESERVE = '3200';

    /**
     * Uganda mandates a minimum of 20% of net surplus to the statutory reserve under
     * the Cooperative Societies Regulations; many SACCO by-laws and the Tier 4
     * framework work to 10%. The rate is held as a tenant setting so a SACCO can
     * match its own registered by-laws, but it can never be set below the floor.
     */
    public const DEFAULT_RESERVE_PCT = 10;
    public const MIN_RESERVE_PCT = 10;

    /**
     * What WOULD happen if this year were closed — with nothing posted.
     *
     * The preview and the close use the SAME figures from the SAME source, so what
     * the person approves is exactly what gets posted. A preview that could disagree
     * with the real thing is worse than no preview at all.
     *
     * @return array{
     *   year:int, period_start:string, period_end:string,
     *   income_minor:int, expense_minor:int, net_surplus_minor:int,
     *   reserve_pct:int, statutory_reserve_minor:int, retained_minor:int,
     *   retained_before_minor:int, retained_after_minor:int,
     *   income_accounts:list<array{code:string,name:string,balance_minor:int}>,
     *   expense_accounts:list<array{code:string,name:string,balance_minor:int}>,
     *   already_closed:bool, closed_at:?string
     * }
     */
    public static function preview(int $tenantId, int $year): array
    {
        $periodStart = sprintf('%04d-01-01', $year);
        $periodEnd = sprintf('%04d-12-31', $year);

        $existing = self::closeFor($tenantId, $year);

        // Every income and expense account's balance FOR THIS YEAR ONLY. The date
        // filter must sit in the EXISTS against the entry, not the join, or
        // out-of-period lines survive with NULLs and get summed in anyway.
        $accounts = Database::raw(
            "SELECT coa.code, coa.name, coa.account_type,
                    COALESCE(SUM(jel.debit_minor), 0)  AS debits,
                    COALESCE(SUM(jel.credit_minor), 0) AS credits
             FROM chart_of_accounts coa
             LEFT JOIN journal_entry_lines jel
                    ON jel.account_id = coa.id
                   AND jel.tenant_id = coa.tenant_id
                   AND EXISTS (
                         SELECT 1 FROM journal_entries je
                         WHERE je.id = jel.journal_entry_id
                           AND je.entry_date >= :ps
                           AND je.entry_date <= :pe
                       )
             WHERE coa.tenant_id = :tid
               AND coa.account_type IN ('income', 'expense')
             GROUP BY coa.id
             ORDER BY coa.code",
            ['tid' => $tenantId, 'ps' => $periodStart, 'pe' => $periodEnd]
        )->fetchAll();

        $incomeAccounts = [];
        $expenseAccounts = [];
        $totalIncome = 0;
        $totalExpense = 0;

        foreach ($accounts as $a) {
            $debits = (int) $a['debits'];
            $credits = (int) $a['credits'];

            if ($a['account_type'] === 'income') {
                // Income is credit-normal: its balance is credits less debits.
                $balance = $credits - $debits;
                $totalIncome += $balance;
                if ($balance !== 0) {
                    $incomeAccounts[] = [
                        'code' => (string) $a['code'],
                        'name' => (string) $a['name'],
                        'balance_minor' => $balance,
                    ];
                }
            } else {
                // Expense is debit-normal: debits less credits.
                $balance = $debits - $credits;
                $totalExpense += $balance;
                if ($balance !== 0) {
                    $expenseAccounts[] = [
                        'code' => (string) $a['code'],
                        'name' => (string) $a['name'],
                        'balance_minor' => $balance,
                    ];
                }
            }
        }

        $netSurplus = $totalIncome - $totalExpense;

        $reservePct = self::reservePct($tenantId);

        // You cannot reserve 10% of a loss. On a deficit there is no transfer — the
        // deficit simply reduces retained earnings, and the reserve is untouched.
        $reserve = $netSurplus > 0 ? intdiv($netSurplus * $reservePct, 100) : 0;
        $retained = $netSurplus - $reserve;

        $retainedBefore = JournalService::accountBalanceByCode($tenantId, self::ACC_RETAINED_EARNINGS);

        return [
            'year' => $year,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'income_minor' => $totalIncome,
            'expense_minor' => $totalExpense,
            'net_surplus_minor' => $netSurplus,
            'reserve_pct' => $reservePct,
            'statutory_reserve_minor' => $reserve,
            'retained_minor' => $retained,
            'retained_before_minor' => $retainedBefore,
            'retained_after_minor' => $retainedBefore + $retained,
            'income_accounts' => $incomeAccounts,
            'expense_accounts' => $expenseAccounts,
            'already_closed' => $existing !== null,
            'closed_at' => $existing['closed_at'] ?? null,
        ];
    }

    /**
     * Closes the year: empties the income and expense accounts into Retained
     * Earnings, then makes the mandatory statutory-reserve transfer.
     *
     * @return array{close_id:int, net_surplus_minor:int, statutory_reserve_minor:int, retained_minor:int}
     */
    public static function close(int $tenantId, int $year, int $userId): array
    {
        $periodEnd = sprintf('%04d-12-31', $year);

        // A year that has not finished cannot be closed. Closing it early would
        // sweep a partial year's trading into retained earnings and then keep
        // accumulating into accounts that were supposed to be empty.
        if ($periodEnd >= date('Y-m-d')) {
            throw new RuntimeException(
                'The ' . $year . ' financial year has not ended yet. A year can only be closed once it is over.'
            );
        }

        // Years must be closed IN ORDER. Closing 2026 while 2025 is still open would
        // leave 2025's income and expenses sitting in accounts that the 2026 close
        // has already swept — and the same shilling would land in retained earnings
        // twice.
        $unclosed = self::earliestUnclosedYearBefore($tenantId, $year);
        if ($unclosed !== null) {
            throw new RuntimeException(
                'The ' . $unclosed . ' financial year has not been closed yet. Years must be closed in order, '
                . 'otherwise the same surplus can be swept into retained earnings twice.'
            );
        }

        return Database::transactional(function () use ($tenantId, $year, $userId, $periodEnd) {
            // Lock against a second close racing this one. The UNIQUE key on
            // (tenant_id, financial_year) is the final backstop, but taking the lock
            // here means the second attempt gets a clean error instead of a
            // constraint violation halfway through posting.
            $existing = Database::raw(
                'SELECT id FROM financial_year_closes
                  WHERE tenant_id = :tid AND financial_year = :yr FOR UPDATE',
                ['tid' => $tenantId, 'yr' => $year]
            )->fetch();

            if ($existing !== false) {
                throw new RuntimeException(
                    $year . ' has already been closed. Closing it again would transfer the same surplus '
                    . 'into retained earnings a second time, inventing money out of nothing.'
                );
            }

            $p = self::preview($tenantId, $year);

            if ($p['income_accounts'] === [] && $p['expense_accounts'] === []) {
                throw new RuntimeException('There is no income or expenditure in ' . $year . ' to close.');
            }

            // ---- STEP 1-3: empty income and expense into Retained Earnings --------
            $lines = [];

            // Income is credit-normal, so we DEBIT it by its balance to bring it to
            // zero.
            foreach ($p['income_accounts'] as $acc) {
                $lines[] = $acc['balance_minor'] > 0
                    ? ['account_code' => $acc['code'], 'debit' => $acc['balance_minor']]
                    : ['account_code' => $acc['code'], 'credit' => -$acc['balance_minor']];
            }

            // Expense is debit-normal, so we CREDIT it by its balance to bring it to
            // zero.
            foreach ($p['expense_accounts'] as $acc) {
                $lines[] = $acc['balance_minor'] > 0
                    ? ['account_code' => $acc['code'], 'credit' => $acc['balance_minor']]
                    : ['account_code' => $acc['code'], 'debit' => -$acc['balance_minor']];
            }

            // And the difference lands in Retained Earnings. A surplus is a credit
            // (equity grows); a deficit is a debit (equity shrinks).
            $net = $p['net_surplus_minor'];
            if ($net > 0) {
                $lines[] = ['account_code' => self::ACC_RETAINED_EARNINGS, 'credit' => $net];
            } elseif ($net < 0) {
                $lines[] = ['account_code' => self::ACC_RETAINED_EARNINGS, 'debit' => -$net];
            }

            $closingEntryId = JournalService::post(
                $tenantId,
                $periodEnd, // ON the last day of the year being closed
                'Year-end close ' . $year . ': income and expenses transferred to retained earnings',
                'year_end_close',
                $year,
                $lines,
                $userId
            );

            // ---- STEP 4: the mandatory statutory reserve --------------------------
            // 10% of the NET SURPLUS, transferred out of retained earnings and into
            // the statutory reserve, BEFORE a single shilling can be paid out as a
            // dividend. This is not optional and it is not a board decision.
            //
            // On a DEFICIT there is no transfer. You cannot reserve 10% of a loss,
            // and taking it anyway would deepen a hole the SACCO is already in.
            $reserveEntryId = null;
            if ($p['statutory_reserve_minor'] > 0) {
                $reserveEntryId = JournalService::post(
                    $tenantId,
                    $periodEnd,
                    sprintf(
                        'Year-end close %d: statutory reserve (%d%% of net surplus)',
                        $year,
                        $p['reserve_pct']
                    ),
                    'statutory_reserve',
                    $year,
                    [
                        ['account_code' => self::ACC_RETAINED_EARNINGS, 'debit' => $p['statutory_reserve_minor']],
                        ['account_code' => self::ACC_STATUTORY_RESERVE, 'credit' => $p['statutory_reserve_minor']],
                    ],
                    $userId
                );
            }

            Database::raw(
                'INSERT INTO financial_year_closes
                    (tenant_id, uuid, financial_year, period_start, period_end,
                     total_income_minor, total_expense_minor, net_surplus_minor,
                     statutory_reserve_minor, retained_minor,
                     closing_journal_entry_id, reserve_journal_entry_id, closed_by)
                 VALUES (:tid, :uuid, :yr, :ps, :pe, :inc, :exp, :net, :res, :ret, :cje, :rje, :by)',
                [
                    'tid' => $tenantId,
                    'uuid' => Uuid::v4(),
                    'yr' => $year,
                    'ps' => $p['period_start'],
                    'pe' => $p['period_end'],
                    'inc' => $p['income_minor'],
                    'exp' => $p['expense_minor'],
                    'net' => $p['net_surplus_minor'],
                    'res' => $p['statutory_reserve_minor'],
                    'ret' => $p['retained_minor'],
                    'cje' => $closingEntryId,
                    'rje' => $reserveEntryId,
                    'by' => $userId,
                ]
            );

            return [
                'close_id' => (int) Database::raw('SELECT LAST_INSERT_ID() AS id')->fetch()['id'],
                'net_surplus_minor' => $p['net_surplus_minor'],
                'statutory_reserve_minor' => $p['statutory_reserve_minor'],
                'retained_minor' => $p['retained_minor'],
            ];
        });
    }

    /**
     * The reserve percentage for this SACCO, floored at the statutory minimum.
     * A by-law may set a HIGHER reserve; none may set a lower one.
     */
    public static function reservePct(int $tenantId): int
    {
        $tenant = TenantContext::current();
        $pct = (int) $tenant->setting('statutory_reserve_pct', (string) self::DEFAULT_RESERVE_PCT);

        return max(self::MIN_RESERVE_PCT, min(100, $pct));
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function closeFor(int $tenantId, int $year): ?array
    {
        $row = Database::raw(
            'SELECT * FROM financial_year_closes WHERE tenant_id = :tid AND financial_year = :yr',
            ['tid' => $tenantId, 'yr' => $year]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * The last financial year that has been closed, or null if none has.
     * Anything dated on or before that year-end sits in a CLOSED period.
     */
    public static function lastClosedYear(int $tenantId): ?int
    {
        $row = Database::raw(
            'SELECT MAX(financial_year) AS y FROM financial_year_closes WHERE tenant_id = :tid',
            ['tid' => $tenantId]
        )->fetch();

        return ($row === false || $row['y'] === null) ? null : (int) $row['y'];
    }

    /**
     * The earliest year that has trading activity but has not been closed, before
     * the year we are about to close. Used to force closes to happen in order.
     */
    private static function earliestUnclosedYearBefore(int $tenantId, int $year): ?int
    {
        $row = Database::raw(
            "SELECT MIN(YEAR(je.entry_date)) AS y
             FROM journal_entries je
             JOIN journal_entry_lines jel ON jel.journal_entry_id = je.id
             JOIN chart_of_accounts coa ON coa.id = jel.account_id AND coa.tenant_id = je.tenant_id
             WHERE je.tenant_id = :tid
               AND coa.account_type IN ('income', 'expense')
               AND YEAR(je.entry_date) < :yr
               AND YEAR(je.entry_date) NOT IN (
                   SELECT financial_year FROM financial_year_closes WHERE tenant_id = :tid2
               )",
            ['tid' => $tenantId, 'yr' => $year, 'tid2' => $tenantId]
        )->fetch();

        return ($row === false || $row['y'] === null) ? null : (int) $row['y'];
    }

    /**
     * Every year that HAS trading activity, with whether it has been closed.
     * Drives the year-end page.
     *
     * @return list<array{year:int, closed:bool, closed_at:?string, net_surplus_minor:?int}>
     */
    public static function years(int $tenantId): array
    {
        $rows = Database::raw(
            "SELECT YEAR(je.entry_date) AS y,
                    fyc.closed_at, fyc.net_surplus_minor
             FROM journal_entries je
             JOIN journal_entry_lines jel ON jel.journal_entry_id = je.id
             JOIN chart_of_accounts coa ON coa.id = jel.account_id AND coa.tenant_id = je.tenant_id
             LEFT JOIN financial_year_closes fyc
                    ON fyc.tenant_id = je.tenant_id AND fyc.financial_year = YEAR(je.entry_date)
             WHERE je.tenant_id = :tid
               AND coa.account_type IN ('income', 'expense')
             GROUP BY YEAR(je.entry_date)
             ORDER BY y DESC",
            ['tid' => $tenantId]
        )->fetchAll();

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'year' => (int) $r['y'],
                'closed' => $r['closed_at'] !== null,
                'closed_at' => $r['closed_at'] !== null ? (string) $r['closed_at'] : null,
                'net_surplus_minor' => $r['net_surplus_minor'] !== null ? (int) $r['net_surplus_minor'] : null,
            ];
        }

        return $out;
    }
}
