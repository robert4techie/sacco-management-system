<?php

declare(strict_types=1);

/**
 * src/accounting/balance_sheet.php (GET /accounting/balance_sheet?as_at=YYYY-MM-DD)
 *
 * The balance sheet: what the SACCO owns, what it owes, and what is left over for
 * the members. It is a PHOTOGRAPH — always "as at" a single date, never "for a
 * period" — which is why this page takes an as-at date and defaults to today.
 *
 * THE IDENTITY THAT MUST HOLD:
 *
 *     Assets = Liabilities + Equity
 *
 * and it holds only if the current period's surplus is included in equity. Income
 * and expense accounts are temporary: they accumulate through the year and are
 * closed into retained earnings at year end. Between closes, their net (income
 * less expenses) is the members' money too — it just hasn't been formally moved
 * yet. Leaving it out would make the sheet fail to balance by exactly the amount
 * the SACCO has earned, so it is folded into equity as "surplus for the period".
 * That is the correct interim treatment, not a fudge.
 *
 * For a SACCO specifically: members' savings are a LIABILITY (the SACCO owes that
 * money back on demand), while share capital is EQUITY (the members' stake).
 * Outstanding loans are an ASSET (money owed to the SACCO). If those look
 * back-to-front, that is the nature of a deposit-taking institution.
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
$yearStart = FinancialPeriod::yearStart($tenant, $asAt);

// Cumulative to the as-at date: a balance sheet is a running total since inception.
$rows = LedgerReport::balances($tenant->id(), null, $asAt);

$assets = [];
$liabilities = [];
$equity = [];
$totalAssets = 0;
$totalLiabilities = 0;
$totalEquity = 0;

// The surplus shown in equity is THIS FINANCIAL YEAR'S, not everything ever
// earned. Prior years' results belong in retained earnings; lumping them all
// together would overstate the current year's performance on the face of the
// balance sheet.
$periodRows = LedgerReport::balances($tenant->id(), $yearStart, $asAt);
$incomeTotal = 0;
$expenseTotal = 0;
foreach ($periodRows as $r) {
    if ($r['account_type'] === 'income') {
        $incomeTotal += LedgerReport::normalBalance('income', $r['debits'], $r['credits']);
    } elseif ($r['account_type'] === 'expense') {
        $expenseTotal += LedgerReport::normalBalance('expense', $r['debits'], $r['credits']);
    }
}
$currentSurplus = $incomeTotal - $expenseTotal;

// Any surplus from FINISHED years that was never closed out sits here. Without
// this the sheet would fail to balance in the second year of trading — the classic
// bug in a system that has no year-end close yet.
$priorIncome = 0;
$priorExpense = 0;
foreach ($rows as $r) {
    $normal = LedgerReport::normalBalance($r['account_type'], $r['debits'], $r['credits']);

    if ($r['account_type'] === 'asset') {
        if ($normal !== 0) {
            $assets[] = [$r['code'], $r['name'], $normal];
            $totalAssets += $normal;
        }
    } elseif ($r['account_type'] === 'liability') {
        if ($normal !== 0) {
            $liabilities[] = [$r['code'], $r['name'], $normal];
            $totalLiabilities += $normal;
        }
    } elseif ($r['account_type'] === 'equity') {
        if ($normal !== 0) {
            $equity[] = [$r['code'], $r['name'], $normal];
            $totalEquity += $normal;
        }
    } elseif ($r['account_type'] === 'income') {
        $priorIncome += $normal;
    } elseif ($r['account_type'] === 'expense') {
        $priorExpense += $normal;
    }
}

// Everything earned since inception, less what this year contributed.
$accumulatedSurplus = ($priorIncome - $priorExpense) - $currentSurplus;

$totalEquityWithSurplus = $totalEquity + $accumulatedSurplus + $currentSurplus;
$totalLiabAndEquity = $totalLiabilities + $totalEquityWithSurplus;
$balanced = $totalAssets === $totalLiabAndEquity;
$difference = $totalAssets - $totalLiabAndEquity;

// ── Two checks a real SACCO's accountant would make on sight ───────────
//
// (1) OPENING BALANCE EQUITY MUST BE ZERO.
// It is a temporary CLEARING account, used only while opening balances are being
// entered at a ledger cutover. It is not a real equity line and must never appear
// on a published balance sheet. A balance sitting in it means an opening figure
// was never allocated to the account it actually belongs in — and because equity
// is credit-normal, a DEBIT balance there drags reported equity negative and can
// make a perfectly healthy SACCO look insolvent. The books will still balance
// while doing it, which is exactly why this needs flagging rather than trusting
// the trial balance.
$openingBalanceEquity = 0;
foreach ($rows as $r) {
    if ($r['code'] === '3900') {
        $openingBalanceEquity = LedgerReport::normalBalance('equity', $r['debits'], $r['credits']);
        break;
    }
}

// (2) CAPITAL ADEQUACY.
// Uganda's Tier 4 SACCO regulations require core capital of at least 10% of total
// assets. Negative equity is a capital deficiency and a supervisory trigger: no
// dividend may be distributed and reserves must be rebuilt. Flagging it here is
// not decoration — it is the number that decides whether the SACCO may pay out.
$capitalRatio = $totalAssets > 0
    ? ($totalEquityWithSurplus / $totalAssets) * 100
    : 0.0;
$capitalThin = $totalAssets > 0 && $capitalRatio < 10.0;

$pageTitle = 'Balance sheet';
$activeNavItem = 'accounting';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/accounting.css">

<main class="app-content ac" id="main-content">

    <div class="ac-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="12" y1="9" x2="12" y2="21"/></svg>
                Balance sheet
            </h1>
            <p>What the SACCO owns, what it owes, and what belongs to the members.</p>
        </div>
        <div class="ac-pills">
            <div class="ac-pill"><span class="n"><?= e(date('j M Y', strtotime($asAt))) ?></span><span class="l">As at</span></div>
            <div class="ac-pill"><span class="n"><?= e($money($totalAssets)) ?></span><span class="l">Total assets</span></div>
            <div class="ac-pill" <?= $capitalThin ? 'style="background:rgba(198,40,40,.35);"' : '' ?>>
                <span class="n"><?= e(number_format($capitalRatio, 1)) ?>%</span>
                <span class="l">Capital ratio</span>
            </div>
        </div>
    </div>

    <div class="ac-card">
        <form class="ac-tools" method="GET" action="/accounting/balance_sheet" id="ac-filter-form">
            <div class="ac-tl">
                <div class="ac-dates">
                    <div class="f">
                        <label for="as_at">As at date</label>
                        <input type="date" id="as_at" name="as_at" value="<?= e($asAt) ?>" max="<?= e(date('Y-m-d')) ?>">
                    </div>
                </div>
                <button type="submit" class="hbtn hbtn-outline">Apply</button>
                <?php if ($asAt !== date('Y-m-d')): ?>
                    <a href="/accounting/balance_sheet" class="hbtn hbtn-outline">Today</a>
                <?php endif; ?>
            </div>
            <div class="ac-tr">
                <a class="hbtn hbtn-pdf" href="/accounting/export?report=balance_sheet&format=pdf&as_at=<?= e($asAt) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    PDF
                </a>
                <a class="hbtn hbtn-csv" href="/accounting/export?report=balance_sheet&format=csv&as_at=<?= e($asAt) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Excel / CSV
                </a>
            </div>
        </form>

        <?php if ($openingBalanceEquity !== 0): ?>
            <div class="ac-check bad">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span>
                    <strong>Opening Balance Equity is not zero (<?= e($money($openingBalanceEquity)) ?>).</strong>
                    That account is only a temporary holding place used while opening balances are entered — its
                    correct balance is always nil. A figure sitting there means some opening amount was never
                    allocated to the account it really belongs to, and it is distorting equity below. Find where that
                    money actually sits (cash? bank? share capital? retained earnings?) and reclassify it.
                </span>
            </div>
        <?php endif; ?>

        <?php if ($capitalThin): ?>
            <div class="ac-check bad">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span>
                    <strong>Capital is <?= $totalEquityWithSurplus < 0 ? 'negative' : 'thin' ?>
                    — equity is <?= e(number_format($capitalRatio, 1)) ?>% of total assets.</strong>
                    Uganda's Tier 4 SACCO rules expect core capital of at least 10% of total assets.
                    <?php if ($totalEquityWithSurplus < 0): ?>
                        Negative equity means accumulated losses have wiped out the members' stake: the SACCO owes
                        more than it owns. No dividend may be distributed while this stands.
                    <?php else: ?>
                        Below 10%, distributions should stop and reserves be rebuilt.
                    <?php endif; ?>
                </span>
            </div>
        <?php endif; ?>

        <div class="ac-stmt-head">
            <div class="org"><?= e($tenant->name()) ?></div>
            <div class="ttl">Statement of Financial Position</div>
            <div class="per">As at <?= e(date('j F Y', strtotime($asAt))) ?></div>
        </div>

        <!-- ASSETS -->
        <div class="ac-sec">
            <h3>Assets — what the SACCO owns</h3>
            <?php if ($assets === []): ?>
                <div class="ac-line"><span class="n ac-muted">No assets recorded.</span><span class="v">—</span></div>
            <?php endif; ?>
            <?php foreach ($assets as [$code, $name, $bal]): ?>
                <div class="ac-line">
                    <span class="n"><span class="code"><?= e($code) ?></span><?= e($name) ?></span>
                    <span class="v"><?= e($money($bal)) ?></span>
                </div>
            <?php endforeach; ?>
            <div class="ac-sub"><span>Total assets</span><span class="v"><?= e($money($totalAssets)) ?></span></div>
        </div>

        <!-- LIABILITIES -->
        <div class="ac-sec">
            <h3>Liabilities — what the SACCO owes</h3>
            <?php if ($liabilities === []): ?>
                <div class="ac-line"><span class="n ac-muted">No liabilities recorded.</span><span class="v">—</span></div>
            <?php endif; ?>
            <?php foreach ($liabilities as [$code, $name, $bal]): ?>
                <div class="ac-line">
                    <span class="n"><span class="code"><?= e($code) ?></span><?= e($name) ?></span>
                    <span class="v"><?= e($money($bal)) ?></span>
                </div>
            <?php endforeach; ?>
            <div class="ac-sub"><span>Total liabilities</span><span class="v"><?= e($money($totalLiabilities)) ?></span></div>
        </div>

        <!-- EQUITY -->
        <div class="ac-sec">
            <h3>Equity — what belongs to the members</h3>
            <?php foreach ($equity as [$code, $name, $bal]): ?>
                <div class="ac-line">
                    <span class="n"><span class="code"><?= e($code) ?></span><?= e($name) ?></span>
                    <span class="v"><?= e($money($bal)) ?></span>
                </div>
            <?php endforeach; ?>
            <?php if ($accumulatedSurplus !== 0): ?>
                <div class="ac-line">
                    <span class="n">Accumulated surplus (earlier years)</span>
                    <span class="v"><?= e($money($accumulatedSurplus)) ?></span>
                </div>
            <?php endif; ?>
            <div class="ac-line">
                <span class="n">
                    Surplus for the period
                    <span class="ac-sub-note ac-muted" style="font-size:.75rem;">
                        (<?= e(date('j M Y', strtotime($yearStart))) ?> – <?= e(date('j M Y', strtotime($asAt))) ?>)
                    </span>
                </span>
                <span class="v"><?= e($money($currentSurplus)) ?></span>
            </div>
            <div class="ac-sub"><span>Total equity</span><span class="v"><?= e($money($totalEquityWithSurplus)) ?></span></div>
        </div>

        <div class="ac-total <?= $balanced ? '' : 'neg' ?>">
            <span class="n">Liabilities + Equity</span>
            <span class="v"><?= e($money($totalLiabAndEquity)) ?></span>
        </div>

        <?php if ($balanced): ?>
            <div class="ac-check ok">
                <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                <span>Balanced — assets equal liabilities plus equity.</span>
            </div>
        <?php else: ?>
            <div class="ac-check bad">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span>
                    OUT OF BALANCE by <?= e($money(abs($difference))) ?> —
                    assets <?= e($money($totalAssets)) ?> against liabilities + equity <?= e($money($totalLiabAndEquity)) ?>.
                    This should be impossible; check the trial balance.
                </span>
            </div>
        <?php endif; ?>

        <p class="ac-note">
            In a SACCO, members' <strong>savings are a liability</strong> — the money is owed back to them on demand —
            while <strong>share capital is equity</strong>, the members' stake in the SACCO itself. Loans still owed to
            the SACCO are an <strong>asset</strong>. Surplus for the period is income less expenses since
            <?= e(date('j M Y', strtotime($yearStart))) ?>; it sits in equity because it is the members' money, it has
            simply not been formally closed to reserves yet.
        </p>
    </div>
</main>

<script src="/js/accounting-filters.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
