<?php

declare(strict_types=1);

/**
 * src/accounting/trial_balance.php (GET /accounting/trial_balance?as_at=YYYY-MM-DD)
 *
 * Trial balance as at a date: every account with a non-zero balance, listed on
 * its normal side, with column totals that must be equal.
 *
 * WHAT THIS ACTUALLY PROVES, and what it doesn't. Equal totals prove the ledger
 * is internally consistent — that every entry was written with debits matching
 * credits. It does NOT prove the books are correct: an amount posted to the wrong
 * account, or a transaction never recorded at all, leaves a trial balance that
 * balances perfectly. It is a proof of arithmetic, not of truth.
 *
 * If the totals ever differ, something wrote to journal_entry_lines without going
 * through JournalService — and the page says so loudly rather than rounding the
 * problem away.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\FinancialPeriod;
use App\Core\LedgerReport;
use App\Core\Money;
use App\Core\TenantContext;

require_login();
require_permission('reports.financial');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$asAt = FinancialPeriod::asAt($_GET['as_at'] ?? null);

$rows = LedgerReport::balances($tenant->id(), null, $asAt);

$totalDebit = 0;
$totalCredit = 0;
$display = [];

foreach ($rows as $r) {
    // The net movement decides the side it lands on. An account is shown wherever
    // its balance actually falls — a bank account that has been overdrawn belongs
    // in the credit column, however odd that looks, because that is the truth of it.
    $net = $r['debits'] - $r['credits'];
    if ($net === 0) {
        continue;
    }

    $debitCol = $net > 0 ? $net : 0;
    $creditCol = $net < 0 ? -$net : 0;
    $totalDebit += $debitCol;
    $totalCredit += $creditCol;

    $display[] = [
        'code' => $r['code'],
        'name' => $r['name'],
        'type' => $r['account_type'],
        'debit' => $debitCol,
        'credit' => $creditCol,
    ];
}

$balanced = $totalDebit === $totalCredit;
$difference = $totalDebit - $totalCredit;

$pageTitle = 'Trial balance';
$activeNavItem = 'accounting';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/accounting.css">

<main class="app-content ac" id="main-content">

    <div class="ac-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/></svg>
                Trial balance
            </h1>
            <p>Proves the ledger is internally consistent — every entry balanced.</p>
        </div>
        <div class="ac-pills">
            <div class="ac-pill"><span class="n"><?= e(date('j M Y', strtotime($asAt))) ?></span><span class="l">As at</span></div>
            <div class="ac-pill"><span class="n"><?= e((string) count($display)) ?></span><span class="l">Accounts</span></div>
        </div>
    </div>

    <div class="ac-card">
        <form class="ac-tools" method="GET" action="/accounting/trial_balance" id="ac-filter-form">
            <div class="ac-tl">
                <div class="ac-dates">
                    <div class="f">
                        <label for="as_at">As at date</label>
                        <input type="date" id="as_at" name="as_at" value="<?= e($asAt) ?>" max="<?= e(date('Y-m-d')) ?>">
                    </div>
                </div>
                <button type="submit" class="hbtn hbtn-outline">Apply</button>
                <?php if ($asAt !== date('Y-m-d')): ?>
                    <a href="/accounting/trial_balance" class="hbtn hbtn-outline">Today</a>
                <?php endif; ?>
            </div>
            <div class="ac-tr">
                <a class="hbtn hbtn-pdf" href="/accounting/export?report=trial_balance&format=pdf&as_at=<?= e($asAt) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    PDF
                </a>
                <a class="hbtn hbtn-csv" href="/accounting/export?report=trial_balance&format=csv&as_at=<?= e($asAt) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Excel / CSV
                </a>
            </div>
        </form>

        <?php if ($display === []): ?>
            <div class="ac-empty">
                <p>Nothing posted yet</p>
                <span>No account carries a balance as at <?= e(date('j M Y', strtotime($asAt))) ?>.</span>
            </div>
        <?php else: ?>
            <div class="ac-wrap">
                <table class="ac-table">
                    <thead>
                        <tr>
                            <th style="width:70px">Code</th>
                            <th>Account</th>
                            <th style="width:100px">Type</th>
                            <th style="text-align:right;width:150px">Debit</th>
                            <th style="text-align:right;width:150px">Credit</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($display as $d): ?>
                            <tr>
                                <td class="ac-muted" style="font-variant-numeric:tabular-nums;"><?= e($d['code']) ?></td>
                                <td><?= e($d['name']) ?></td>
                                <td><span class="ac-atype <?= e($d['type']) ?>"><?= e($d['type']) ?></span></td>
                                <td class="num"><?= $d['debit'] > 0 ? e($money($d['debit'])) : '' ?></td>
                                <td class="num"><?= $d['credit'] > 0 ? e($money($d['credit'])) : '' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="cl">
                            <td colspan="3" style="font-weight:800;">Total</td>
                            <td class="num" style="font-weight:800;"><?= e($money($totalDebit)) ?></td>
                            <td class="num" style="font-weight:800;"><?= e($money($totalCredit)) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <?php if ($balanced): ?>
                <div class="ac-check ok">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                    <span>In balance — total debits equal total credits.</span>
                </div>
            <?php else: ?>
                <div class="ac-check bad">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span>
                        OUT OF BALANCE by <?= e($money(abs($difference))) ?>.
                        Something wrote to the ledger without going through JournalService. Investigate immediately.
                    </span>
                </div>
            <?php endif; ?>

            <p class="ac-note">
                Equal totals prove every entry was written with debits matching credits. They do <strong>not</strong>
                prove the books are right: an amount posted to the wrong account, or a transaction never recorded at
                all, still leaves a trial balance that balances perfectly. This is a proof of arithmetic, not of truth.
            </p>
        <?php endif; ?>
    </div>
</main>

<script src="/js/accounting-filters.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
