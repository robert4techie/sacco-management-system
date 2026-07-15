<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Everything a brand-new SACCO needs in order to be USABLE on day one.
 *
 * WHY THIS EXISTS.
 * Creating a tenant used to insert the tenant row, an HQ branch, the roles, and a
 * first admin — and stop there. The chart of accounts existed only in seed_data.sql,
 * for KPAS. So every SACCO created through the platform started with:
 *
 *      chart of accounts:  0
 *      savings products:   0
 *      loan products:      0
 *
 * The SACCO was unusable from minute one. The first cashier to take a deposit hits a
 * ledger with no accounts in it; savings, loans, shares and fees all fail on the very
 * first transaction, because every one of them posts a double entry and there is
 * nothing to post to. You could sign in, and do nothing at all.
 *
 * A SACCO cannot open its doors without a general ledger, so provisioning gives it one.
 *
 * The accounts marked is_system are ones the CODE depends on by code (1010 Cash,
 * 2010 Member Savings, 4010 Interest Income, and so on). Those must never be
 * renumbered or deleted or the posting logic breaks. The rest the SACCO can adapt.
 *
 * The products are STARTERS, not commitments: sensible Ugandan defaults the board is
 * expected to edit to match their own by-laws. Giving them nothing would simply mean
 * the first person who tries to open a savings account cannot.
 */
final class TenantProvisioningService
{
    /**
     * The standard SACCO chart of accounts: [code, name, type, is_system].
     *
     * @return list<array{0: string, 1: string, 2: string, 3: int}>
     */
    public static function chartOfAccounts(): array
    {
        return [
            ['1010', 'Cash on Hand', 'asset', 1],
            ['1020', 'Bank Account', 'asset', 1],
            ['1200', 'Loans to Members', 'asset', 1],
            ['1210', 'Interest Receivable', 'asset', 1],
            ['1500', 'Fixed Assets', 'asset', 1],
            ['1510', 'Accumulated Depreciation', 'asset', 1],
            ['2010', 'Member Savings Deposits', 'liability', 1],
            ['2100', 'Interest Payable on Savings', 'liability', 1],
            ['2200', 'Accounts Payable', 'liability', 1],
            ['2300', 'Dividends Payable', 'liability', 1],
            ['3010', 'Member Share Capital', 'equity', 1],
            ['3100', 'Retained Earnings', 'equity', 1],
            ['3200', 'Statutory Reserve', 'equity', 1],
            ['3900', 'Opening Balance Equity', 'equity', 1],
            ['4010', 'Interest Income on Loans', 'income', 1],
            ['4020', 'Loan Processing Fees', 'income', 1],
            ['4030', 'Membership Fees', 'income', 1],
            ['4040', 'Fines and Penalties', 'income', 1],
            ['4050', 'Gain on Disposal of Assets', 'income', 1],
            ['4090', 'Other Income', 'income', 1],
            ['5010', 'Salaries and Wages', 'expense', 1],
            ['5020', 'Office and Administration', 'expense', 1],
            ['5030', 'Utilities', 'expense', 1],
            ['5040', 'Interest Expense on Savings', 'expense', 1],
            ['5050', 'Depreciation Expense', 'expense', 1],
            ['5060', 'Loss on Disposal of Assets', 'expense', 1],
            ['5090', 'Other Expenses', 'expense', 1],
        ];
    }

    /**
     * Seed the chart of accounts for a newly created tenant.
     *
     * The caller must already be inside a transaction. Provisioning is all-or-nothing:
     * a half-built SACCO — a tenant with a login but no ledger — is worse than no SACCO
     * at all, because someone can sign into it and try to start work.
     */
    public static function seedChartOfAccounts(int $tenantId): void
    {
        foreach (self::chartOfAccounts() as [$code, $name, $type, $isSystem]) {
            Database::raw(
                "INSERT INTO chart_of_accounts (tenant_id, code, name, account_type, status, is_system)
                 VALUES (:tid, :code, :name, :type, 'active', :sys)",
                [
                    'tid' => $tenantId,
                    'code' => $code,
                    'name' => $name,
                    'type' => $type,
                    'sys' => $isSystem,
                ]
            );
        }
    }

    /**
     * A starter savings product and a starter loan product.
     *
     * Rates are in BASIS POINTS (1% = 100 bps), so no floating point ever comes near
     * money. These are defaults to be edited, not rules to be obeyed.
     */
    public static function seedProducts(int $tenantId): void
    {
        // Ordinary savings: 5% a year, withdrawable at any time, no minimum balance.
        // The plainest possible product, so a SACCO offering nothing else can still
        // take a member's first deposit on its first day.
        Database::raw(
            "INSERT INTO savings_products
                (tenant_id, name, interest_rate_bps, min_balance_minor, withdrawal_rule, status, is_default)
             VALUES (:tid, 'Ordinary Savings', 500, 0, 'anytime', 'active', 1)",
            ['tid' => $tenantId]
        );

        // Ordinary loan: 24% a year on a REDUCING BALANCE, up to 24 months, guarantors
        // required. Reducing balance rather than flat because it is the honest method —
        // the member pays interest only on what they still owe.
        Database::raw(
            "INSERT INTO loan_products
                (tenant_id, name, interest_rate_bps, interest_method, max_amount_minor,
                 max_term_months, requires_guarantors, penalty_rate_bps, status)
             VALUES (:tid, 'Ordinary Loan', 2400, 'reducing_balance', 1000000000, 24, 1, 200, 'active')",
            ['tid' => $tenantId]
        );
    }

    /**
     * Refuse to hand over a SACCO that cannot record a transaction.
     *
     * Called at the end of provisioning, inside the transaction, so a failure rolls the
     * whole thing back rather than leaving a broken tenant someone can log into.
     */
    public static function assertUsable(int $tenantId): void
    {
        $accounts = (int) Database::raw(
            'SELECT COUNT(*) AS c FROM chart_of_accounts WHERE tenant_id = :tid',
            ['tid' => $tenantId]
        )->fetch()['c'];

        if ($accounts === 0) {
            throw new RuntimeException(
                'Provisioning failed: the SACCO has no chart of accounts, so it could not record a single transaction.'
            );
        }
    }
}
