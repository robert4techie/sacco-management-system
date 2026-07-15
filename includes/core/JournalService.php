<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * JournalService
 *
 * The one place journal entries are written, and the guardian of the
 * double-entry invariant: an entry exists only if its debits and credits
 * are equal to the minor unit. A silently unbalanced ledger is worse than
 * no ledger, so post() rejects anything that doesn't balance rather than
 * trusting callers to get it right.
 *
 * Auto-posting from operations (deposits, disbursements, repayments, share
 * purchases) calls post() from INSIDE the operation's own transaction, so
 * the journal entry and the operational change commit together or roll back
 * together — the ledger can never diverge from the business data. The
 * transaction depth counter in Database makes this nesting safe.
 *
 * Standard "system" accounts are resolved by their code (unique per tenant),
 * so the mapping from a business event to its accounts is stable and
 * explicit. If a required system account is missing, posting fails loudly —
 * a SACCO taking money without its chart of accounts configured is a
 * misconfiguration to fix, not to paper over.
 */
final class JournalService
{
    // Stable codes for the standard SACCO accounts operations post to.
    public const ACC_CASH = '1010';
    public const ACC_BANK = '1020';
    public const ACC_LOANS_RECEIVABLE = '1200';
    public const ACC_INTEREST_RECEIVABLE = '1210';
    public const ACC_MEMBER_SAVINGS = '2010';
    public const ACC_SHARE_CAPITAL = '3010';
    public const ACC_INTEREST_INCOME = '4010';
    public const ACC_PROCESSING_FEES = '4020';
    public const ACC_MEMBERSHIP_FEES = '4030';
    public const ACC_OTHER_INCOME = '4090';

    /**
     * Posts a balanced journal entry.
     *
     * @param array<int, array{account_code?:string, account_id?:int, debit?:int, credit?:int}> $lines
     *        Each line names an account (by code or id) and exactly one of a
     *        positive debit or credit. At least two lines are required.
     * @return int the new journal_entries id
     *
     * @throws RuntimeException if the entry does not balance, a line is
     *         malformed, or a referenced account can't be resolved.
     */
    public static function post(
        int $tenantId,
        string $entryDate,
        ?string $memo,
        ?string $sourceType,
        ?int $sourceId,
        array $lines,
        int $createdByUserId
    ): int {
        if (count($lines) < 2) {
            throw new RuntimeException('A journal entry needs at least two lines.');
        }

        // ---- THE CLOSED-PERIOD LOCK -----------------------------------------
        // Once a financial year has been closed, NOTHING may be posted into it
        // again.
        //
        // A close empties the income and expense accounts into retained earnings.
        // If a 2025 expense could still be posted AFTER 2025 was closed, it would
        // land in an account the close had already emptied: it would never reach
        // retained earnings, the 2025 income statement would silently change after
        // the fact, and the trial balance would stop agreeing with the close. Every
        // report anyone had already printed and signed would quietly become wrong.
        //
        // A close that does not lock the period is not a close at all.
        //
        // The close's OWN postings are exempt — they are dated inside the year by
        // definition, and they are what does the closing.
        if (!in_array($sourceType, ['year_end_close', 'statutory_reserve'], true)) {
            $lastClosed = YearEndService::lastClosedYear($tenantId);
            if ($lastClosed !== null && $entryDate <= sprintf('%04d-12-31', $lastClosed)) {
                throw new RuntimeException(sprintf(
                    'The %d financial year is closed. Nothing can be posted into it — a closed year\'s '
                    . 'figures are final. Post this into the current year instead, or reverse it there.',
                    $lastClosed
                ));
            }
        }

        // Resolve and validate every line first, before writing anything.
        $resolved = [];
        $totalDebit = 0;
        $totalCredit = 0;

        foreach ($lines as $i => $line) {
            $debit = (int) ($line['debit'] ?? 0);
            $credit = (int) ($line['credit'] ?? 0);

            if ($debit < 0 || $credit < 0) {
                throw new RuntimeException('Journal line amounts cannot be negative.');
            }
            if (($debit === 0) === ($credit === 0)) {
                // Both zero, or both non-zero — a line must be exactly one-sided.
                throw new RuntimeException('Each journal line must have exactly one of a debit or a credit.');
            }

            // EVERY account must be proven to belong to THIS tenant before a line
            // is written against it.
            //
            // Previously an account_id passed in by a caller was trusted as-is and
            // only a lookup BY CODE was tenant-checked. A manual journal posts
            // account_id straight from a form, so a crafted request could write a
            // line in our tenant's ledger pointing at ANOTHER TENANT'S account. Two
            // things then happened, both proven: the reports (which join on
            // coa.tenant_id = jel.tenant_id) silently dropped that line, leaving a
            // one-sided entry that flipped the trial balance to "does not balance";
            // and the journal page, which joined without a tenant check, printed the
            // other tenant's account name straight onto our screen.
            //
            // Validating here rather than in the action protects every caller —
            // loans, savings, shares, dividends and any future one — not just the
            // form that happened to expose it.
            $accountId = isset($line['account_id'])
                ? self::assertAccountBelongsToTenant($tenantId, (int) $line['account_id'])
                : self::accountIdByCode($tenantId, (string) ($line['account_code'] ?? ''));

            $resolved[] = ['account_id' => $accountId, 'debit' => $debit, 'credit' => $credit];
            $totalDebit += $debit;
            $totalCredit += $credit;
        }

        if ($totalDebit !== $totalCredit) {
            throw new RuntimeException(sprintf(
                'Journal entry does not balance: debits %d vs credits %d (minor units).',
                $totalDebit,
                $totalCredit
            ));
        }

        Database::beginTransaction();
        try {
            $uuid = Uuid::v4();
            Database::raw(
                'INSERT INTO journal_entries
                    (tenant_id, uuid, entry_date, memo, source_type, source_id, created_by)
                 VALUES (:tid, :uuid, :date, :memo, :stype, :sid, :by)',
                [
                    'tid' => $tenantId,
                    'uuid' => $uuid,
                    'date' => $entryDate,
                    'memo' => $memo,
                    'stype' => $sourceType,
                    'sid' => $sourceId,
                    'by' => $createdByUserId,
                ]
            );
            $journalId = (int) Database::connection()->lastInsertId();

            foreach ($resolved as $line) {
                Database::raw(
                    'INSERT INTO journal_entry_lines
                        (tenant_id, journal_entry_id, account_id, debit_minor, credit_minor)
                     VALUES (:tid, :jid, :aid, :debit, :credit)',
                    [
                        'tid' => $tenantId,
                        'jid' => $journalId,
                        'aid' => $line['account_id'],
                        'debit' => $line['debit'],
                        'credit' => $line['credit'],
                    ]
                );
            }

            Database::commit();
            return $journalId;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * Confirms an account id exists, is active, and belongs to this tenant.
     * Returns the id so it can be used inline. Throws otherwise — a journal line
     * pointing at an account we cannot vouch for is never written.
     */
    private static function assertAccountBelongsToTenant(int $tenantId, int $accountId): int
    {
        if ($accountId <= 0) {
            throw new RuntimeException('Every journal line must specify an account.');
        }

        $row = Database::raw(
            "SELECT id FROM chart_of_accounts
             WHERE id = :aid AND tenant_id = :tid AND status = 'active' LIMIT 1",
            ['aid' => $accountId, 'tid' => $tenantId]
        )->fetch();

        if ($row === false) {
            // Deliberately vague: whether the account exists elsewhere is not
            // something this tenant is entitled to learn.
            throw new RuntimeException('That account is not available in this chart of accounts.');
        }

        return $accountId;
    }

    /**
     * Resolves a system/account code to its id for this tenant. Throws if
     * the account doesn't exist — auto-posting must not silently skip a leg.
     */
    public static function accountIdByCode(int $tenantId, string $code): int
    {
        if ($code === '') {
            throw new RuntimeException('No account code supplied for a journal line.');
        }

        $row = Database::raw(
            'SELECT id FROM chart_of_accounts WHERE tenant_id = :tid AND code = :code AND status = :active LIMIT 1',
            ['tid' => $tenantId, 'code' => $code, 'active' => 'active']
        )->fetch();

        if ($row === false) {
            throw new RuntimeException("Required ledger account {$code} is not configured. Set up the chart of accounts.");
        }

        return (int) $row['id'];
    }

    /**
     * The signed balance of one account, in minor units, following its
     * normal balance: assets and expenses are debit-normal (debits raise
     * them); liabilities, equity, and income are credit-normal. Returned as
     * a positive number when the account carries its normal balance.
     */
    /**
     * The balance of an account, looked up by its code, on its normal side.
     *
     * Used before paying money out: crediting Cash for more than Cash holds would
     * drive the account negative, and a till containing minus 200,000 shillings is
     * not a thing that can exist. Throws if the code is not a real account of this
     * tenant — accountIdByCode enforces that.
     */
    public static function accountBalanceByCode(int $tenantId, string $code): int
    {
        return self::accountBalanceMinor($tenantId, self::accountIdByCode($tenantId, $code));
    }

    public static function accountBalanceMinor(int $tenantId, int $accountId): int
    {
        $row = Database::raw(
            'SELECT coa.account_type,
                    COALESCE(SUM(jel.debit_minor), 0) AS debits,
                    COALESCE(SUM(jel.credit_minor), 0) AS credits
             FROM chart_of_accounts coa
             LEFT JOIN journal_entry_lines jel ON jel.account_id = coa.id AND jel.tenant_id = coa.tenant_id
             WHERE coa.id = :aid AND coa.tenant_id = :tid
             GROUP BY coa.id, coa.account_type',
            ['aid' => $accountId, 'tid' => $tenantId]
        )->fetch();

        if ($row === false) {
            return 0;
        }

        $debits = (int) $row['debits'];
        $credits = (int) $row['credits'];

        return self::isDebitNormal($row['account_type'])
            ? $debits - $credits
            : $credits - $debits;
    }

    public static function isDebitNormal(string $accountType): bool
    {
        return in_array($accountType, ['asset', 'expense'], true);
    }
}
