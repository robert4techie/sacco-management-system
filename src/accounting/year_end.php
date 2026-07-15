<?php

declare(strict_types=1);

/**
 * src/accounting/year_end.php (GET /accounting/year_end)
 *
 * The year-end close.
 *
 * Income and expense accounts are TEMPORARY — they measure one year's trading and
 * must be emptied at the end of it. What they net out to, the surplus, moves into
 * Retained Earnings, which is permanent.
 *
 * Then 10% of that surplus goes to the STATUTORY RESERVE. In Uganda this is
 * mandatory and it happens BEFORE any dividend — it is not optional, not a board
 * decision, and not something a members' vote can waive. The reserve is the members'
 * own buffer against future losses.
 *
 * Only what is left in Retained Earnings can ever be paid out as a dividend.
 *
 * The page shows exactly what will be posted before anything is.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\Money;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\YearEndService;

require_login();
require_permission('accounting.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$canClose = RoleChecker::hasPermission((int) SessionManager::roleId(), 'accounting.manage');

$years = YearEndService::years($tenant->id());

// Default to the most recent year that is over and not yet closed.
$selectable = [];
foreach ($years as $y) {
    if (!$y['closed'] && $y['year'] < (int) date('Y')) {
        $selectable[] = $y['year'];
    }
}

$selectedYear = filter_var($_GET['year'] ?? '', FILTER_VALIDATE_INT);
if ($selectedYear === false || $selectedYear < 2000 || $selectedYear > 2100) {
    $selectedYear = $selectable !== [] ? max($selectable) : (int) date('Y') - 1;
}

$preview = YearEndService::preview($tenant->id(), $selectedYear);
$yearIsOver = $preview['period_end'] < date('Y-m-d');
$hasActivity = $preview['income_accounts'] !== [] || $preview['expense_accounts'] !== [];
$canCloseThis = $canClose && $yearIsOver && $hasActivity && !$preview['already_closed'];

$pageTitle = 'Year-end close';
$activeNavItem = 'accounting';
$successMessage = flash_get('accounting_success');
$errorMessage = flash_get('accounting_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/accounting.css">

<main class="app-content ac" id="main-content">

    <div class="ac-head">
        <div>
            <h1>Year-end close</h1>
            <p>Empty the year's income and expenses into retained earnings, and set the statutory reserve aside.</p>
        </div>
        <form method="GET" action="/accounting/year_end" class="ac-tl">
            <select class="ac-select" name="year" aria-label="Financial year">
                <?php
                $yearOptions = array_column($years, 'year');
                if (!in_array($selectedYear, $yearOptions, true)) {
                    $yearOptions[] = $selectedYear;
                }
                rsort($yearOptions);
                foreach ($yearOptions as $y):
                ?>
                    <option value="<?= e((string) $y) ?>" <?= $y === $selectedYear ? 'selected' : '' ?>><?= e((string) $y) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="hbtn hbtn-outline">View</button>
        </form>
    </div>

    <?php if ($successMessage !== null): ?><div class="ac-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="ac-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <?php if ($preview['already_closed']): ?>
        <div class="ac-alert ok">
            <strong><?= e((string) $selectedYear) ?> is closed</strong> — closed on
            <?= e(date('j M Y', strtotime((string) $preview['closed_at']))) ?>.
            The year is locked: nothing can be posted into it. Its figures are final.
        </div>
    <?php elseif (!$yearIsOver): ?>
        <div class="ac-alert warn">
            <strong><?= e((string) $selectedYear) ?> is not over yet.</strong>
            A year can only be closed once it has ended — closing it early would sweep a partial year's trading into
            retained earnings, and everything posted afterwards would pile up in accounts that were supposed to be
            empty. The figures below are how it stands so far.
        </div>
    <?php elseif (!$hasActivity): ?>
        <div class="ac-alert warn">There is no income or expenditure recorded in <?= e((string) $selectedYear) ?>. There is nothing to close.</div>
    <?php endif; ?>

    <div class="ac-grid-2">
        <div class="ac-card">
            <div class="ac-card-head"><div class="ttl"><h2>Income for <?= e((string) $selectedYear) ?></h2></div></div>
            <div class="ac-wrap">
                <table class="ac-table">
                    <tbody>
                        <?php foreach ($preview['income_accounts'] as $a): ?>
                            <tr>
                                <td><span class="ac-code"><?= e($a['code']) ?></span> <?= e($a['name']) ?></td>
                                <td class="num"><?= e($money($a['balance_minor'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($preview['income_accounts'] === []): ?>
                            <tr><td colspan="2" class="ac-muted">No income recorded.</td></tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr class="cl">
                            <td style="font-weight:800;">Total income</td>
                            <td class="num" style="font-weight:800;"><?= e($money($preview['income_minor'])) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <div class="ac-card">
            <div class="ac-card-head"><div class="ttl"><h2>Expenses for <?= e((string) $selectedYear) ?></h2></div></div>
            <div class="ac-wrap">
                <table class="ac-table">
                    <tbody>
                        <?php foreach ($preview['expense_accounts'] as $a): ?>
                            <tr>
                                <td><span class="ac-code"><?= e($a['code']) ?></span> <?= e($a['name']) ?></td>
                                <td class="num"><?= e($money($a['balance_minor'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($preview['expense_accounts'] === []): ?>
                            <tr><td colspan="2" class="ac-muted">No expenses recorded.</td></tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr class="cl">
                            <td style="font-weight:800;">Total expenses</td>
                            <td class="num" style="font-weight:800;"><?= e($money($preview['expense_minor'])) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    <?php $net = $preview['net_surplus_minor']; ?>

    <div class="ac-card">
        <div class="ac-card-head">
            <div class="ttl"><h2>What closing <?= e((string) $selectedYear) ?> will do</h2></div>
            <span class="ac-muted">Posted on <?= e(date('j M Y', strtotime($preview['period_end']))) ?></span>
        </div>
        <div class="ac-wrap">
            <table class="ac-table">
                <tbody>
                    <tr>
                        <td>
                            <strong>Net <?= $net >= 0 ? 'surplus' : 'deficit' ?> for the year</strong>
                            <div class="ac-sub">Income <?= e($money($preview['income_minor'])) ?> less expenses <?= e($money($preview['expense_minor'])) ?></div>
                        </td>
                        <td class="num <?= $net >= 0 ? '' : 'neg' ?>" style="font-weight:800;font-size:1.02rem;">
                            <?= e($money(abs($net))) ?>
                        </td>
                    </tr>
                    <tr>
                        <td>
                            <strong>Statutory reserve (<?= e((string) $preview['reserve_pct']) ?>% of surplus)</strong>
                            <div class="ac-sub">
                                <?php if ($net > 0): ?>
                                    Mandatory in Uganda, and taken <strong>before</strong> any dividend. It is not
                                    optional, not a board decision, and not something a members' vote can waive — the
                                    reserve is the members' own buffer against future losses.
                                <?php else: ?>
                                    Nothing is reserved on a deficit. You cannot set aside a share of a loss, and taking
                                    it anyway would only deepen a hole the SACCO is already in.
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="num" style="font-weight:700;"><?= e($money($preview['statutory_reserve_minor'])) ?></td>
                    </tr>
                    <tr>
                        <td>
                            <strong>To retained earnings</strong>
                            <div class="ac-sub">What is left — and the <em>only</em> money a dividend can ever be paid out of.</div>
                        </td>
                        <td class="num" style="font-weight:700;"><?= e($money($preview['retained_minor'])) ?></td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr class="cl">
                        <td>
                            <strong>Retained earnings after the close</strong>
                            <div class="ac-sub">Was <?= e($money($preview['retained_before_minor'])) ?> before.</div>
                        </td>
                        <td class="num" style="font-weight:800;font-size:1.05rem;"><?= e($money($preview['retained_after_minor'])) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <?php if ($canCloseThis): ?>
            <div class="ac-body" style="border-top:2px solid var(--h-line);background:linear-gradient(180deg,#fffdf5,#fff);">
                <div class="ac-warn">
                    <svg viewBox="0 0 24 24"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span>
                        <strong>This cannot be undone, and it locks the year.</strong>
                        Once <?= e((string) $selectedYear) ?> is closed, <strong>nothing can ever be posted into it
                        again</strong> — no late expense, no forgotten fee, no correction. That is the whole point: a
                        year whose figures can still change is a year that was never really closed. Make sure everything
                        for <?= e((string) $selectedYear) ?> is in the books first.
                    </span>
                </div>

                <form method="POST" action="/accounting/year_end" data-guard-resubmit>
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('accounting.year_end')) ?>">
                    <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                    <input type="hidden" name="financial_year" value="<?= e((string) $selectedYear) ?>">

                    <div class="hfld" style="max-width:280px;">
                        <label for="confirm">Type <strong><?= e((string) $selectedYear) ?></strong> to confirm</label>
                        <input type="text" id="confirm" name="confirm" required autocomplete="off"
                               inputmode="numeric" placeholder="<?= e((string) $selectedYear) ?>">
                    </div>

                    <button type="submit" class="hsubmit" style="max-width:300px;" data-loading-text="Closing…">
                        Close <?= e((string) $selectedYear) ?>
                    </button>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($years !== []): ?>
        <div class="ac-card">
            <div class="ac-card-head"><div class="ttl"><h2>Financial years</h2></div></div>
            <div class="ac-wrap">
                <table class="ac-table">
                    <thead>
                        <tr><th>Year</th><th style="text-align:right;">Net surplus</th><th style="width:150px;">Status</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($years as $y): ?>
                            <tr>
                                <td><a class="ac-link" href="/accounting/year_end?year=<?= e((string) $y['year']) ?>"><?= e((string) $y['year']) ?></a></td>
                                <td class="num">
                                    <?= $y['net_surplus_minor'] !== null ? e($money($y['net_surplus_minor'])) : '<span class="ac-muted">—</span>' ?>
                                </td>
                                <td>
                                    <?php if ($y['closed']): ?>
                                        <span class="ac-badge ok">Closed &amp; locked</span>
                                    <?php elseif ($y['year'] >= (int) date('Y')): ?>
                                        <span class="ac-badge">In progress</span>
                                    <?php else: ?>
                                        <span class="ac-badge warn">Open — needs closing</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
