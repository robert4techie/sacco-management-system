<?php

declare(strict_types=1);

/**
 * src/accounting/chart_of_accounts.php (GET /accounting/chart_of_accounts)
 *
 * The chart of accounts — the SACCO's filing system for money — grouped by type,
 * each account showing its current balance and linking to its ledger.
 *
 * Showing balances here matters. A chart of accounts with no figures is a list of
 * names; with figures it is the fastest way to see where the money actually sits.
 *
 * The five types, in plain terms:
 *   ASSET      what the SACCO owns or is owed (cash, bank, loans out to members)
 *   LIABILITY  what the SACCO owes (members' savings — the SACCO must give them back)
 *   EQUITY     the members' stake (share capital, reserves)
 *   INCOME     what the SACCO earns (interest on loans, fees)
 *   EXPENSE    what it costs to run (salaries, rent)
 *
 * System accounts are flagged: operations post to them automatically, so they
 * cannot be removed without breaking the automated bookkeeping.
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
use App\Core\TenantContext;

require_login();
require_permission('accounting.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$today = date('Y-m-d');

$accounts = Database::scoped(
    'SELECT id, code, name, description, account_type, is_system, status
     FROM chart_of_accounts WHERE {tenant_scope} ORDER BY code'
)->fetchAll();

// Balances as at today, keyed by account id.
$balances = [];
foreach (LedgerReport::balances($tenant->id(), null, $today) as $b) {
    $balances[$b['id']] = LedgerReport::normalBalance($b['account_type'], $b['debits'], $b['credits']);
}

$grouped = ['asset' => [], 'liability' => [], 'equity' => [], 'income' => [], 'expense' => []];
$typeTotals = ['asset' => 0, 'liability' => 0, 'equity' => 0, 'income' => 0, 'expense' => 0];

foreach ($accounts as $a) {
    $type = (string) $a['account_type'];
    if (!isset($grouped[$type])) {
        continue;
    }
    $a['balance'] = $balances[(int) $a['id']] ?? 0;
    $grouped[$type][] = $a;
    $typeTotals[$type] += $a['balance'];
}

$typeLabels = [
    'asset' => ['Assets', 'What the SACCO owns or is owed'],
    'liability' => ['Liabilities', 'What the SACCO owes — including members\' savings'],
    'equity' => ['Equity', 'The members\' stake in the SACCO'],
    'income' => ['Income', 'What the SACCO earns'],
    'expense' => ['Expenses', 'What it costs to run'],
];

$pageTitle = 'Chart of accounts';
$activeNavItem = 'accounting';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/accounting.css">

<main class="app-content ac" id="main-content">

    <div class="ac-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3v18h18"/><rect x="7" y="12" width="3" height="6"/><rect x="12" y="8" width="3" height="10"/><rect x="17" y="5" width="3" height="13"/></svg>
                Chart of accounts
            </h1>
            <p>Every account the SACCO keeps, and what sits in it today.</p>
        </div>
        <div class="ac-pills">
            <div class="ac-pill"><span class="n"><?= e((string) count($accounts)) ?></span><span class="l">Accounts</span></div>
            <div class="ac-pill"><span class="n"><?= e($money($typeTotals['asset'])) ?></span><span class="l">Total assets</span></div>
        </div>
    </div>

    <?php foreach ($typeLabels as $type => [$label, $blurb]): ?>
        <?php if ($grouped[$type] === []) { continue; } ?>
        <div class="ac-card">
            <div class="ac-card-head">
                <div class="ttl">
                    <span class="ac-atype <?= e($type) ?>"><?= e($type) ?></span>
                    <h2><?= e($label) ?></h2>
                </div>
                <span class="ac-muted"><?= e($blurb) ?> · <strong><?= e($money($typeTotals[$type])) ?></strong></span>
            </div>

            <div class="ac-wrap">
                <table class="ac-table">
                    <tbody>
                        <?php foreach ($grouped[$type] as $a): ?>
                            <tr>
                                <td class="ac-muted" style="width:70px;font-variant-numeric:tabular-nums;"><?= e((string) $a['code']) ?></td>
                                <td>
                                    <a class="ac-link" href="/accounting/ledger?account=<?= e((string) $a['code']) ?>"><?= e((string) $a['name']) ?></a>
                                    <?php if ((int) $a['is_system'] === 1): ?>
                                        <span class="ac-src" style="margin-left:7px;">system</span>
                                    <?php endif; ?>
                                    <?php if ($a['status'] !== 'active'): ?>
                                        <span class="ac-src" style="margin-left:5px;"><?= e((string) $a['status']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($a['description'])): ?>
                                        <div class="ac-sub"><?= e((string) $a['description']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="num" style="width:170px;"><?= e($money((int) $a['balance'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endforeach; ?>

    <p class="ac-note" style="max-width:760px;border-radius:12px;border:1px solid var(--h-line);">
        Balances are shown on each account's normal side, so every figure reads as a positive number.
        In a SACCO, members' savings appear as a <strong>liability</strong> — the money is owed back to them —
        while loans out to members are an <strong>asset</strong>. If that feels back-to-front, it is simply what
        it means to be a deposit-taking institution.
    </p>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
