<?php

declare(strict_types=1);

/**
 * src/expenses/list.php (GET /expenses/list)
 *
 * Operating expenses under maker-checker: one person requests, a DIFFERENT person
 * approves. Approval is the moment money actually leaves — it posts the ledger
 * entry and marks the expense paid — so the two roles are deliberately separated.
 * One person should never be able to both authorise and pay a spend.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\Paginator;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();
require_permission('expenses.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$roleId = (int) SessionManager::roleId();
$canRequest = RoleChecker::hasPermission($roleId, 'expenses.request');
$canApprove = RoleChecker::hasPermission($roleId, 'expenses.approve');

$validStatuses = ['pending_approval', 'approved', 'rejected', 'paid'];
$statusFilter = in_array($_GET['status'] ?? '', $validStatuses, true) ? (string) $_GET['status'] : null;
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$conditions = ['e.{tenant_scope}'];
$params = [];

if ($statusFilter !== null) {
    $conditions[] = 'e.status = :status';
    $params['status'] = $statusFilter;
}
if ($search !== '') {
    $conditions[] = '(e.category LIKE :q_cat OR e.description LIKE :q_desc)';
    $params['q_cat'] = '%' . $search . '%';
    $params['q_desc'] = '%' . $search . '%';
}
$where = implode(' AND ', $conditions);

$totalCount = (int) Database::scoped("SELECT COUNT(*) AS c FROM expenses e WHERE {$where}", $params)->fetch()['c'];
$paginator = Paginator::fromRequest($totalCount, 20);

$expenses = Database::scoped(
    "SELECT e.uuid, e.category, e.amount_minor, e.description, e.status, e.incurred_on, e.paid_from,
            u.full_name AS requested_by_name
     FROM expenses e JOIN users u ON u.id = e.requested_by
     WHERE {$where}
     ORDER BY e.created_at DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

// Counts per status, so the filter chips carry their own numbers and a pending
// queue can't be quietly ignored.
$counts = ['all' => 0, 'pending_approval' => 0, 'approved' => 0, 'paid' => 0, 'rejected' => 0];
foreach (Database::scoped('SELECT status, COUNT(*) c FROM expenses WHERE {tenant_scope} GROUP BY status')->fetchAll() as $r) {
    $counts[$r['status']] = (int) $r['c'];
    $counts['all'] += (int) $r['c'];
}

// Money actually spent = paid only. Pending expenses have not left the building.
$paidTotal = (int) Database::scoped(
    "SELECT COALESCE(SUM(amount_minor),0) s FROM expenses WHERE status = 'paid' AND {tenant_scope}"
)->fetch()['s'];
$pendingTotal = (int) Database::scoped(
    "SELECT COALESCE(SUM(amount_minor),0) s FROM expenses WHERE status = 'pending_approval' AND {tenant_scope}"
)->fetch()['s'];

$linkWith = static function (?string $status) use ($search): string {
    $q = array_filter(['status' => $status, 'q' => $search !== '' ? $search : null]);
    return '/expenses/list' . ($q === [] ? '' : '?' . http_build_query($q));
};

$pageTitle = 'Expenses';
$activeNavItem = 'expenses';
$successMessage = flash_get('expenses_success');
$errorMessage = flash_get('expenses_error');

$statusLabels = [
    'all' => 'All', 'pending_approval' => 'Pending', 'approved' => 'Approved',
    'paid' => 'Paid', 'rejected' => 'Rejected',
];

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/expenses.css">

<main class="app-content ex" id="main-content">

    <div class="ex-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
                Expenses
            </h1>
            <p>One person requests, another approves. Approval is when the money leaves.</p>
        </div>
        <div class="ex-pills">
            <div class="ex-pill"><span class="n"><?= e($money($paidTotal)) ?></span><span class="l">Paid</span></div>
            <div class="ex-pill"><span class="n"><?= e($money($pendingTotal)) ?></span><span class="l">Awaiting approval</span></div>
            <?php if ($canRequest): ?>
                <a class="ex-cta" href="/expenses/create">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Record expense
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="ex-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="ex-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <?php if ($canApprove && $counts['pending_approval'] > 0 && $statusFilter !== 'pending_approval'): ?>
        <div class="ex-alert ok">
            <?= e((string) $counts['pending_approval']) ?> expense<?= $counts['pending_approval'] === 1 ? '' : 's' ?>
            awaiting your approval — <a class="ex-link" href="<?= e($linkWith('pending_approval')) ?>">review them</a>.
        </div>
    <?php endif; ?>

    <div class="ex-card">
        <form class="ex-tools" method="GET" action="/expenses/list">
            <div class="ex-tl">
                <div class="ex-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search category or note…" autocomplete="off">
                </div>
                <?php if ($statusFilter !== null): ?>
                    <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
                <?php endif; ?>
                <button type="submit" class="hbtn hbtn-outline">Search</button>
            </div>
            <div class="ex-tr">
                <span class="ex-count"><?= e((string) $totalCount) ?> expense<?= $totalCount === 1 ? '' : 's' ?></span>
            </div>
        </form>

        <div class="ex-chips">
            <?php foreach ($statusLabels as $key => $label): ?>
                <?php $isActive = ($statusFilter ?? 'all') === $key; ?>
                <a class="ex-chip <?= $isActive ? 'active' : '' ?>"
                   href="<?= e($linkWith($key === 'all' ? null : $key)) ?>">
                    <?= e($label) ?> <span class="c"><?= e((string) ($counts[$key] ?? 0)) ?></span>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if ($expenses === []): ?>
            <div class="ex-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
                <p>No expenses</p>
                <span><?= $statusFilter !== null || $search !== '' ? 'Nothing matches that filter.' : 'Nothing has been recorded yet.' ?></span>
            </div>
        <?php else: ?>
            <div class="ex-wrap">
                <table class="ex-table">
                    <thead>
                        <tr>
                            <th>Expense</th>
                            <th style="width:110px">Incurred</th>
                            <th style="width:90px">Paid from</th>
                            <th style="text-align:right;width:140px">Amount</th>
                            <th style="width:150px">Requested by</th>
                            <th style="width:130px">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($expenses as $ex): ?>
                            <tr>
                                <td>
                                    <a class="ex-link" href="/expenses/view?uuid=<?= e((string) $ex['uuid']) ?>"><?= e((string) $ex['category']) ?></a>
                                    <?php if (!empty($ex['description'])): ?>
                                        <div class="ex-sub"><?= e((string) $ex['description']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="ex-muted" style="white-space:nowrap;"><?= e(date('d M Y', strtotime((string) $ex['incurred_on']))) ?></td>
                                <td class="ex-muted"><?= e(ucfirst((string) $ex['paid_from'])) ?></td>
                                <td class="num"><?= e($money((int) $ex['amount_minor'])) ?></td>
                                <td class="ex-muted"><?= e((string) $ex['requested_by_name']) ?></td>
                                <td>
                                    <span class="ex-badge <?= e((string) $ex['status']) ?>">
                                        <?= e(str_replace('_', ' ', (string) $ex['status'])) ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="ex-pager">
                <span class="ex-pager-info">Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?></span>
                <div class="ex-pages">
                    <?php
                    $cur = $paginator->currentPage();
                    $last = $paginator->totalPages();
                    $base = $linkWith($statusFilter);
                    $sep = str_contains($base, '?') ? '&' : '?';
                    ?>
                    <a class="ex-page <?= $paginator->hasPrevious() ? '' : 'disabled' ?>" href="<?= e($base . $sep . 'page=' . max(1, $cur - 1)) ?>">&lsaquo;</a>
                    <?php
                    $start = max(1, $cur - 2);
                    $end = min($last, $start + 4);
                    $start = max(1, $end - 4);
                    for ($p = $start; $p <= $end; $p++):
                    ?>
                        <a class="ex-page <?= $p === $cur ? 'active' : '' ?>" href="<?= e($base . $sep . 'page=' . $p) ?>"><?= e((string) $p) ?></a>
                    <?php endfor; ?>
                    <a class="ex-page <?= $paginator->hasNext() ? '' : 'disabled' ?>" href="<?= e($base . $sep . 'page=' . min($last, $cur + 1)) ?>">&rsaquo;</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
