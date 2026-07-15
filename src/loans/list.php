<?php

declare(strict_types=1);

/**
 * src/loans/list.php (GET /loans/list)
 *
 * The loan book. Search (loan number, member name or number) and a status filter,
 * both applied in SQL — a SACCO's loan book outgrows client-side filtering fast,
 * and filtering in the browser would ship every borrower's balance to the page.
 *
 * Loans in arrears are flagged here rather than only on the detail page, because
 * the list is where a manager actually goes looking for trouble.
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
require_permission('loans.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$roleId = (int) SessionManager::roleId();
$canApply = RoleChecker::hasPermission($roleId, 'loans.create');

$validStatuses = ['pending', 'approved', 'rejected', 'disbursed', 'active', 'closed', 'defaulted', 'restructured'];
$statusFilter = $_GET['status'] ?? '';
$statusFilter = in_array($statusFilter, $validStatuses, true) ? $statusFilter : null;

$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$conditions = ['l.{tenant_scope}'];
$params = [];

if ($statusFilter !== null) {
    $conditions[] = 'l.status = :status';
    $params['status'] = $statusFilter;
}
if ($search !== '') {
    // Distinct placeholders — PDO/MySQL will not bind one named placeholder to
    // several positions (SQLSTATE[HY093]).
    $conditions[] = '(l.loan_no LIKE :q_ln OR m.member_no LIKE :q_no OR m.first_name LIKE :q_fn OR m.last_name LIKE :q_lastn)';
    $like = '%' . $search . '%';
    $params['q_ln'] = $like;
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_lastn'] = $like;
}
$where = implode(' AND ', $conditions);

$totalCount = (int) Database::scoped(
    "SELECT COUNT(*) AS c FROM loans l JOIN members m ON m.id = l.member_id WHERE {$where}",
    $params
)->fetch()['c'];

$paginator = Paginator::fromRequest($totalCount, 20);

$loans = Database::scoped(
    "SELECT l.uuid, l.loan_no, l.principal_minor, l.outstanding_minor, l.term_months,
            l.status, l.applied_at,
            m.first_name, m.last_name, m.member_no,
            lp.name AS product_name,
            (SELECT COUNT(*) FROM loan_schedules ls
              WHERE ls.loan_id = l.id AND ls.status <> 'paid' AND ls.due_date < CURDATE()) AS overdue_count
     FROM loans l
     JOIN members m ON m.id = l.member_id
     JOIN loan_products lp ON lp.id = l.product_id
     WHERE {$where}
     ORDER BY l.applied_at DESC, l.id DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

// Book-wide figures — these describe the whole portfolio, not the current filter,
// so they stay meaningful while you click around.
$book = Database::scoped(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN status IN ('disbursed','active','defaulted') THEN outstanding_minor ELSE 0 END), 0) AS portfolio,
            COALESCE(SUM(status = 'pending'), 0) AS pending
     FROM loans WHERE {tenant_scope}"
)->fetch();

$arrearsLoans = (int) Database::scoped(
    "SELECT COUNT(DISTINCT l.id) AS c
     FROM loans l
     JOIN loan_schedules ls ON ls.loan_id = l.id
     WHERE l.status IN ('disbursed','active','defaulted')
       AND ls.status <> 'paid' AND ls.due_date < CURDATE()
       AND l.{tenant_scope}"
)->fetch()['c'];

// Counts per status, for the filter chips.
$statusCounts = [];
foreach (Database::scoped(
    'SELECT status, COUNT(*) AS c FROM loans WHERE {tenant_scope} GROUP BY status'
)->fetchAll() as $row) {
    $statusCounts[$row['status']] = (int) $row['c'];
}

$linkWith = static function (array $overrides) use ($search, $statusFilter): string {
    $q = array_filter([
        'q' => $overrides['q'] ?? ($search !== '' ? $search : null),
        'status' => array_key_exists('status', $overrides) ? $overrides['status'] : $statusFilter,
        'page' => $overrides['page'] ?? null,
    ], static fn ($v) => $v !== null && $v !== '');
    return $q === [] ? '' : '?' . http_build_query($q);
};

$pageTitle = 'Loans';
$activeNavItem = 'loans';
$successMessage = flash_get('loans_success');
$errorMessage = flash_get('loans_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/loans.css">

<main class="app-content ln" id="main-content">

    <div class="ln-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                Loan book
            </h1>
            <p>Every loan, from application through to final repayment.</p>
        </div>
        <div class="ln-pills">
            <div class="ln-pill"><span class="n"><?= e(number_format((int) $book['total'])) ?></span><span class="l">Loans</span></div>
            <div class="ln-pill"><span class="n"><?= e($money((int) $book['portfolio'])) ?></span><span class="l">Portfolio</span></div>
            <?php if ($arrearsLoans > 0): ?>
                <div class="ln-pill" style="background:rgba(198,40,40,.35);border-color:rgba(255,255,255,.35);">
                    <span class="n"><?= e(number_format($arrearsLoans)) ?></span><span class="l">In arrears</span>
                </div>
            <?php endif; ?>
            <?php if ($canApply): ?>
                <a class="ln-cta" href="/loans/apply">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    New application
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="ln-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="ln-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="ln-card">
        <form class="ln-tools" method="GET" action="/loans/list" id="ln-filter-form">
            <?php if ($statusFilter !== null): ?>
                <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
            <?php endif; ?>
            <div class="ln-tl">
                <div class="ln-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" id="ln-q" value="<?= e($search) ?>" placeholder="Search loan no, member name or number…" autocomplete="off">
                </div>
                <button type="submit" class="hbtn hbtn-outline">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                    Search
                </button>
                <?php if ($search !== '' || $statusFilter !== null): ?>
                    <a href="/loans/list" class="hbtn hbtn-outline">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                        Clear
                    </a>
                <?php endif; ?>
                <span class="ln-count"><?= e((string) $totalCount) ?> result<?= $totalCount === 1 ? '' : 's' ?></span>
            </div>
            <div class="ln-tr">
                <?php $qs = $linkWith([]); ?>
                <a class="hbtn hbtn-pdf" href="/loans/export<?= $qs === '' ? '?' : e($qs) . '&' ?>format=pdf">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    PDF
                </a>
                <a class="hbtn hbtn-csv" href="/loans/export<?= $qs === '' ? '?' : e($qs) . '&' ?>format=csv">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Excel / CSV
                </a>
            </div>
        </form>

        <div class="ln-chips">
            <a class="ln-chip <?= $statusFilter === null ? 'active' : '' ?>" href="<?= e($linkWith(['status' => null])) ?: '/loans/list' ?>">
                All <span class="c"><?= e((string) (int) $book['total']) ?></span>
            </a>
            <?php foreach ($validStatuses as $st): ?>
                <?php $c = $statusCounts[$st] ?? 0; ?>
                <a class="ln-chip <?= $statusFilter === $st ? 'active' : '' ?>" href="<?= e($linkWith(['status' => $st, 'page' => null])) ?>">
                    <?= e(ucfirst($st)) ?><?php if ($c > 0): ?> <span class="c"><?= e((string) $c) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if ($loans === []): ?>
            <div class="ln-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                <p>No loans found</p>
                <span><?= $search !== '' || $statusFilter !== null ? 'Try a different search or filter.' : 'Capture the first application to get started.' ?></span>
            </div>
        <?php else: ?>
            <div class="ln-wrap">
                <table class="ln-table">
                    <thead>
                        <tr>
                            <th>Loan No</th>
                            <th>Member</th>
                            <th>Product</th>
                            <th style="text-align:right">Principal</th>
                            <th style="text-align:right">Outstanding</th>
                            <th>Status</th>
                            <th style="width:56px">View</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($loans as $loan): ?>
                            <?php
                            $overdue = (int) $loan['overdue_count'];
                            $isLive = in_array($loan['status'], ['disbursed', 'active', 'defaulted'], true);
                            $inArrears = $isLive && $overdue > 0;
                            ?>
                            <tr class="<?= $inArrears ? 'overdue' : '' ?>">
                                <td>
                                    <a class="ln-link" href="/loans/view?uuid=<?= e($loan['uuid']) ?>"><?= e($loan['loan_no']) ?></a>
                                    <div class="ln-sub"><?= e(date('d M Y', strtotime((string) $loan['applied_at']))) ?></div>
                                </td>
                                <td>
                                    <?= e($loan['first_name'] . ' ' . $loan['last_name']) ?>
                                    <div class="ln-sub"><?= e($loan['member_no']) ?></div>
                                </td>
                                <td><?= e($loan['product_name']) ?></td>
                                <td class="num"><?= e($money((int) $loan['principal_minor'])) ?></td>
                                <td class="num">
                                    <?= $isLive ? e($money((int) $loan['outstanding_minor'])) : '<span class="ln-muted">—</span>' ?>
                                </td>
                                <td>
                                    <span class="lbadge <?= e((string) $loan['status']) ?>"><?= e((string) $loan['status']) ?></span>
                                    <?php if ($inArrears): ?>
                                        <div style="margin-top:4px;"><span class="lbadge overdue"><?= e((string) $overdue) ?> overdue</span></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a class="ln-ic" href="/loans/view?uuid=<?= e($loan['uuid']) ?>" title="Open loan" aria-label="Open loan">
                                        <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="ln-pager">
                <span class="ln-pager-info">
                    Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?>
                    · <?= e((string) $totalCount) ?> loan<?= $totalCount === 1 ? '' : 's' ?>
                </span>
                <div class="ln-pages">
                    <?php $cur = $paginator->currentPage(); $last = $paginator->totalPages(); ?>
                    <a class="ln-page <?= $paginator->hasPrevious() ? '' : 'disabled' ?>" href="<?= e($linkWith(['page' => (string) max(1, $cur - 1)])) ?>">&lsaquo;</a>
                    <?php
                    $from = max(1, $cur - 2);
                    $to = min($last, $from + 4);
                    $from = max(1, $to - 4);
                    for ($p = $from; $p <= $to; $p++):
                    ?>
                        <a class="ln-page <?= $p === $cur ? 'active' : '' ?>" href="<?= e($linkWith(['page' => (string) $p])) ?>"><?= e((string) $p) ?></a>
                    <?php endfor; ?>
                    <a class="ln-page <?= $paginator->hasNext() ? '' : 'disabled' ?>" href="<?= e($linkWith(['page' => (string) min($last, $cur + 1)])) ?>">&rsaquo;</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>

<script src="/js/loans-list.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
