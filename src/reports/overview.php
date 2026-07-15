<?php

declare(strict_types=1);

/**
 * src/reports/overview.php (GET /reports/overview)
 *
 * The management dashboard: the handful of numbers that tell you whether the
 * SACCO is actually healthy, and the links to every report behind them.
 *
 * FOUR THINGS THIS PAGE EXISTS TO SURFACE:
 *
 * 1. PORTFOLIO AT RISK. The single most important number a SACCO has. It is not
 *    "how much is overdue" — it is how much of the loan book is EXPOSED to loans
 *    that have fallen behind. Standard practice (WOCCU PEARLS, and every
 *    microfinance regulator) counts the ENTIRE outstanding balance of a
 *    delinquent loan, not merely the missed instalment: a member who has skipped
 *    one payment of 50,000 on a 2,000,000 loan puts the whole 2,000,000 at risk,
 *    because that is the money you may not get back.
 *
 * 2. OPERATIONS vs THE LEDGER. Every figure here can be derived two ways: from
 *    the operational tables (savings_accounts, loans) or from the general ledger.
 *    They must agree. If they ever don't, a money movement updated the operational
 *    table but failed to post to the GL (or vice versa) — the books are wrong and
 *    nobody would otherwise find out until an audit. This page checks, every time
 *    it loads.
 *
 * 3. CAPITAL AND LIQUIDITY. Uganda's Tier 4 SACCO regulations set a core capital
 *    floor of 10% of total assets and a liquidity floor of 15% of savings and
 *    short-term liabilities. Falling below either is a supervisory matter, not a
 *    detail.
 *
 * 4. GROWTH. Six months of savings, loan book and membership, taken from the
 *    LEDGER at each month end so the trend cannot disagree with the accounts.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Database;
use App\Core\LedgerReport;
use App\Core\Money;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();
require_permission('reports.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$roleId = (int) SessionManager::roleId();
$canFinancial = RoleChecker::hasPermission($roleId, 'reports.financial');

$today = date('Y-m-d');

// ── Operational figures ───────────────────────────────────────────────
$memberCount = (int) Database::scoped(
    "SELECT COUNT(*) c FROM members WHERE status = 'active' AND {tenant_scope}"
)->fetch()['c'];

$opsSavings = (int) Database::scoped(
    'SELECT COALESCE(SUM(balance_minor),0) s FROM savings_accounts WHERE {tenant_scope}'
)->fetch()['s'];

// The gross loan portfolio is every loan still carrying money the SACCO is owed.
// 'restructured' belongs here: rescheduling a loan does not make the debt vanish,
// and leaving it out would flatter both the loan book and the PAR ratio — which is
// precisely the loan a struggling SACCO would most want to hide.
$liveLoanStatuses = ['disbursed', 'active', 'defaulted', 'restructured'];
$statusList = "'" . implode("','", $liveLoanStatuses) . "'";

$opsLoans = (int) Database::scoped(
    "SELECT COALESCE(SUM(outstanding_minor),0) s FROM loans
     WHERE status IN ({$statusList}) AND {tenant_scope}"
)->fetch()['s'];

$activeLoans = (int) Database::scoped(
    "SELECT COUNT(*) c FROM loans
     WHERE status IN ({$statusList}) AND {tenant_scope}"
)->fetch()['c'];

// ── Portfolio at Risk ─────────────────────────────────────────────────
// The WHOLE outstanding balance of a loan with an instalment past due counts as
// at risk — not just the arrears. PAR30 (over 30 days late) is the figure a
// regulator or an auditor will ask for; PAR1 (any lateness at all) is the early
// warning that tells you trouble is starting.
// Database::raw, not scoped(): the tenant id is needed in BOTH the subquery and
// the outer query, and a named placeholder cannot be bound twice (HY093). The
// subquery is tenant-scoped in its own right rather than relying on the join —
// a tenant boundary should never depend on a JOIN condition holding.
//
// "days_late" is the WORST arrears on the loan (MAX), because a loan is as
// delinquent as its oldest unpaid instalment. Anything not fully 'paid' and past
// its due date counts, which covers pending, partially_paid and overdue.
$parRow = Database::raw(
    "SELECT
        COALESCE(SUM(CASE WHEN d.days_late >= 1  THEN l.outstanding_minor ELSE 0 END), 0) AS par1_minor,
        COALESCE(SUM(CASE WHEN d.days_late >= 30 THEN l.outstanding_minor ELSE 0 END), 0) AS par30_minor,
        COALESCE(SUM(CASE WHEN d.days_late >= 1  THEN 1 ELSE 0 END), 0) AS par1_loans,
        COALESCE(SUM(CASE WHEN d.days_late >= 30 THEN 1 ELSE 0 END), 0) AS par30_loans
     FROM loans l
     JOIN (
        SELECT ls.loan_id, MAX(DATEDIFF(CURDATE(), ls.due_date)) AS days_late
        FROM loan_schedules ls
        WHERE ls.tenant_id = :tid_sub
          AND ls.status <> 'paid'
          AND ls.due_date < CURDATE()
        GROUP BY ls.loan_id
     ) d ON d.loan_id = l.id
     WHERE l.status IN ({$statusList}) AND l.tenant_id = :tid_outer",
    ['tid_sub' => $tenant->id(), 'tid_outer' => $tenant->id()]
)->fetch();

$par1Minor = (int) ($parRow['par1_minor'] ?? 0);
$par30Minor = (int) ($parRow['par30_minor'] ?? 0);
$par1Loans = (int) ($parRow['par1_loans'] ?? 0);
$par30Loans = (int) ($parRow['par30_loans'] ?? 0);

$par1Pct = $opsLoans > 0 ? ($par1Minor / $opsLoans) * 100 : 0.0;
$par30Pct = $opsLoans > 0 ? ($par30Minor / $opsLoans) * 100 : 0.0;

// A PAR30 above 5% is the conventional line between "manageable" and "a problem".
$parHealthy = $par30Pct < 5.0;

// ── Ledger-side figures, ratios, and the reconciliation check ─────────
$glSavings = 0;
$glLoans = 0;
$glShares = 0;
$totalAssets = 0;
$liquidAssets = 0;
$shortTermLiabilities = 0;
$coreCapital = 0;
$currentSurplus = 0;
$openingBalanceEquity = 0;

if ($canFinancial) {
    $balances = LedgerReport::balances($tenant->id(), null, $today);

    // Liquid assets = what could actually meet a withdrawal tomorrow: cash and
    // bank. A loan book is an asset but it is not liquid — you cannot hand a
    // member their savings back in other members' loans.
    $liquidCodes = ['1010', '1020'];
    // Short-term liabilities = the money owed back on demand or soon.
    $shortTermCodes = ['2010', '2100', '2200', '2300'];

    $lifetimeIncome = 0;
    $lifetimeExpense = 0;

    foreach ($balances as $b) {
        $normal = LedgerReport::normalBalance($b['account_type'], $b['debits'], $b['credits']);

        if ($b['account_type'] === 'asset') {
            $totalAssets += $normal;
            if (in_array($b['code'], $liquidCodes, true)) {
                $liquidAssets += $normal;
            }
        } elseif ($b['account_type'] === 'liability') {
            if (in_array($b['code'], $shortTermCodes, true)) {
                $shortTermLiabilities += $normal;
            }
        } elseif ($b['account_type'] === 'equity') {
            $coreCapital += $normal;
        } elseif ($b['account_type'] === 'income') {
            $lifetimeIncome += $normal;
        } elseif ($b['account_type'] === 'expense') {
            $lifetimeExpense += $normal;
        }

        if ($b['code'] === '2010') {
            $glSavings = $normal;
        } elseif ($b['code'] === '1200') {
            $glLoans = $normal;
        } elseif ($b['code'] === '3010') {
            $glShares = $normal;
        } elseif ($b['code'] === '3900') {
            $openingBalanceEquity = $normal;
        }
    }

    $currentSurplus = $lifetimeIncome - $lifetimeExpense;

    // UMRA counts only HALF of the current year's surplus toward core capital
    // until it has been audited — a deliberate prudential haircut, because an
    // unaudited profit is not yet money you can rely on.
    $coreCapital += (int) round($currentSurplus * 0.5);
}

$capitalRatio = ($canFinancial && $totalAssets > 0) ? ($coreCapital / $totalAssets) * 100 : 0.0;
$liquidityRatio = ($canFinancial && $shortTermLiabilities > 0)
    ? ($liquidAssets / $shortTermLiabilities) * 100
    : 0.0;

$capitalOk = $capitalRatio >= 10.0;
$liquidityOk = $liquidityRatio >= 15.0;

// The reconciliation. Operations and the ledger are two independent records of
// the same money; a gap between them means one of them is wrong.
$savingsGap = $canFinancial ? $opsSavings - $glSavings : 0;
$loansGap = $canFinancial ? $opsLoans - $glLoans : 0;
$reconciled = $savingsGap === 0 && $loansGap === 0;

// ── Six-month trend, taken from the ledger ────────────────────────────
$trend = [];
if ($canFinancial) {
    for ($i = 5; $i >= 0; $i--) {
        $monthEnd = date('Y-m-t', strtotime("-{$i} months"));
        if ($monthEnd > $today) {
            $monthEnd = $today;
        }

        $savings = 0;
        $loans = 0;
        foreach (LedgerReport::balances($tenant->id(), null, $monthEnd) as $b) {
            if ($b['code'] === '2010') {
                $savings = LedgerReport::normalBalance('liability', $b['debits'], $b['credits']);
            } elseif ($b['code'] === '1200') {
                $loans = LedgerReport::normalBalance('asset', $b['debits'], $b['credits']);
            }
        }

        $members = (int) Database::scoped(
            'SELECT COUNT(*) c FROM members WHERE created_at <= :cutoff AND {tenant_scope}',
            ['cutoff' => $monthEnd . ' 23:59:59']
        )->fetch()['c'];

        $trend[] = [
            'label' => date('M', strtotime($monthEnd)),
            'savings' => $savings,
            'loans' => $loans,
            'members' => $members,
        ];
    }
}

$trendMax = 1;
foreach ($trend as $t) {
    $trendMax = max($trendMax, $t['savings'], $t['loans']);
}

$pageTitle = 'Reports';
$activeNavItem = 'reports';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/accounting.css">

<main class="app-content ac" id="main-content">

    <div class="ac-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3v18h18"/><polyline points="19 9 13 15 9 11 5 15"/></svg>
                Reports
            </h1>
            <p>How the SACCO is actually doing, and every report behind it.</p>
        </div>
        <div class="ac-pills">
            <div class="ac-pill"><span class="n"><?= e(number_format($memberCount)) ?></span><span class="l">Members</span></div>
            <div class="ac-pill"><span class="n"><?= e($money($opsSavings)) ?></span><span class="l">Savings</span></div>
            <div class="ac-pill"><span class="n"><?= e($money($opsLoans)) ?></span><span class="l">Loan book</span></div>
        </div>
    </div>

    <!-- PORTFOLIO AT RISK -->
    <div class="ac-card">
        <div class="ac-card-head">
            <div class="ttl">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/></svg>
                <h2>Portfolio at risk</h2>
            </div>
            <span class="ac-muted">The whole balance of a late loan is at risk — not just the missed instalment.</span>
        </div>

        <div class="ac-recon">
            <div class="ac-sum <?= $par30Pct >= 5.0 ? '' : 'cash' ?>" <?= $par30Pct >= 5.0 ? 'style="background:linear-gradient(180deg,#fff6f6,#fff);"' : '' ?>>
                <div class="l">PAR 30 · over 30 days late</div>
                <div class="v" style="<?= $parHealthy ? '' : 'color:#c62828;' ?>"><?= e(number_format($par30Pct, 1)) ?>%</div>
                <div class="n"><?= e($money($par30Minor)) ?> across <?= e((string) $par30Loans) ?> loan<?= $par30Loans === 1 ? '' : 's' ?></div>
            </div>
            <div class="ac-sum">
                <div class="l">PAR 1 · any arrears</div>
                <div class="v"><?= e(number_format($par1Pct, 1)) ?>%</div>
                <div class="n"><?= e($money($par1Minor)) ?> across <?= e((string) $par1Loans) ?> loan<?= $par1Loans === 1 ? '' : 's' ?></div>
            </div>
            <div class="ac-sum">
                <div class="l">Gross loan book</div>
                <div class="v"><?= e($money($opsLoans)) ?></div>
                <div class="n"><?= e((string) $activeLoans) ?> live loan<?= $activeLoans === 1 ? '' : 's' ?></div>
            </div>
        </div>

        <?php if ($opsLoans > 0 && !$parHealthy): ?>
            <div class="ac-check bad">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span>
                    <strong>PAR 30 is <?= e(number_format($par30Pct, 1)) ?>%.</strong>
                    Above 5% is the conventional line between manageable delinquency and a problem that is
                    eating the loan book. <a class="ac-link" href="/loans/list?status=defaulted">Review the loans in arrears.</a>
                </span>
            </div>
        <?php elseif ($opsLoans > 0): ?>
            <div class="ac-check ok">
                <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                <span>PAR 30 is <?= e(number_format($par30Pct, 1)) ?>% — within the conventional 5% limit.</span>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($canFinancial): ?>
        <!-- CAPITAL & LIQUIDITY (Uganda Tier 4) -->
        <div class="ac-card">
            <div class="ac-card-head">
                <div class="ttl">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    <h2>Capital &amp; liquidity</h2>
                </div>
                <span class="ac-muted">Uganda Tier 4 SACCO minimums</span>
            </div>

            <div class="ac-recon">
                <div class="ac-sum">
                    <div class="l">Core capital / total assets</div>
                    <div class="v" style="<?= $capitalOk ? 'color:var(--g800);' : 'color:#c62828;' ?>">
                        <?= e(number_format($capitalRatio, 1)) ?>%
                    </div>
                    <div class="n">minimum 10% · <?= e($money($coreCapital)) ?> of <?= e($money($totalAssets)) ?></div>
                </div>
                <div class="ac-sum">
                    <div class="l">Liquidity</div>
                    <div class="v" style="<?= $liquidityOk ? 'color:var(--g800);' : 'color:#c62828;' ?>">
                        <?= e(number_format($liquidityRatio, 1)) ?>%
                    </div>
                    <div class="n">minimum 15% · <?= e($money($liquidAssets)) ?> cash &amp; bank against <?= e($money($shortTermLiabilities)) ?> owed</div>
                </div>
                <div class="ac-sum">
                    <div class="l">Surplus this year</div>
                    <div class="v" style="<?= $currentSurplus >= 0 ? 'color:var(--g800);' : 'color:#c62828;' ?>">
                        <?= e($money(abs($currentSurplus))) ?>
                    </div>
                    <div class="n"><?= $currentSurplus >= 0 ? 'surplus' : 'DEFICIT' ?> · only half counts as capital until audited</div>
                </div>
            </div>

            <?php if (!$capitalOk || !$liquidityOk): ?>
                <div class="ac-check bad">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span>
                        <?php if (!$capitalOk): ?>
                            <strong>Core capital is <?= e(number_format($capitalRatio, 1)) ?>% of assets, below the 10% minimum.</strong>
                            Distributions should stop and reserves be rebuilt.
                        <?php endif; ?>
                        <?php if (!$liquidityOk): ?>
                            <strong>Liquidity is <?= e(number_format($liquidityRatio, 1)) ?>%, below the 15% minimum.</strong>
                            The SACCO may not be able to meet withdrawals — a loan book is an asset, but you cannot
                            hand a member their savings back in other members' loans.
                        <?php endif; ?>
                    </span>
                </div>
            <?php else: ?>
                <div class="ac-check ok">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                    <span>Both above the Tier 4 minimums.</span>
                </div>
            <?php endif; ?>
        </div>

        <!-- OPERATIONS vs LEDGER -->
        <div class="ac-card">
            <div class="ac-card-head">
                <div class="ttl">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
                    <h2>Operations vs the ledger</h2>
                </div>
                <span class="ac-muted">Two independent records of the same money — they must agree</span>
            </div>

            <div class="ac-wrap">
                <table class="ac-table">
                    <thead>
                        <tr>
                            <th>Figure</th>
                            <th style="text-align:right">Operational tables</th>
                            <th style="text-align:right">General ledger</th>
                            <th style="text-align:right">Difference</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="<?= $savingsGap !== 0 ? 'overdue' : '' ?>">
                            <td>Member savings</td>
                            <td class="num" style="font-weight:500;"><?= e($money($opsSavings)) ?></td>
                            <td class="num" style="font-weight:500;"><?= e($money($glSavings)) ?></td>
                            <td class="num" style="<?= $savingsGap !== 0 ? 'color:#c62828;' : 'color:var(--h-muted);' ?>">
                                <?= $savingsGap === 0 ? '—' : e($money($savingsGap)) ?>
                            </td>
                        </tr>
                        <tr class="<?= $loansGap !== 0 ? 'overdue' : '' ?>">
                            <td>Loans outstanding</td>
                            <td class="num" style="font-weight:500;"><?= e($money($opsLoans)) ?></td>
                            <td class="num" style="font-weight:500;"><?= e($money($glLoans)) ?></td>
                            <td class="num" style="<?= $loansGap !== 0 ? 'color:#c62828;' : 'color:var(--h-muted);' ?>">
                                <?= $loansGap === 0 ? '—' : e($money($loansGap)) ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <?php if ($reconciled): ?>
                <div class="ac-check ok">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                    <span>Reconciled — the operational records and the ledger agree to the shilling.</span>
                </div>
            <?php else: ?>
                <div class="ac-check bad">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span>
                        <strong>The operational records and the ledger DISAGREE.</strong>
                        A money movement updated one and not the other — so either the balances members see are
                        wrong, or the financial statements are. Neither is acceptable. Check the
                        <a class="ac-link" href="/accounting/journal">journal</a> around the most recent transactions.
                    </span>
                </div>
            <?php endif; ?>

            <?php if ($openingBalanceEquity !== 0): ?>
                <div class="ac-check bad">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/></svg>
                    <span>
                        <strong>Opening Balance Equity is not zero (<?= e($money($openingBalanceEquity)) ?>).</strong>
                        It is only a temporary holding account for a ledger cutover; a balance there means an opening
                        figure was never allocated to the account it belongs to, and it is distorting equity and the
                        capital ratio above.
                    </span>
                </div>
            <?php endif; ?>
        </div>

        <!-- GROWTH -->
        <?php if ($trend !== []): ?>
            <div class="ac-card">
                <div class="ac-card-head">
                    <div class="ttl">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>
                        <h2>Six-month trend</h2>
                    </div>
                    <span class="ac-muted">Taken from the ledger, so it cannot disagree with the accounts</span>
                </div>

                <div class="ac-body">
                    <div style="display:flex;gap:18px;align-items:flex-end;justify-content:space-around;height:170px;padding:0 6px;">
                        <?php foreach ($trend as $t): ?>
                            <?php
                            $sH = (int) round(($t['savings'] / $trendMax) * 130);
                            $lH = (int) round(($t['loans'] / $trendMax) * 130);
                            ?>
                            <div style="display:flex;flex-direction:column;align-items:center;gap:6px;flex:1;">
                                <div style="display:flex;gap:4px;align-items:flex-end;height:130px;">
                                    <div title="Savings <?= e($money($t['savings'])) ?>"
                                         style="width:16px;height:<?= e((string) max(2, $sH)) ?>px;border-radius:4px 4px 0 0;background:linear-gradient(180deg,#43a047,#2e7d32);"></div>
                                    <div title="Loans <?= e($money($t['loans'])) ?>"
                                         style="width:16px;height:<?= e((string) max(2, $lH)) ?>px;border-radius:4px 4px 0 0;background:linear-gradient(180deg,#64b5f6,#1565c0);"></div>
                                </div>
                                <div style="font-size:.72rem;font-weight:700;color:var(--h-muted);"><?= e($t['label']) ?></div>
                                <div style="font-size:.68rem;color:var(--h-muted);"><?= e((string) $t['members']) ?> mbrs</div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div style="display:flex;gap:20px;justify-content:center;margin-top:16px;font-size:.78rem;color:var(--h-muted);">
                        <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#2e7d32;margin-right:6px;"></span>Member savings</span>
                        <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#1565c0;margin-right:6px;"></span>Loans outstanding</span>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <!-- REPORT LINKS -->
    <?php
    $groups = [];

    if ($canFinancial) {
        $groups['Financial statements'] = [
            ['Balance sheet', 'What the SACCO owns, owes, and what belongs to members, as at a date.', '/accounting/balance_sheet'],
            ['Income statement', 'Income less expenses for a period — the surplus or deficit.', '/accounting/income_statement'],
            ['Trial balance', 'Every account on its normal side; proves the ledger balances.', '/accounting/trial_balance'],
            ['General ledger', 'Every line for one account, with the balance carried down.', '/accounting/ledger'],
            ['Journal', 'Every entry posted, and what caused it.', '/accounting/journal'],
            ['Chart of accounts', 'The full account structure with balances.', '/accounting/chart_of_accounts'],
        ];
    }

    $groups['Operational reports'] = [
        ['Loan book', 'Loans by status, outstanding balances, and arrears.', '/loans/list'],
        ['Repayments', 'Every repayment, with cash-vs-savings reconciliation.', '/repayments/list'],
        ['Savings accounts', 'Balances across every savings account.', '/savings/accounts'],
        ['Shares', 'Member shareholdings and share capital.', '/shares/list'],
        ['Members', 'The full member register with status.', '/members/list'],
        ['Fixed assets', 'The asset register and net book values.', '/assets/list'],
    ];
    ?>

    <?php foreach ($groups as $groupName => $items): ?>
        <div class="ac-card">
            <div class="ac-card-head">
                <div class="ttl"><h2><?= e($groupName) ?></h2></div>
            </div>
            <div class="ac-body">
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:12px;">
                    <?php foreach ($items as [$title, $desc, $href]): ?>
                        <a href="<?= e($href) ?>" class="ac-report-link">
                            <div class="t"><?= e($title) ?></div>
                            <div class="d"><?= e($desc) ?></div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
