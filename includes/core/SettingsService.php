<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * The rules that govern the SACCO's configuration.
 *
 * These are not preferences. Several of them silently re-interpret history if changed
 * at the wrong moment, and the damage is invisible — no error, no crash, just reports
 * that quietly stop agreeing with the books. So each one is guarded.
 */
final class SettingsService
{
    /** Uganda's legal minimum. A SACCO's by-laws may set MORE, never less. */
    public const MIN_RESERVE_PCT = 10;

    public const MONTHS = [
        1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
        5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
        9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
    ];

    /**
     * Has this SACCO ever closed a financial year?
     *
     * Once a year is closed, its boundaries are baked into the ledger: the closing
     * entries are dated to a specific year-end, and the closed-period lock refuses
     * postings on or before it. Moving the start month afterwards would re-cut those
     * twelve months around entries that have already been closed against the old
     * boundary. The trial balance would still add up — but the income statement for
     * every closed year would silently change, after being signed.
     */
    public static function hasClosedYear(int $tenantId): bool
    {
        $row = Database::raw(
            'SELECT COUNT(*) AS c FROM financial_year_closes WHERE tenant_id = :tid',
            ['tid' => $tenantId]
        )->fetch();

        return (int) $row['c'] > 0;
    }

    /**
     * Has any money been recorded at all?
     *
     * The currency is the unit every stored amount is expressed in. Amounts are held as
     * integer minor units — 500000 means 5,000.00 shillings. Change the currency after
     * transactions exist and NOT ONE stored number changes: the SACCO's 5,000 shillings
     * silently becomes 5,000 of something else. Nothing is converted, because there is
     * nothing to convert — the amounts were never labelled.
     *
     * So the currency is fixed at the moment the first entry is posted.
     */
    public static function hasTransactions(int $tenantId): bool
    {
        $row = Database::raw(
            'SELECT COUNT(*) AS c FROM journal_entries WHERE tenant_id = :tid',
            ['tid' => $tenantId]
        )->fetch();

        return (int) $row['c'] > 0;
    }

    /**
     * The financial year start month, guarded.
     */
    public static function assertCanChangeFinancialYear(int $tenantId, int $newMonth, int $currentMonth): void
    {
        if (!isset(self::MONTHS[$newMonth])) {
            throw new RuntimeException('Choose a valid month.');
        }

        if ($newMonth === $currentMonth) {
            return;
        }

        if (self::hasClosedYear($tenantId)) {
            throw new RuntimeException(
                'This SACCO has already closed at least one financial year, so the year start month can no longer '
                . 'be changed. Those closing entries are dated to the old year-end and the ledger is locked against '
                . 'them. Re-cutting the year around them would silently change the income statement of every year '
                . 'you have already closed and signed.'
            );
        }
    }

    /**
     * The statutory reserve percentage, guarded.
     */
    public static function assertValidReservePct(int $pct): void
    {
        if ($pct < self::MIN_RESERVE_PCT) {
            throw new RuntimeException(
                'The statutory reserve cannot be set below ' . self::MIN_RESERVE_PCT . '%. That is the legal minimum '
                . 'for a Ugandan SACCO, and it is not a figure the board or the members can vote to reduce. The '
                . 'reserve is the members\' own buffer against future losses.'
            );
        }

        if ($pct > 100) {
            throw new RuntimeException('The statutory reserve cannot exceed 100% of the surplus.');
        }
    }

    /**
     * The currency, guarded.
     */
    public static function assertCanChangeCurrency(int $tenantId, string $newCode, string $currentCode): void
    {
        if (!preg_match('/^[A-Z]{3}$/', $newCode)) {
            throw new RuntimeException('A currency code is three letters, like UGX or KES.');
        }

        if ($newCode === $currentCode) {
            return;
        }

        if (self::hasTransactions($tenantId)) {
            throw new RuntimeException(
                'This SACCO has already recorded transactions, so the currency can no longer be changed. Every amount '
                . 'in the ledger is stored as a plain number — nothing records which currency it was. Switching now '
                . 'would not convert a single figure; it would simply relabel every historical balance as a different '
                . 'currency, and the members\' savings would be misstated.'
            );
        }
    }

    /**
     * Everything the settings screen needs, resolved and typed.
     *
     * @return array<string, mixed>
     */
    public static function current(TenantContext $tenant): array
    {
        return [
            'financial_year_start_month' => (int) $tenant->setting('financial_year_start_month', 1),
            'statutory_reserve_pct' => (int) $tenant->setting('statutory_reserve_pct', self::MIN_RESERVE_PCT),
            'currency_code' => (string) $tenant->setting('currency_code', 'UGX'),
            'currency_minor_units' => (int) $tenant->setting('currency_minor_units', 2),
            'member_email_enabled' => self::boolSetting($tenant, 'member_email_enabled'),
            'member_sms_enabled' => self::boolSetting($tenant, 'member_sms_enabled'),
            'loan_notification_emails' => LoanNotifier::recipients($tenant),
        ];
    }

    /**
     * A tenant boolean, defaulting to ON when unset — matching MemberNotifier, which
     * treats an absent setting as enabled.
     */
    public static function boolSetting(TenantContext $tenant, string $key): bool
    {
        $value = $tenant->setting($key, true);

        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return !in_array(strtolower($value), ['0', 'false', 'no', 'off', ''], true);
        }

        return (bool) $value;
    }

    /**
     * Is an SMS gateway actually configured on this server?
     *
     * Without one, SmsSender only writes "would have sent" to the log. Letting an admin
     * switch SMS on while nothing can send it would be a promise the system cannot keep
     * — the member simply never hears anything, and nobody knows why.
     */
    public static function smsProviderConfigured(): bool
    {
        return trim((string) ($_ENV['SMS_PROVIDER'] ?? '')) !== '';
    }
}
