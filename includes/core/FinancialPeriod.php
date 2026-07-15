<?php

declare(strict_types=1);

namespace App\Core;

/**
 * FinancialPeriod
 *
 * Everything the accounting statements need in order to talk about TIME.
 *
 * Financial statements are meaningless without a period attached. A balance
 * sheet is a photograph — it is always "as at" a single date. An income
 * statement is a video — it is always "for the period from X to Y". Reports that
 * silently mean "everything ever recorded, up to this instant" cannot be taken to
 * an AGM, handed to an auditor, or filed with a regulator, because nobody can say
 * what they actually cover.
 *
 * The financial year start month is a TENANT SETTING (financial_year_start_month,
 * 1-12, defaulting to January) rather than a constant, because SACCOs do differ —
 * a July-June year is common — and changing it should never mean changing code.
 */
final class FinancialPeriod
{
    /**
     * The month (1-12) the tenant's financial year begins in.
     */
    public static function startMonth(TenantContext $tenant): int
    {
        $month = (int) $tenant->setting('financial_year_start_month', 1);

        // A nonsense setting must not be allowed to produce nonsense accounts.
        return ($month >= 1 && $month <= 12) ? $month : 1;
    }

    /**
     * First day of the financial year that $onDate falls inside (Y-m-d).
     *
     * With a January start this is simply 1 January of that year. With, say, a
     * July start, a date in March 2026 belongs to the year that opened in
     * July 2025 — which is exactly the trap this method exists to avoid.
     */
    public static function yearStart(TenantContext $tenant, string $onDate): string
    {
        $startMonth = self::startMonth($tenant);
        $ts = strtotime($onDate) ?: time();
        $year = (int) date('Y', $ts);
        $month = (int) date('n', $ts);

        if ($month < $startMonth) {
            $year--;
        }

        return sprintf('%04d-%02d-01', $year, $startMonth);
    }

    /**
     * Last day of the financial year that $onDate falls inside (Y-m-d).
     */
    public static function yearEnd(TenantContext $tenant, string $onDate): string
    {
        $start = self::yearStart($tenant, $onDate);
        return date('Y-m-d', strtotime($start . ' +1 year -1 day'));
    }

    /**
     * A human label for the financial year containing $onDate, e.g.
     * "year ended 31 Dec 2026", or "year ended 30 Jun 2027" for a July start.
     */
    public static function yearLabel(TenantContext $tenant, string $onDate): string
    {
        return 'year ended ' . date('j M Y', strtotime(self::yearEnd($tenant, $onDate)));
    }

    /**
     * Validates a Y-m-d string as a REAL date, not merely digits in the right
     * shape. '2026-99-99' matches the usual regex but is not a date; letting it
     * through returns an empty result set that looks like "no data" rather than
     * "bad input". Returns null if invalid.
     */
    public static function validDate(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y) ? $value : null;
    }

    /**
     * Resolves the "as at" date for a point-in-time statement (balance sheet,
     * trial balance) from request input, defaulting to today.
     *
     * A FUTURE date is refused and clamped back to today. A balance sheet dated
     * next year would quietly include nothing that hasn't happened yet and imply
     * a certainty about the future the ledger cannot possibly have.
     */
    public static function asAt(mixed $requested): string
    {
        $today = date('Y-m-d');
        $date = self::validDate($requested);

        if ($date === null || $date > $today) {
            return $today;
        }

        return $date;
    }

    /**
     * Resolves a [from, to] range for a period statement (income statement,
     * ledger, journal) from request input.
     *
     * Defaults to the current financial year to date — the range an accountant
     * actually wants nine times out of ten. A backwards range is swapped rather
     * than silently returning nothing, and 'to' is never allowed into the future.
     *
     * @return array{0: string, 1: string}
     */
    public static function range(TenantContext $tenant, mixed $from, mixed $to): array
    {
        $today = date('Y-m-d');

        $start = self::validDate($from) ?? self::yearStart($tenant, $today);
        $end = self::validDate($to) ?? $today;

        if ($end > $today) {
            $end = $today;
        }

        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        return [$start, $end];
    }
}
