<?php

declare(strict_types=1);

/**
 * src/accounting/ledger.php
 * (GET /accounting/ledger?account=CODE&from=YYYY-MM-DD&to=YYYY-MM-DD)
 *
 * The general ledger for a single account: every line that touched it, in date
 * order, with a running balance carried down the page — the way a bookkeeper
 * reads an account.
 *
 * TWO THINGS THAT WERE WRONG HERE:
 *
 * 1. The account picker used an inline onchange="this.form.submit()". Our
 *    Content-Security-Policy is script-src 'self' with no 'unsafe-inline', so the
 *    browser BLOCKED it, and the only submit button was inside a <noscript> block
 *    which never renders when JavaScript is on. You could pick an account and
 *    nothing would happen — ever. The page was completely unusable in production.
 *    The picker now has a real submit button, and the JS lives in an external file.
 *
 * 2. There was no opening balance. Once a date filter exists, a ledger that starts
 *    its running total from zero mid-history is worse than useless — every figure
 *    in the balance column is wrong. The balance BROUGHT FORWARD from before the
 *    period is now the first row, and the closing balance is proven as
 *    opening + movements.
 *
 * The running balance follows the account's normal side: an asset ledger rises
 * with debits, a liability ledger rises with credits.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Database;
use App\Core\FinancialPeriod;
use App\Core\JournalService;
use App\Core\LedgerReport;
use App\Core\Money;
use App\Core\TenantContext;

require_login();
require_permission('accounting.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$accounts = Database::scoped(
    'SELECT id, code, name, account_type FROM chart_of_accounts WHERE {tenant_scope} ORDER BY code'
)->fetchAll();

$selectedCode = (string) ($_GET['account'] ?? '');
$selectedAccount = null;
foreach ($accounts as $a) {
    if ($a['code'] === $selectedCode) {
        $selectedAccount = $a;
        break;
    }
}

[$from, $to] = FinancialPeriod::range($tenant, $_GET['from'] ?? null, $_GET['to'] ?? null);

$lines = [];
$opening = 0;
$closing = 0;
$periodDebits = 0;
$periodCredits = 0;
$debitNormal = false;

if ($selectedAccount !== null) {
    $accountId = (int) $selectedAccount['id'];
    $type = (string) $selectedAccount['account_type'];
    $debitNormal = JournalService::isDebitNormal($type);

    $opening = LedgerReport::openingBalance($tenant->id(), $accountId, $type, $from);
    $lines = LedgerReport::accountLines($tenant->id(), $accountId, $from, $to);

    foreach ($lines as $l) {
        $periodDebits += (int) $l['debit_minor'];
        $periodCredits += (int) $l['credit_minor'];
    }

    $movement = $debitNormal
        ? $periodDebits - $periodCredits
        : $periodCredits - $periodDebits;
    $closing = $opening + $movement;
}

$pageTitle = 'General ledger';
$activeNavItem = 'accounting';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/accounting.css">

<main class="app-content ac" id="main-content">

    <div class="ac-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                General ledger
            </h1>
            <p>Every line that touched an account, with the balance carried down.</p>
        </div>
        <?php if ($selectedAccount !== null): ?>
            <div class="ac-pills">
                <div class="ac-pill"><span class="n"><?= e($money($opening)) ?></span><span class="l">Opening</span></div>
                <div class="ac-pill"><span class="n"><?= e($money($closing)) ?></span><span class="l">Closing</span></div>
            </div>
        <?php endif; ?>
    </div>

    <div class="ac-card">
        <!-- No inline handlers: our CSP is script-src 'self'. A real submit button
             works with JS off; accounting-filters.js auto-submits when it is on. -->
        <form class="ac-tools" method="GET" action="/accounting/ledger" id="ac-filter-form">
            <div class="ac-tl">
                <div class="ac-dates">
                    <div class="f">
                        <label for="account">Account</label>
                        <select name="account" id="account" style="min-width:280px;">
                            <option value="">Select an account…</option>
                            <?php foreach ($accounts as $a): ?>
                                <option value="<?= e($a['code']) ?>" <?= $selectedCode === $a['code'] ? 'selected' : '' ?>>
                                    <?= e($a['code'] . ' · ' . $a['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="f">
                        <label for="from">From</label>
                        <input type="date" id="from" name="from" value="<?= e($from) ?>" max="<?= e(date('Y-m-d')) ?>">
                    </div>
                    <div class="f">
                        <label for="to">To</label>
                        <input type="date" id="to" name="to" value="<?= e($to) ?>" max="<?= e(date('Y-m-d')) ?>">
                    </div>
                </div>
                <button type="submit" class="hbtn hbtn-outline">View</button>
            </div>
            <?php if ($selectedAccount !== null): ?>
                <div class="ac-tr">
                    <a class="hbtn hbtn-pdf" href="/accounting/export?report=ledger&format=pdf&account=<?= e($selectedCode) ?>&from=<?= e($from) ?>&to=<?= e($to) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                        PDF
                    </a>
                    <a class="hbtn hbtn-csv" href="/accounting/export?report=ledger&format=csv&account=<?= e($selectedCode) ?>&from=<?= e($from) ?>&to=<?= e($to) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        Excel / CSV
                    </a>
                </div>
            <?php endif; ?>
        </form>

        <?php if ($selectedAccount === null): ?>
            <div class="ac-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                <p>Choose an account</p>
                <span>Pick one above to see every line that hit it.</span>
            </div>
        <?php else: ?>
            <div class="ac-stmt-head">
                <div class="org"><?= e($selectedAccount['code'] . ' · ' . $selectedAccount['name']) ?></div>
                <div class="ttl"><?= e((string) $selectedAccount['account_type']) ?> · <?= $debitNormal ? 'debit-normal' : 'credit-normal' ?></div>
                <div class="per"><?= e(date('j F Y', strtotime($from))) ?> to <?= e(date('j F Y', strtotime($to))) ?></div>
            </div>

            <div class="ac-wrap">
                <table class="ac-table">
                    <thead>
                        <tr>
                            <th style="width:110px">Date</th>
                            <th>Memo</th>
                            <th style="width:110px">Source</th>
                            <th style="text-align:right;width:130px">Debit</th>
                            <th style="text-align:right;width:130px">Credit</th>
                            <th style="text-align:right;width:140px">Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="op">
                            <td colspan="5">Balance brought forward</td>
                            <td class="num"><?= e($money($opening)) ?></td>
                        </tr>

                        <?php if ($lines === []): ?>
                            <tr>
                                <td colspan="6" class="ac-muted" style="text-align:center;padding:26px;">
                                    No movement on this account between
                                    <?= e(date('j M Y', strtotime($from))) ?> and <?= e(date('j M Y', strtotime($to))) ?>.
                                </td>
                            </tr>
                        <?php endif; ?>

                        <?php
                        $running = $opening;
                        foreach ($lines as $line):
                            $d = (int) $line['debit_minor'];
                            $c = (int) $line['credit_minor'];
                            $running += $debitNormal ? ($d - $c) : ($c - $d);
                        ?>
                            <tr>
                                <td class="ac-muted" style="white-space:nowrap;"><?= e(date('d M Y', strtotime((string) $line['entry_date']))) ?></td>
                                <td><?= e((string) ($line['memo'] ?? '—')) ?></td>
                                <td>
                                    <span class="ac-src <?= $line['source_type'] === null ? 'manual' : '' ?>">
                                        <?= e($line['source_type'] !== null ? str_replace('_', ' ', (string) $line['source_type']) : 'manual') ?>
                                    </span>
                                </td>
                                <td class="num" style="font-weight:500;"><?= $d > 0 ? e($money($d)) : '' ?></td>
                                <td class="num" style="font-weight:500;"><?= $c > 0 ? e($money($c)) : '' ?></td>
                                <td class="num"><?= e($money($running)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="cl">
                            <td colspan="3">Closing balance</td>
                            <td class="num"><?= e($money($periodDebits)) ?></td>
                            <td class="num"><?= e($money($periodCredits)) ?></td>
                            <td class="num"><?= e($money($closing)) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <p class="ac-note">
                The balance column follows this account's normal side, so
                <?= $debitNormal ? 'debits increase it and credits reduce it' : 'credits increase it and debits reduce it' ?>.
                Closing = opening <?= e($money($opening)) ?> plus the movement in this period — which is why the
                brought-forward figure has to be there: without it every balance below would be wrong.
            </p>
        <?php endif; ?>
    </div>
</main>

<script src="/js/accounting-filters.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
