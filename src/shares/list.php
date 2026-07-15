<?php

declare(strict_types=1);

/**
 * src/shares/list.php (GET /shares/list)
 *
 * Member share holdings across the SACCO — the entry point into the module.
 * From here staff initiate a purchase or transfer (both go to manager approval),
 * and managers reach the approval queue.
 *
 * Search and pagination are server-side: a SACCO's share register can be large,
 * and filtering in the browser would both scale badly and put every member's
 * holding in the page source.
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
require_permission('shares.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$roleId = (int) SessionManager::roleId();
$canPurchase = RoleChecker::hasPermission($roleId, 'shares.purchase.request');
$canTransfer = RoleChecker::hasPermission($roleId, 'shares.transfer.request');
$canApprove = RoleChecker::hasPermission($roleId, 'shares.purchase.approve')
    || RoleChecker::hasPermission($roleId, 'shares.transfer.approve');

$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$productId = isset($_GET['product']) && ctype_digit((string) $_GET['product'])
    ? (int) $_GET['product']
    : null;

// Only positive holdings are a share register. A member whose holding fell to
// zero (transferred everything away) isn't a shareholder any more.
$conditions = ['ms.shares_held > 0', 'ms.{tenant_scope}'];
$params = [];

if ($search !== '') {
    // Distinct placeholders per position — PDO/MySQL rejects reusing one named
    // placeholder across several positions (SQLSTATE[HY093]).
    $conditions[] = '(m.member_no LIKE :q_no OR m.first_name LIKE :q_fn OR m.last_name LIKE :q_ln)';
    $like = '%' . $search . '%';
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_ln'] = $like;
}
if ($productId !== null) {
    $conditions[] = 'ms.product_id = :product_id';
    $params['product_id'] = $productId;
}
$where = implode(' AND ', $conditions);

$totalCount = (int) Database::scoped(
    "SELECT COUNT(*) AS c
     FROM member_shares ms
     JOIN members m ON m.id = ms.member_id
     WHERE {$where}",
    $params
)->fetch()['c'];

$paginator = Paginator::fromRequest($totalCount, 20);

$holdings = Database::scoped(
    "SELECT ms.shares_held, ms.product_id,
            m.uuid AS member_uuid, m.first_name, m.last_name, m.member_no, m.status AS member_status,
            sp.name AS product_name, sp.share_value_minor
     FROM member_shares ms
     JOIN members m ON m.id = ms.member_id
     JOIN share_products sp ON sp.id = ms.product_id
     WHERE {$where}
     ORDER BY (ms.shares_held * sp.share_value_minor) DESC, ms.shares_held DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

// Register-wide figures (unfiltered) — the pills describe the SACCO's equity,
// not the slice currently on screen.
$summary = Database::scoped(
    "SELECT COUNT(*) AS holders,
            COALESCE(SUM(ms.shares_held), 0) AS shares,
            COALESCE(SUM(ms.shares_held * sp.share_value_minor), 0) AS value
     FROM member_shares ms
     JOIN share_products sp ON sp.id = ms.product_id
     WHERE ms.shares_held > 0 AND ms.{tenant_scope}"
)->fetch();

$totalHolders = (int) ($summary['holders'] ?? 0);
$totalShares = (int) ($summary['shares'] ?? 0);
$totalValue = (int) ($summary['value'] ?? 0);

$pendingCount = 0;
if ($canApprove) {
    $pendingCount = (int) Database::scoped(
        "SELECT COUNT(*) AS c FROM pending_share_requests WHERE status = 'pending' AND {tenant_scope}"
    )->fetch()['c'];
}

$products = Database::scoped(
    'SELECT id, name FROM share_products WHERE {tenant_scope} ORDER BY name ASC'
)->fetchAll();

$linkWith = static function (array $overrides) use ($search, $productId): string {
    $q = array_filter([
        'q' => $overrides['q'] ?? ($search !== '' ? $search : null),
        'product' => $overrides['product'] ?? ($productId !== null ? (string) $productId : null),
        'page' => $overrides['page'] ?? null,
    ], static fn ($v) => $v !== null && $v !== '');
    return $q === [] ? '' : '?' . http_build_query($q);
};

$pageTitle = 'Shares';
$activeNavItem = 'shares';
$successMessage = flash_get('shares_success');
$errorMessage = flash_get('shares_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/shares.css">

<main class="app-content sh" id="main-content">

    <div class="sh-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2v20"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                Share register
            </h1>
            <p>Who owns equity in the SACCO, and what it's worth.</p>
        </div>
        <div class="sh-pills">
            <div class="sh-pill"><span class="n"><?= e(number_format($totalHolders)) ?></span><span class="l">Holders</span></div>
            <div class="sh-pill"><span class="n"><?= e(number_format($totalShares)) ?></span><span class="l">Shares</span></div>
            <div class="sh-pill"><span class="n"><?= e($money($totalValue)) ?></span><span class="l">Total value</span></div>

            <?php if ($canPurchase): ?>
                <a class="sh-cta" href="/shares/purchase">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Purchase
                </a>
            <?php endif; ?>
            <?php if ($canTransfer): ?>
                <a class="sh-cta ghost" href="/shares/transfer">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
                    Transfer
                </a>
            <?php endif; ?>
            <?php if ($canApprove): ?>
                <a class="sh-cta ghost" href="/shares/pending">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                    Approvals
                    <?php if ($pendingCount > 0): ?><span class="cnt"><?= e((string) $pendingCount) ?></span><?php endif; ?>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="sh-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="sh-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="sh-card">
        <form class="sh-tools" method="GET" action="/shares/list" id="sh-filter-form">
            <div class="sh-tl">
                <div class="sh-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" id="sh-q" value="<?= e($search) ?>" placeholder="Search member name or number…" autocomplete="off">
                </div>

                <select name="product" class="sh-select" id="sh-product">
                    <option value="">All share products</option>
                    <?php foreach ($products as $p): ?>
                        <option value="<?= e((string) $p['id']) ?>" <?= $productId === (int) $p['id'] ? 'selected' : '' ?>>
                            <?= e($p['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button type="submit" class="hbtn hbtn-outline">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                    Filter
                </button>

                <?php if ($search !== '' || $productId !== null): ?>
                    <a href="/shares/list" class="hbtn hbtn-outline">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                        Clear
                    </a>
                <?php endif; ?>

                <span class="sh-count"><?= e((string) $totalCount) ?> result<?= $totalCount === 1 ? '' : 's' ?></span>
            </div>

            <div class="sh-tr">
                <?php $qs = $linkWith([]); ?>
                <a class="hbtn hbtn-pdf" href="/shares/export<?= $qs === '' ? '?' : e($qs) . '&' ?>format=pdf">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    PDF
                </a>
                <a class="hbtn hbtn-csv" href="/shares/export<?= $qs === '' ? '?' : e($qs) . '&' ?>format=csv">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Excel / CSV
                </a>
            </div>
        </form>

        <?php if ($holdings === []): ?>
            <div class="sh-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2v20"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                <p>No share holdings found</p>
                <span><?= $search !== '' || $productId !== null
                    ? 'Try a different search or filter.'
                    : 'Record a purchase to issue the first shares.' ?></span>
            </div>
        <?php else: ?>
            <div class="sh-wrap">
                <table class="sh-table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th>Product</th>
                            <th style="text-align:right">Shares</th>
                            <th style="text-align:right">Value</th>
                            <th>Member status</th>
                            <th style="width:80px">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($holdings as $h): ?>
                            <?php
                            $shares = (int) $h['shares_held'];
                            $value = $shares * (int) $h['share_value_minor'];
                            $active = $h['member_status'] === 'active';
                            ?>
                            <tr>
                                <td>
                                    <a class="sh-link" href="/shares/view?uuid=<?= e($h['member_uuid']) ?>"><?= e($h['first_name'] . ' ' . $h['last_name']) ?></a>
                                    <div class="sh-sub"><?= e($h['member_no']) ?></div>
                                </td>
                                <td><?= e($h['product_name']) ?></td>
                                <td class="num"><?= e(number_format($shares)) ?></td>
                                <td class="num"><?= e($money($value)) ?></td>
                                <td>
                                    <span class="hbadge <?= $active ? 'ok' : 'warn' ?>"><?= e((string) $h['member_status']) ?></span>
                                </td>
                                <td>
                                    <a class="sh-ic" href="/shares/view?uuid=<?= e($h['member_uuid']) ?>" title="Holdings & history" aria-label="Holdings and history">
                                        <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                    </a>
                                    <a class="sh-ic" href="/members/view?uuid=<?= e($h['member_uuid']) ?>" title="Member profile" aria-label="Member profile">
                                        <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="sh-pager">
                <span class="sh-pager-info">
                    Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?>
                    · <?= e((string) $totalCount) ?> holding<?= $totalCount === 1 ? '' : 's' ?>
                </span>
                <div class="sh-pages">
                    <?php $cur = $paginator->currentPage(); $last = $paginator->totalPages(); ?>
                    <a class="sh-page <?= $paginator->hasPrevious() ? '' : 'disabled' ?>"
                       href="<?= e($linkWith(['page' => (string) max(1, $cur - 1)])) ?>" aria-label="Previous page">&lsaquo;</a>
                    <?php
                    $from = max(1, $cur - 2);
                    $to = min($last, $from + 4);
                    $from = max(1, $to - 4);
                    for ($p = $from; $p <= $to; $p++):
                    ?>
                        <a class="sh-page <?= $p === $cur ? 'active' : '' ?>" href="<?= e($linkWith(['page' => (string) $p])) ?>"><?= e((string) $p) ?></a>
                    <?php endfor; ?>
                    <a class="sh-page <?= $paginator->hasNext() ? '' : 'disabled' ?>"
                       href="<?= e($linkWith(['page' => (string) min($last, $cur + 1)])) ?>" aria-label="Next page">&rsaquo;</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>

<script src="/js/shares-list.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
