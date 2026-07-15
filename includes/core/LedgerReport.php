<?php

declare(strict_types=1);

namespace App\Core;

/**
 * LedgerReport
 *
 * One place where every financial statement gets its numbers, so the balance
 * sheet, the trial balance, the income statement and the general ledger can never
 * quietly disagree with one another. If they each rolled their own SQL, they
 * would eventually drift, and a set of accounts that contradicts itself is worse
 * than no accounts at all.
 *
 * THE DATE FILTER IS THE SUBTLE PART. The period condition has to be applied when
 * deciding whether a LINE counts, not afterwards. The obvious-looking approach —
 *
 *     LEFT JOIN journal_entry_lines jel ON ...
 *     LEFT JOIN journal_entries je ON je.id = jel.journal_entry_id
 *                                 AND je.entry_date <= :as_at
 *
 * — is quietly wrong: a line whose entry falls outside the period still survives
 * the join (with NULLs on the je side) and its amount is still picked up by
 * SUM(jel.debit_minor). The result is a report that ignores its own date filter
 * while looking entirely convincing. The condition therefore lives in an EXISTS
 * against the entry, so an out-of-period line contributes nothing at all.
 *
 * Accounts with no movement are deliberately KEPT (LEFT JOIN, not INNER), because
 * "this account exists and its balance is nil" is information; silently omitting
 * it is not the same statement.
 */
final class LedgerReport
{
    /**
     * Per-account debit and credit totals.
     *
     * @param string|null $from Inclusive start (Y-m-d). NULL = since inception,
     *                          which is what a balance sheet or trial balance
     *                          wants: they are cumulative up to a point in time.
     * @param string      $to   Inclusive end (Y-m-d).
     *
     * @return list<array{id:int, code:string, name:string, account_type:string, debits:int, credits:int}>
     */
    public static function balances(int $tenantId, ?string $from, string $to): array
    {
        // A NULL "from" means "since inception". It is expressed as a floor date
        // rather than a NULL bind, because the obvious `(:from IS NULL OR ...)`
        // needs the same named placeholder in two positions, and PDO will not bind
        // one named placeholder twice — SQLSTATE[HY093]. Distinct placeholders (or,
        // as here, no second use at all) are the only way.
        $fromDate = $from ?? '1000-01-01';

        $rows = Database::scoped(
            'SELECT coa.id, coa.code, coa.name, coa.account_type,
                    COALESCE(SUM(jel.debit_minor), 0)  AS debits,
                    COALESCE(SUM(jel.credit_minor), 0) AS credits
             FROM chart_of_accounts coa
             LEFT JOIN journal_entry_lines jel
                    ON jel.account_id = coa.id
                   AND jel.tenant_id  = coa.tenant_id
                   AND EXISTS (
                        SELECT 1 FROM journal_entries je
                         WHERE je.id = jel.journal_entry_id
                           AND je.entry_date <= :to_date
                           AND je.entry_date >= :from_date
                   )
             WHERE coa.{tenant_scope}
             GROUP BY coa.id, coa.code, coa.name, coa.account_type
             ORDER BY coa.code',
            ['to_date' => $to, 'from_date' => $fromDate]
        )->fetchAll();

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'code' => (string) $r['code'],
            'name' => (string) $r['name'],
            'account_type' => (string) $r['account_type'],
            'debits' => (int) $r['debits'],
            'credits' => (int) $r['credits'],
        ], $rows);
    }

    /**
     * An account's balance expressed on its NORMAL side: positive when the
     * account carries the balance you would expect it to.
     *
     * Assets and expenses are debit-normal; liabilities, equity and income are
     * credit-normal. Presenting a credit-normal account as debits-minus-credits
     * would show every liability the SACCO owes as a negative number, which is
     * technically true and completely unreadable.
     */
    public static function normalBalance(string $accountType, int $debits, int $credits): int
    {
        return JournalService::isDebitNormal($accountType)
            ? $debits - $credits
            : $credits - $debits;
    }

    /**
     * Everything that hit one account inside a period, oldest first — the raw
     * material of a general ledger page.
     *
     * @return list<array<string,mixed>>
     */
    public static function accountLines(int $tenantId, int $accountId, string $from, string $to): array
    {
        return Database::scoped(
            'SELECT je.entry_date, je.uuid AS entry_uuid, je.memo, je.source_type,
                    jel.debit_minor, jel.credit_minor
             FROM journal_entry_lines jel
             JOIN journal_entries je ON je.id = jel.journal_entry_id
             WHERE jel.account_id = :aid
               AND je.entry_date >= :from_date
               AND je.entry_date <= :to_date
               AND jel.{tenant_scope}
             ORDER BY je.entry_date ASC, je.id ASC, jel.id ASC',
            ['aid' => $accountId, 'from_date' => $from, 'to_date' => $to]
        )->fetchAll();
    }

    /**
     * The account's balance the moment BEFORE the period opens — the "brought
     * forward" figure.
     *
     * A ledger page without an opening balance is unusable: the running balance
     * would start from zero mid-history and every figure in the column would be
     * wrong. This is why the ledger cannot simply filter lines by date and total
     * them.
     */
    public static function openingBalance(int $tenantId, int $accountId, string $accountType, string $before): int
    {
        $row = Database::scoped(
            'SELECT COALESCE(SUM(jel.debit_minor), 0)  AS debits,
                    COALESCE(SUM(jel.credit_minor), 0) AS credits
             FROM journal_entry_lines jel
             JOIN journal_entries je ON je.id = jel.journal_entry_id
             WHERE jel.account_id = :aid
               AND je.entry_date < :before_date
               AND jel.{tenant_scope}',
            ['aid' => $accountId, 'before_date' => $before]
        )->fetch();

        if ($row === false) {
            return 0;
        }

        return self::normalBalance($accountType, (int) $row['debits'], (int) $row['credits']);
    }
}
