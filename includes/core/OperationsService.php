<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * OperationsService
 *
 * The GL-posting logic for operating expenses, other income, and fixed-asset
 * acquisition and depreciation. Each of these is a real money movement, so it
 * posts a balanced journal through JournalService inside the same transaction
 * as the operational write — the ledger can never drift from the records.
 *
 * Mappings:
 *   - Expense paid   : Dr <expense account>        Cr Cash/Bank
 *   - Income received: Dr Cash/Bank                Cr <income account>
 *   - Asset acquired : Dr Fixed Assets             Cr Cash/Bank
 *   - Depreciation   : Dr Depreciation Expense     Cr Accumulated Depreciation
 */
final class OperationsService
{
    private const ACC_FIXED_ASSETS = '1500';
    private const ACC_ACCUM_DEPRECIATION = '1510';
    private const ACC_DEPRECIATION_EXPENSE = '5050';
    private const ACC_DISPOSAL_GAIN = '4050';
    private const ACC_DISPOSAL_LOSS = '5060';

    private static function fundingAccountCode(string $source): string
    {
        return $source === 'bank' ? JournalService::ACC_BANK : JournalService::ACC_CASH;
    }

    /**
     * Posts an approved expense to the ledger and marks it paid. Returns the
     * journal entry id. Dr <expense account>, Cr Cash/Bank.
     */
    public static function postExpensePayment(
        int $tenantId,
        int $expenseId,
        string $expenseAccountCode,
        int $amountMinor,
        string $paidFrom,
        int $userId,
        ?string $memo,
        ?string $incurredOn = null
    ): int {
        if ($amountMinor <= 0) {
            throw new RuntimeException('Expense amount must be positive.');
        }

        // The expense belongs to the period in which it was INCURRED, not the day
        // somebody got round to approving it.
        //
        // This used to post on date('Y-m-d') — approval day. So an expense incurred
        // in April and approved in July was reported as a July expense: April's
        // income statement understated its costs and July's overstated them, and
        // both were wrong while balancing perfectly. That is accrual accounting's
        // whole point — you record a cost when you incur it.
        //
        // Falls back to today when no date is given, so older callers still work.
        $entryDate = $incurredOn ?? date('Y-m-d');

        return Database::transactional(function () use (
            $tenantId, $expenseId, $expenseAccountCode, $amountMinor, $paidFrom, $userId, $memo, $entryDate
        ) {
            $journalId = JournalService::post(
                $tenantId,
                $entryDate,
                $memo ?? 'Expense',
                'expense',
                $expenseId,
                [
                    ['account_code' => $expenseAccountCode, 'debit' => $amountMinor],
                    ['account_code' => self::fundingAccountCode($paidFrom), 'credit' => $amountMinor],
                ],
                $userId
            );

            Database::raw(
                "UPDATE expenses SET status = 'paid', journal_entry_id = :jid WHERE id = :id AND tenant_id = :tid",
                ['jid' => $journalId, 'id' => $expenseId, 'tid' => $tenantId]
            );

            return $journalId;
        });
    }

    /**
     * Records other income and posts it: Dr Cash/Bank, Cr <income account>.
     * Returns [income_id, journal_entry_id].
     *
     * @return array{income_id:int, journal_entry_id:int}
     */
    /**
     * Corrects a previously recorded income entry.
     *
     * A POSTED LEDGER ENTRY IS NEVER EDITED. If a journal entry could be altered
     * after the fact, last month's balance sheet would silently change, an auditor
     * could never trust a figure, and there would be no evidence that a mistake
     * had ever been made. Immutability is the whole reason the ledger is worth
     * keeping.
     *
     * So a correction does what every real accounting system does:
     *
     *   1. REVERSE the original with an equal and opposite entry
     *        Dr <income account>   Cr Cash/Bank      (the exact mirror of the original)
     *      dated on the ORIGINAL received_on, so the period it landed in nets back
     *      to zero and prior-period reports are left exactly as they were.
     *
     *   2. POST the corrected figures as a NEW entry, on its own date.
     *
     * The net effect on the accounts is identical to an edit. The difference is
     * that the error and its correction both remain visible.
     *
     * @return array{income_id:int, journal_entry_id:int, reversal_journal_entry_id:int}
     */
    public static function correctIncome(
        int $tenantId,
        int $incomeId,
        string $category,
        string $incomeAccountCode,
        int $amountMinor,
        string $receivedInto,
        string $receivedOn,
        ?string $description,
        string $reason,
        int $userId
    ): array {
        if ($amountMinor <= 0) {
            throw new RuntimeException('Income amount must be positive.');
        }
        if (trim($reason) === '') {
            throw new RuntimeException('A reason is required. A change to the books with no explanation is not a correction.');
        }

        return Database::transactional(function () use (
            $tenantId, $incomeId, $category, $incomeAccountCode, $amountMinor,
            $receivedInto, $receivedOn, $description, $reason, $userId
        ) {
            $reversalId = self::reverseIncomeInternal($tenantId, $incomeId, $reason, $userId, 'corrected');

            // Post the corrected figures as a fresh record and a fresh entry.
            $new = self::recordIncome(
                $tenantId,
                $category,
                $incomeAccountCode,
                $amountMinor,
                $receivedInto,
                $receivedOn,
                $description,
                $userId
            );

            // Link the two together in both directions, so either record leads to
            // the other. A correction nobody can trace is not much of an audit trail.
            Database::raw(
                'UPDATE income_records SET replaces_id = :old WHERE id = :new AND tenant_id = :tid',
                ['old' => $incomeId, 'new' => $new['income_id'], 'tid' => $tenantId]
            );
            Database::raw(
                'UPDATE income_records SET replaced_by_id = :new WHERE id = :old AND tenant_id = :tid',
                ['new' => $new['income_id'], 'old' => $incomeId, 'tid' => $tenantId]
            );

            return [
                'income_id' => $new['income_id'],
                'journal_entry_id' => $new['journal_entry_id'],
                'reversal_journal_entry_id' => $reversalId,
            ];
        });
    }

    /**
     * Reverses a recorded income entry outright — for income recorded that never
     * actually happened. Same mechanism as a correction, with nothing posted in its
     * place.
     */
    public static function reverseIncome(int $tenantId, int $incomeId, string $reason, int $userId): int
    {
        if (trim($reason) === '') {
            throw new RuntimeException('A reason is required to reverse an entry.');
        }

        return Database::transactional(
            static fn (): int => self::reverseIncomeInternal($tenantId, $incomeId, $reason, $userId, 'reversed')
        );
    }

    /**
     * The shared reversal step. Locks the record, refuses to touch anything that
     * has already been reversed or corrected (reversing a reversal would double the
     * cancellation and corrupt the very accounts it claims to be fixing), and posts
     * the exact mirror of the original entry.
     *
     * @param 'corrected'|'reversed' $newStatus
     */
    private static function reverseIncomeInternal(
        int $tenantId,
        int $incomeId,
        string $reason,
        int $userId,
        string $newStatus
    ): int {
        // FOR UPDATE: two people clicking "correct" at the same moment must not both
        // post a reversal. The row is held until this transaction finishes.
        $row = Database::raw(
            'SELECT id, category, amount_minor, received_into, received_on, status
             FROM income_records
             WHERE id = :id AND tenant_id = :tid
             FOR UPDATE',
            ['id' => $incomeId, 'tid' => $tenantId]
        )->fetch();

        if ($row === false) {
            throw new RuntimeException('That income record does not exist.');
        }
        if ($row['status'] !== 'posted') {
            throw new RuntimeException('This entry has already been ' . $row['status'] . '. It cannot be changed again.');
        }

        $amountMinor = (int) $row['amount_minor'];
        $accountCode = self::incomeAccountCodeFor((string) $row['category']);

        // The exact mirror of the original posting, dated on the ORIGINAL date so
        // the period it hit nets back to zero and previously published reports are
        // left untouched.
        $reversalId = JournalService::post(
            $tenantId,
            (string) $row['received_on'],
            'Reversal: ' . $reason,
            'income_reversal',
            $incomeId,
            [
                ['account_code' => $accountCode, 'debit' => $amountMinor],
                ['account_code' => self::fundingAccountCode((string) $row['received_into']), 'credit' => $amountMinor],
            ],
            $userId
        );

        Database::raw(
            'UPDATE income_records
                SET status = :status, reversal_journal_entry_id = :jid,
                    reversed_by = :by, reversed_at = NOW(), reversal_reason = :reason
              WHERE id = :id AND tenant_id = :tid AND status = \'posted\'',
            [
                'status' => $newStatus, 'jid' => $reversalId, 'by' => $userId,
                'reason' => $reason, 'id' => $incomeId, 'tid' => $tenantId,
            ]
        );

        return $reversalId;
    }

    /**
     * The single source of truth for which GL account each income category posts
     * to. It lived in the action before, which meant a reversal had no way to know
     * where the original had gone — and a reversal that credits the wrong account
     * does not reverse anything, it just makes two errors.
     *
     * Note 'interest_income' (4010) is deliberately absent: interest is posted
     * automatically by the loan module as repayments come in. Letting someone record
     * it by hand here would count the same income twice.
     */
    public static function incomeAccountCodeFor(string $category): string
    {
        return match ($category) {
            'membership_fee' => '4030',
            'loan_processing_fee' => '4020',
            'fine' => '4040',
            'other' => '4090',
            default => throw new RuntimeException('Unknown income category: ' . $category),
        };
    }

    public static function recordIncome(
        int $tenantId,
        string $category,
        string $incomeAccountCode,
        int $amountMinor,
        string $receivedInto,
        string $receivedOn,
        ?string $description,
        int $userId
    ): array {
        if ($amountMinor <= 0) {
            throw new RuntimeException('Income amount must be positive.');
        }

        return Database::transactional(function () use (
            $tenantId, $category, $incomeAccountCode, $amountMinor, $receivedInto, $receivedOn, $description, $userId
        ) {
            $uuid = Uuid::v4();
            Database::raw(
                "INSERT INTO income_records
                    (tenant_id, uuid, category, amount_minor, received_into, description, received_on, recorded_by)
                 VALUES (:tid, :uuid, :cat, :amount, :into, :desc, :on, :by)",
                [
                    'tid' => $tenantId, 'uuid' => $uuid, 'cat' => $category, 'amount' => $amountMinor,
                    'into' => $receivedInto, 'desc' => $description, 'on' => $receivedOn, 'by' => $userId,
                ]
            );
            $incomeId = (int) Database::connection()->lastInsertId();

            $journalId = JournalService::post(
                $tenantId,
                $receivedOn,
                $description ?? 'Income',
                'income',
                $incomeId,
                [
                    ['account_code' => self::fundingAccountCode($receivedInto), 'debit' => $amountMinor],
                    ['account_code' => $incomeAccountCode, 'credit' => $amountMinor],
                ],
                $userId
            );

            Database::raw(
                "UPDATE income_records SET journal_entry_id = :jid WHERE id = :id AND tenant_id = :tid",
                ['jid' => $journalId, 'id' => $incomeId, 'tid' => $tenantId]
            );

            return ['income_id' => $incomeId, 'journal_entry_id' => $journalId];
        });
    }

    /**
     * Acquires a fixed asset and posts: Dr Fixed Assets, Cr Cash/Bank.
     * Returns [asset_id, journal_entry_id].
     *
     * @return array{asset_id:int, journal_entry_id:int, uuid:string}
     */
    public static function acquireAsset(
        int $tenantId,
        string $name,
        string $category,
        int $purchaseCostMinor,
        string $paidFrom,
        string $purchaseDate,
        string $depreciationMethod,
        int $usefulLifeYears,
        int $salvageValueMinor,
        ?int $branchId,
        int $userId
    ): array {
        if ($purchaseCostMinor <= 0) {
            throw new RuntimeException('Purchase cost must be positive.');
        }
        if ($usefulLifeYears < 1) {
            throw new RuntimeException('Useful life must be at least one year.');
        }
        if ($salvageValueMinor < 0 || $salvageValueMinor >= $purchaseCostMinor) {
            throw new RuntimeException('Salvage value must be between zero and the purchase cost.');
        }
        if (!in_array($depreciationMethod, ['straight_line', 'reducing_balance'], true)) {
            throw new RuntimeException('Invalid depreciation method.');
        }

        return Database::transactional(function () use (
            $tenantId, $name, $category, $purchaseCostMinor, $paidFrom, $purchaseDate,
            $depreciationMethod, $usefulLifeYears, $salvageValueMinor, $branchId, $userId
        ) {
            $uuid = Uuid::v4();
            Database::raw(
                "INSERT INTO fixed_assets
                    (tenant_id, uuid, branch_id, name, category, purchase_cost_minor, paid_from, purchase_date,
                     depreciation_method, useful_life_years, salvage_value_minor, created_by, status)
                 VALUES (:tid, :uuid, :branch, :name, :cat, :cost, :paid, :pdate, :method, :life, :salvage, :by, 'in_use')",
                [
                    'tid' => $tenantId, 'uuid' => $uuid, 'branch' => $branchId, 'name' => $name, 'cat' => $category,
                    'cost' => $purchaseCostMinor, 'paid' => $paidFrom, 'pdate' => $purchaseDate,
                    'method' => $depreciationMethod, 'life' => $usefulLifeYears, 'salvage' => $salvageValueMinor, 'by' => $userId,
                ]
            );
            $assetId = (int) Database::connection()->lastInsertId();

            $journalId = JournalService::post(
                $tenantId,
                $purchaseDate,
                'Asset acquisition: ' . $name,
                'asset_acquisition',
                $assetId,
                [
                    ['account_code' => self::ACC_FIXED_ASSETS, 'debit' => $purchaseCostMinor],
                    ['account_code' => self::fundingAccountCode($paidFrom), 'credit' => $purchaseCostMinor],
                ],
                $userId
            );

            Database::raw(
                "UPDATE fixed_assets SET acquisition_journal_entry_id = :jid WHERE id = :id AND tenant_id = :tid",
                ['jid' => $journalId, 'id' => $assetId, 'tid' => $tenantId]
            );

            return ['asset_id' => $assetId, 'journal_entry_id' => $journalId, 'uuid' => $uuid];
        });
    }

    /**
     * Charges depreciation on one asset up to a given date.
     *
     * WHAT WAS WRONG BEFORE. Each call charged a FULL YEAR, guarded only by "not
     * within 12 months of the last charge". So an asset bought on Monday could
     * absorb an entire year's depreciation on Tuesday — expense overstated, asset
     * understated, surplus wrong, all from one click. It also posted on TODAY's
     * date, so catching up an old period dumped the charge into the current one.
     *
     * HOW IT WORKS NOW, the way a real fixed-asset register does:
     *
     *   - Depreciation accrues MONTHLY, not annually.
     *   - The first month is PRO-RATED FROM THE PURCHASE DATE. An asset bought on
     *     the 20th of a 31-day month was owned for 12 of those days, so it earns
     *     12/31 of that month's charge — not all of it. Charging a full month for
     *     three days of ownership is exactly the sort of small, invisible
     *     overstatement that quietly makes a surplus wrong.
     *   - Each month's charge is posted ON THE LAST DAY OF THAT MONTH, so it lands
     *     in the period it belongs to, never in whichever month someone happened to
     *     click the button.
     *   - Missed months are caught up one at a time, each posted to its own month.
     *
     * Returns the total charged (0 if nothing was due).
     */
    public static function depreciateAsset(int $tenantId, int $assetId, string $upToDate, int $userId): int
    {
        return Database::transactional(function () use ($tenantId, $assetId, $upToDate, $userId) {
            $asset = Database::raw(
                "SELECT id, name, purchase_cost_minor, salvage_value_minor, depreciation_method,
                        useful_life_years, accumulated_depreciation_minor, last_depreciated_on,
                        purchase_date, status
                 FROM fixed_assets WHERE id = :id AND tenant_id = :tid FOR UPDATE",
                ['id' => $assetId, 'tid' => $tenantId]
            )->fetch();

            if ($asset === false) {
                throw new RuntimeException('Asset not found.');
            }

            // A disposed asset does not depreciate. It is not ours any more.
            if ($asset['status'] !== 'in_use') {
                return 0;
            }

            $cost = (int) $asset['purchase_cost_minor'];
            $salvage = (int) $asset['salvage_value_minor'];
            $purchaseDate = (string) $asset['purchase_date'];
            $lifeYears = max(1, (int) $asset['useful_life_years']);
            $lifeMonths = $lifeYears * 12;

            $totalCharged = 0;

            // Start from the month after the last charge, or the purchase month.
            $cursor = $asset['last_depreciated_on'] !== null
                ? date('Y-m-01', strtotime((string) $asset['last_depreciated_on'] . ' +1 month'))
                : date('Y-m-01', strtotime($purchaseDate));

            $target = date('Y-m-01', strtotime($upToDate));
            $safety = 0;

            while ($cursor <= $target && $safety++ < 600) {
                $monthEnd = date('Y-m-t', strtotime($cursor));

                // Never charge a month that has not finished, and never a month before
                // the asset was owned.
                if ($monthEnd > $upToDate || $monthEnd < $purchaseDate) {
                    $cursor = date('Y-m-01', strtotime($cursor . ' +1 month'));
                    continue;
                }

                $accumulated = (int) $asset['accumulated_depreciation_minor'] + $totalCharged;
                $depreciableRemaining = ($cost - $salvage) - $accumulated;
                if ($depreciableRemaining <= 0) {
                    break; // written down to salvage; there is nothing left to charge
                }

                if ($asset['depreciation_method'] === 'reducing_balance') {
                    // The annual rate that writes the asset down to its salvage value
                    // over its life. With no salvage there is no rate that ever reaches
                    // zero — you can halve a number forever — so a notional 5% residual
                    // is assumed, which is the standard convention.
                    $residualRatio = $salvage > 0 ? $salvage / $cost : 0.05;
                    $annualRate = 1 - pow($residualRatio, 1 / $lifeYears);
                    $netBookValue = $cost - $accumulated;
                    $monthlyCharge = (int) round(($netBookValue * $annualRate) / 12);
                } else {
                    // Straight line: the depreciable amount spread evenly over every
                    // month of the asset's life.
                    $monthlyCharge = intdiv($cost - $salvage, $lifeMonths);
                }

                // Pro-rate the month of purchase by the days actually owned.
                if (date('Y-m', strtotime($purchaseDate)) === date('Y-m', strtotime($cursor))) {
                    $daysInMonth = (int) date('t', strtotime($cursor));
                    $daysOwned = $daysInMonth - (int) date('j', strtotime($purchaseDate)) + 1;
                    $monthlyCharge = (int) round($monthlyCharge * ($daysOwned / $daysInMonth));
                }

                // Never take it below salvage value.
                $charge = min($monthlyCharge, $depreciableRemaining);

                if ($charge > 0) {
                    JournalService::post(
                        $tenantId,
                        $monthEnd, // the month it belongs to, not the day it was clicked
                        'Depreciation: ' . $asset['name'] . ' (' . date('M Y', strtotime($cursor)) . ')',
                        'asset_depreciation',
                        $assetId,
                        [
                            ['account_code' => self::ACC_DEPRECIATION_EXPENSE, 'debit' => $charge],
                            ['account_code' => self::ACC_ACCUM_DEPRECIATION, 'credit' => $charge],
                        ],
                        $userId
                    );

                    $totalCharged += $charge;

                    Database::raw(
                        "UPDATE fixed_assets
                            SET accumulated_depreciation_minor = accumulated_depreciation_minor + :amt,
                                last_depreciated_on = :on
                          WHERE id = :id AND tenant_id = :tid",
                        ['amt' => $charge, 'on' => $monthEnd, 'id' => $assetId, 'tid' => $tenantId]
                    );
                }

                $cursor = date('Y-m-01', strtotime($cursor . ' +1 month'));
            }

            return $totalCharged;
        });
    }

    /**
     * The month-end depreciation RUN: charges every in-use asset at once.
     *
     * This is how a fixed-asset register is actually operated. Depreciation is not
     * something a person remembers to click on each asset one at a time — that is
     * how assets get missed, and a missed asset quietly overstates both the surplus
     * and the balance sheet for as long as nobody notices. It is a period-end
     * routine, run across the whole register.
     *
     * Each asset is charged in its own transaction, so one bad asset cannot take the
     * entire run down with it — but a failure is reported, never swallowed.
     *
     * @return array{assets:int, total_minor:int, failures:list<string>}
     */
    public static function runDepreciation(int $tenantId, string $upToDate, int $userId): array
    {
        $assets = Database::raw(
            "SELECT id, name FROM fixed_assets
             WHERE tenant_id = :tid AND status = 'in_use'
             ORDER BY id",
            ['tid' => $tenantId]
        )->fetchAll();

        $charged = 0;
        $total = 0;
        $failures = [];

        foreach ($assets as $a) {
            try {
                $amount = self::depreciateAsset($tenantId, (int) $a['id'], $upToDate, $userId);
                if ($amount > 0) {
                    $charged++;
                    $total += $amount;
                }
            } catch (\Throwable $e) {
                $failures[] = (string) $a['name'];
                Logger::exception($e, ['context' => 'assets.run_depreciation', 'asset_id' => $a['id']]);
            }
        }

        return ['assets' => $charged, 'total_minor' => $total, 'failures' => $failures];
    }

    /**
     * Disposes of an asset — sold or scrapped — and takes it off the balance sheet.
     *
     * There was previously NO way to do this: fixed_assets.status had a 'disposed'
     * value that nothing in the system could ever set. So once an asset was on the
     * register it stayed on the balance sheet forever, and the SACCO went on
     * reporting that it owned things it had long since sold or thrown away.
     *
     * A DISPOSAL IS FOUR-SIDED:
     *
     *     Dr Cash/Bank                 what you actually got for it
     *     Dr Accumulated Depreciation  clearing everything charged against it
     *     Cr Fixed Assets              removing its original cost
     *     Cr Gain on Disposal          if the proceeds beat its book value
     *   or Dr Loss on Disposal         if they fell short (usually the case)
     *
     * The gain or loss is simply proceeds less net book value. It is not an error:
     * it means the depreciation estimate turned out slightly off, which it always
     * does — nobody can predict exactly what a desk will be worth in five years.
     *
     * Depreciation is brought up to the disposal date FIRST, so the book value the
     * proceeds are measured against is the real one. Skipping that would invent a
     * "gain" that is really just depreciation nobody had got round to charging.
     *
     * @return array{gain_loss_minor:int, journal_entry_id:int, nbv_minor:int}
     */
    public static function disposeAsset(
        int $tenantId,
        int $assetId,
        string $disposalType,
        string $disposedOn,
        int $proceedsMinor,
        string $proceedsInto,
        ?string $reason,
        int $userId
    ): array {
        if (!in_array($disposalType, ['sold', 'scrapped'], true)) {
            throw new RuntimeException('A disposal must be either a sale or a scrapping.');
        }
        if ($proceedsMinor < 0) {
            throw new RuntimeException('Proceeds cannot be negative.');
        }
        if ($disposalType === 'scrapped' && $proceedsMinor !== 0) {
            throw new RuntimeException('A scrapped asset has no proceeds. Record it as sold if money changed hands.');
        }

        return Database::transactional(function () use (
            $tenantId, $assetId, $disposalType, $disposedOn, $proceedsMinor, $proceedsInto, $reason, $userId
        ) {
            // Bring depreciation up to the disposal date first.
            self::depreciateAsset($tenantId, $assetId, $disposedOn, $userId);

            $asset = Database::raw(
                "SELECT id, name, purchase_cost_minor, accumulated_depreciation_minor, purchase_date, status
                 FROM fixed_assets WHERE id = :id AND tenant_id = :tid FOR UPDATE",
                ['id' => $assetId, 'tid' => $tenantId]
            )->fetch();

            if ($asset === false) {
                throw new RuntimeException('Asset not found.');
            }
            if ($asset['status'] !== 'in_use') {
                throw new RuntimeException('This asset has already been disposed of.');
            }
            if ($disposedOn < (string) $asset['purchase_date']) {
                throw new RuntimeException('An asset cannot be disposed of before it was bought.');
            }

            $cost = (int) $asset['purchase_cost_minor'];
            $accumulated = (int) $asset['accumulated_depreciation_minor'];
            $netBookValue = $cost - $accumulated;
            $gainLoss = $proceedsMinor - $netBookValue;

            $lines = [];

            // What we got for it (nothing at all, if it was scrapped).
            if ($proceedsMinor > 0) {
                $lines[] = ['account_code' => self::fundingAccountCode($proceedsInto), 'debit' => $proceedsMinor];
            }
            // Clear the depreciation stacked up against it.
            if ($accumulated > 0) {
                $lines[] = ['account_code' => self::ACC_ACCUM_DEPRECIATION, 'debit' => $accumulated];
            }
            // Remove the asset itself, at its original cost.
            $lines[] = ['account_code' => self::ACC_FIXED_ASSETS, 'credit' => $cost];

            // The difference falls out as a gain or a loss.
            if ($gainLoss > 0) {
                $lines[] = ['account_code' => self::ACC_DISPOSAL_GAIN, 'credit' => $gainLoss];
            } elseif ($gainLoss < 0) {
                $lines[] = ['account_code' => self::ACC_DISPOSAL_LOSS, 'debit' => -$gainLoss];
            }

            $journalId = JournalService::post(
                $tenantId,
                $disposedOn,
                ($disposalType === 'sold' ? 'Disposal (sold): ' : 'Disposal (scrapped): ') . $asset['name'],
                'asset_disposal',
                $assetId,
                $lines,
                $userId
            );

            Database::raw(
                "UPDATE fixed_assets
                    SET status = 'disposed', disposal_type = :dtype, disposed_on = :don,
                        disposal_proceeds_minor = :proceeds, disposal_into = :into,
                        disposal_gain_loss_minor = :gl, disposal_reason = :reason,
                        disposal_journal_entry_id = :jid, disposed_by = :by
                  WHERE id = :id AND tenant_id = :tid AND status = 'in_use'",
                [
                    'dtype' => $disposalType,
                    'don' => $disposedOn,
                    'proceeds' => $proceedsMinor,
                    'into' => $proceedsMinor > 0 ? $proceedsInto : null,
                    'gl' => $gainLoss,
                    'reason' => $reason,
                    'jid' => $journalId,
                    'by' => $userId,
                    'id' => $assetId,
                    'tid' => $tenantId,
                ]
            );

            return [
                'gain_loss_minor' => $gainLoss,
                'journal_entry_id' => $journalId,
                'nbv_minor' => $netBookValue,
            ];
        });
    }
}
