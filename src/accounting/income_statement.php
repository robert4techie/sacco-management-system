<?php

declare(strict_types=1);

/**
 * src/accounting/income_statement.php
 * (GET /accounting/income_statement?from=YYYY-MM-DD&to=YYYY-MM-DD)
 *
 * The income statement (profit & loss): what the SACCO earned and what it spent,
 * and therefore whether it made a surplus or a deficit.
 *
 * It is a VIDEO, not a photograph — it is always "for the period from X to Y".
 * This page previously showed the cumulative position since the beginning of
 * time, which is not an income statement at all: you could not produce last
 * year's result for an AGM, compare one year against another, or tell an auditor
 * what any figure covered. It now takes a date range and defaults to the current
 * financial year to date, which is the range an accountant wants nine times out
 * of ten.
 *
 * Income is credit-normal and expenses are debit-normal, so both are shown as
 * positive figures — nobody wants to read a rent expense as a negative number.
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

[$from, $to] = FinancialPeriod::range($tenant, $_GET['from'] ?? null, $_GET['to'] ?? null);

$rows = LedgerReport::balances($tenant->id(), $from, $to);

$income = [];
$expenses = [];
$totalIncome = 0;
$totalExpense = 0;

foreach ($rows as $r) {
    if ($r['account_type'] === 'income') {
        $bal = LedgerReport::normalBalance('income', $r['debits'], $r['credits']);
        if ($bal !== 0) {
            $income[] = [$r['code'], $r['name'], $bal];
            $totalIncome += $bal;
        }
    } elseif ($r['account_type'] === 'expense') {
        $bal = LedgerReport::normalBalance('expense', $r['debits'], $r['credits']);
        if ($bal !== 0) {
            $expenses[] = [$r['code'], $r['name'], $bal];
            $totalExpense += $bal;
        }
    }
}

$netSurplus = $totalIncome - $totalExpense;
$isSurplus = $netSurplus >= 0;

// Quick presets — an accountant reaches for these constantly, and hand-typing two
// dates to see "last month" is a small cruelty.
$today = date('Y-m-d');
$presets = [
    'This month' => [date('Y-m-01'), $today],
    'Last month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'This financial year' => [FinancialPeriod::yearStart($tenant, $today), $today],
    'Last financial year' => [
        FinancialPeriod::yearStart($tenant, date('Y-m-d', strtotime(FinancialPeriod::yearStart($tenant, $today) . ' -1 day'))),
        FinancialPeriod::yearEnd($tenant, date('Y-m-d', strtotime(FinancialPeriod::yearStart($tenant, $today) . ' -1 day'))),
    ],
];

$pageTitle = 'Income statement';
$activeNavItem = 'accounting';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/accounting.css">

<main class="app-content ac" id="main-content">

    <div class="ac-head <?= $isSurplus ? '' : 'red' ?>">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>
                Income statement
            </h1>
            <p>What the SACCO earned and spent over the period.</p>
        </div>
        <div class="ac-pills">
            <div class="ac-pill"><span class="n"><?= e($money($totalIncome)) ?></span><span class="l">Income</span></div>
            <div class="ac-pill"><span class="n"><?= e($money($totalExpense)) ?></span><span class="l">Expenses</span></div>
            <div class="ac-pill" style="background:rgba(255,255,255,.24);">
                <span class="n"><?= e($money(abs($netSurplus))) ?></span>
                <span class="l"><?= $isSurplus ? 'Surplus' : 'Deficit' ?></span>
            </div>
        </div>
    </div>

    <div class="ac-card">
        <form class="ac-tools" method="GET" action="/accounting/income_statement" id="ac-filter-form">
            <div class="ac-tl">
                <div class="ac-dates">
                    <div class="f">
                        <label for="from">From</label>
                        <input type="date" id="from" name="from" value="<?= e($from) ?>" max="<?= e($today) ?>">
                    </div>
                    <div class="f">
                        <label for="to">To</label>
                        <input type="date" id="to" name="to" value="<?= e($to) ?>" max="<?= e($today) ?>">
                    </div>
                </div>
                <button type="submit" class="hbtn hbtn-outline">Apply</button>
            </div>
            <div class="ac-tr">
                <a class="hbtn hbtn-pdf" href="/accounting/export?report=income_statement&format=pdf&from=<?= e($from) ?>&to=<?= e($to) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    PDF
                </a>
                <a class="hbtn hbtn-csv" href="/accounting/export?report=income_statement&format=csv&from=<?= e($from) ?>&to=<?= e($to) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Excel / CSV
                </a>
            </div>
        </form>

        <div class="ac-chips">
            <?php foreach ($presets as $label => [$pf, $pt]): ?>
                <a class="ac-chip <?= ($from === $pf && $to === $pt) ? 'active' : '' ?>"
                   href="/accounting/income_statement?from=<?= e($pf) ?>&to=<?= e($pt) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>

        <div class="ac-stmt-head">
            <div class="org"><?= e($tenant->name()) ?></div>
            <div class="ttl">Statement of Comprehensive Income</div>
            <div class="per">
                For the period <?= e(date('j F Y', strtotime($from))) ?> to <?= e(date('j F Y', strtotime($to))) ?>
            </div>
        </div>

        <div class="ac-sec">
            <h3>Income</h3>
            <?php if ($income === []): ?>
                <div class="ac-line"><span class="n ac-muted">No income in this period.</span><span class="v">—</span></div>
            <?php endif; ?>
            <?php foreach ($income as [$code, $name, $bal]): ?>
                <div class="ac-line">
                    <span class="n"><span class="code"><?= e($code) ?></span><?= e($name) ?></span>
                    <span class="v"><?= e($money($bal)) ?></span>
                </div>
            <?php endforeach; ?>
            <div class="ac-sub"><span>Total income</span><span class="v"><?= e($money($totalIncome)) ?></span></div>
        </div>

        <div class="ac-sec">
            <h3>Expenses</h3>
            <?php if ($expenses === []): ?>
                <div class="ac-line"><span class="n ac-muted">No expenses in this period.</span><span class="v">—</span></div>
            <?php endif; ?>
            <?php foreach ($expenses as [$code, $name, $bal]): ?>
                <div class="ac-line">
                    <span class="n"><span class="code"><?= e($code) ?></span><?= e($name) ?></span>
                    <span class="v"><?= e($money($bal)) ?></span>
                </div>
            <?php endforeach; ?>
            <div class="ac-sub"><span>Total expenses</span><span class="v"><?= e($money($totalExpense)) ?></span></div>
        </div>

        <div class="ac-total <?= $isSurplus ? 'pos' : 'neg' ?>">
            <span class="n"><?= $isSurplus ? 'Surplus for the period' : 'Deficit for the period' ?></span>
            <span class="v"><?= e($money(abs($netSurplus))) ?></span>
        </div>

        <p class="ac-note">
            Income less expenses for the dates shown — nothing before <?= e(date('j M Y', strtotime($from))) ?> and
            nothing after <?= e(date('j M Y', strtotime($to))) ?> is included. This same figure appears in equity on
            the balance sheet as "surplus for the period", because a surplus belongs to the members even before it is
            formally closed to reserves at year end.
        </p>
    </div>
</main>

<script src="/js/accounting-filters.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
