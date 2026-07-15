<?php

declare(strict_types=1);

/**
 * src/income/list.php (GET /income/list)
 *
 * Other income the SACCO receives outside the automated flows — membership fees,
 * loan processing fees, fines. Recording it posts to the ledger IMMEDIATELY:
 * Dr Cash/Bank, Cr the matching income account. There is no approval step, because
 * money coming IN carries far less risk than money going out.
 *
 * CORRECTIONS. Because it posts immediately, a mistake is already in the accounts.
 * The fix is never an edit — a posted ledger entry cannot be edited without
 * destroying the integrity of every report built on it. Instead the entry is
 * REVERSED and, if it was merely wrong rather than imaginary, the corrected figures
 * are posted fresh. Both stay visible here, which is exactly the point: the numbers
 * end up right AND anyone can see what happened.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\Database;
use App\Core\FinancialPeriod;
use App\Core\Money;
use App\Core\Paginator;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('income.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$canRecord = RoleChecker::hasPermission((int) SessionManager::roleId(), 'income.record');

[$from, $to] = FinancialPeriod::range($tenant, $_GET['from'] ?? null, $_GET['to'] ?? null);

$categoryLabels = [
    'membership_fee' => 'Membership fee',
    'loan_processing_fee' => 'Loan processing fee',
    'fine' => 'Fine / penalty',
    'interest_income' => 'Interest income',
    'other' => 'Other income',
];

$category = (string) ($_GET['category'] ?? '');
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$conditions = ['ir.received_on >= :from_date', 'ir.received_on <= :to_date', 'ir.{tenant_scope}'];
$params = ['from_date' => $from, 'to_date' => $to];

if (isset($categoryLabels[$category])) {
    $conditions[] = 'ir.category = :cat';
    $params['cat'] = $category;
}
if ($search !== '') {
    $conditions[] = 'ir.description LIKE :q_desc';
    $params['q_desc'] = '%' . $search . '%';
}
$where = implode(' AND ', $conditions);

$totalCount = (int) Database::scoped("SELECT COUNT(*) AS c FROM income_records ir WHERE {$where}", $params)->fetch()['c'];
$paginator = Paginator::fromRequest($totalCount, 20);

$records = Database::scoped(
    "SELECT ir.uuid, ir.category, ir.amount_minor, ir.received_into, ir.description, ir.received_on,
            ir.status, ir.reversal_reason, ir.replaces_id, ir.replaced_by_id,
            u.full_name AS recorded_by_name, rv.full_name AS reversed_by_name
     FROM income_records ir
     JOIN users u ON u.id = ir.recorded_by
     LEFT JOIN users rv ON rv.id = ir.reversed_by
     WHERE {$where}
     ORDER BY ir.received_on DESC, ir.id DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

// Only LIVE entries count toward income. A reversed or corrected entry has been
// cancelled in the ledger, so including it here would contradict the accounts.
$liveTotal = (int) Database::scoped(
    "SELECT COALESCE(SUM(amount_minor),0) s FROM income_records
     WHERE status = 'posted' AND received_on >= :from_date AND received_on <= :to_date AND {tenant_scope}",
    ['from_date' => $from, 'to_date' => $to]
)->fetch()['s'];

$reversedCount = (int) Database::scoped(
    "SELECT COUNT(*) c FROM income_records
     WHERE status <> 'posted' AND received_on >= :from_date AND received_on <= :to_date AND {tenant_scope}",
    ['from_date' => $from, 'to_date' => $to]
)->fetch()['c'];

$pageTitle = 'Income';
$activeNavItem = 'income';
$successMessage = flash_get('income_success');
$errorMessage = flash_get('income_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/income.css">

<main class="app-content in" id="main-content">

    <div class="in-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                Income
            </h1>
            <p>Fees, fines and sundry income. Posts to the ledger the moment it is recorded.</p>
        </div>
        <div class="in-pills">
            <div class="in-pill"><span class="n"><?= e($money($liveTotal)) ?></span><span class="l">In this period</span></div>
            <?php if ($canRecord): ?>
                <a class="in-cta" href="/income/create">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Record income
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="in-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="in-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="in-card">
        <form class="in-tools" method="GET" action="/income/list">
            <div class="in-tl">
                <div class="in-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search notes…" autocomplete="off">
                </div>
                <div class="in-dates">
                    <div class="f">
                        <label for="from">From</label>
                        <input type="date" id="from" name="from" value="<?= e($from) ?>" max="<?= e(date('Y-m-d')) ?>">
                    </div>
                    <div class="f">
                        <label for="to">To</label>
                        <input type="date" id="to" name="to" value="<?= e($to) ?>" max="<?= e(date('Y-m-d')) ?>">
                    </div>
                </div>
                <select class="in-select" name="category" aria-label="Category">
                    <option value="">All categories</option>
                    <?php foreach ($categoryLabels as $k => $lbl): ?>
                        <option value="<?= e($k) ?>" <?= $category === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="hbtn hbtn-outline">Filter</button>
            </div>
            <div class="in-tr">
                <span class="in-count"><?= e((string) $totalCount) ?> record<?= $totalCount === 1 ? '' : 's' ?></span>
            </div>
        </form>

        <?php if ($reversedCount > 0): ?>
            <div class="in-warn" style="margin:16px 20px 0;">
                <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span>
                    <?= e((string) $reversedCount) ?> entr<?= $reversedCount === 1 ? 'y has' : 'ies have' ?> been reversed or corrected
                    in this period. They are shown struck through and do <strong>not</strong> count toward the total above —
                    an equal and opposite entry cancelled them in the ledger. They stay on the record deliberately, so the
                    correction can always be traced.
                </span>
            </div>
        <?php endif; ?>

        <?php if ($records === []): ?>
            <div class="in-empty">
                <p>No income recorded</p>
                <span>Nothing between <?= e(date('j M Y', strtotime($from))) ?> and <?= e(date('j M Y', strtotime($to))) ?>.</span>
            </div>
        <?php else: ?>
            <div class="in-wrap">
                <table class="in-table">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th style="width:110px">Received</th>
                            <th style="width:80px">Into</th>
                            <th style="text-align:right;width:140px">Amount</th>
                            <th style="width:140px">Recorded by</th>
                            <th style="width:110px">Status</th>
                            <?php if ($canRecord): ?><th style="width:80px"></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($records as $r): ?>
                            <?php $isDead = $r['status'] !== 'posted'; ?>
                            <tr class="<?= $isDead ? 'in-row-dead' : '' ?>">
                                <td>
                                    <span class="in-link" style="font-weight:600;"><?= e($categoryLabels[$r['category']] ?? (string) $r['category']) ?></span>
                                    <?php if (!empty($r['description'])): ?>
                                        <div class="in-sub"><?= e((string) $r['description']) ?></div>
                                    <?php endif; ?>
                                    <?php if ($isDead && !empty($r['reversal_reason'])): ?>
                                        <div class="in-note">
                                            <strong><?= $r['status'] === 'corrected' ? 'Corrected' : 'Reversed' ?></strong>
                                            by <?= e((string) ($r['reversed_by_name'] ?? '—')) ?>:
                                            <?= e((string) $r['reversal_reason']) ?>
                                        </div>
                                    <?php elseif (!empty($r['replaces_id'])): ?>
                                        <div class="in-note">Correction of an earlier entry.</div>
                                    <?php endif; ?>
                                </td>
                                <td class="in-muted" style="white-space:nowrap;"><?= e(date('d M Y', strtotime((string) $r['received_on']))) ?></td>
                                <td class="in-muted"><?= e(ucfirst((string) $r['received_into'])) ?></td>
                                <td class="num"><?= e($money((int) $r['amount_minor'])) ?></td>
                                <td class="in-muted"><?= e((string) $r['recorded_by_name']) ?></td>
                                <td><span class="in-badge <?= e((string) $r['status']) ?>"><?= e((string) $r['status']) ?></span></td>
                                <?php if ($canRecord): ?>
                                    <td>
                                        <?php if (!$isDead): ?>
                                            <div class="in-rowacts">
                                                <a class="in-iconbtn" href="/income/edit?uuid=<?= e((string) $r['uuid']) ?>" title="Correct this entry" aria-label="Correct this entry">
                                                    <svg viewBox="0 0 24 24"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.12 2.12 0 0 1 3 3L12 15l-4 1 1-4z"/></svg>
                                                </a>
                                            </div>
                                        <?php else: ?>
                                            <span class="in-muted" style="font-size:.75rem;">—</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="cl">
                            <td colspan="3" style="font-weight:800;">Total (live entries only)</td>
                            <td class="num" style="font-weight:800;"><?= e($money($liveTotal)) ?></td>
                            <td colspan="<?= $canRecord ? 3 : 2 ?>"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <div class="in-pager">
                <span class="in-pager-info">Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?></span>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
