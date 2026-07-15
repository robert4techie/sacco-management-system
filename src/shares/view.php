<?php

declare(strict_types=1);

/**
 * src/shares/view.php (GET /shares/view?uuid={member_uuid})
 *
 * One member's share position: what they hold per product, what it's worth, and
 * the full movement history behind it (purchases in, transfers in and out).
 *
 * This is the closest thing the system has to a share certificate — the page you
 * open when a member asks "how many shares do I actually own, and where did they
 * come from?" — so it reads from share_transactions (the ledger) rather than
 * inferring history from the current holding.
 *
 * Read-only. Holdings only ever change through an approved purchase or transfer.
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
use App\Core\Uuid;

require_login();
require_permission('shares.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$roleId = (int) SessionManager::roleId();
$canSeeMember = RoleChecker::hasPermission($roleId, 'members.view');

$uuid = $_GET['uuid'] ?? '';
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$member = Database::scoped(
    'SELECT id, uuid, member_no, first_name, last_name, status, photo_path
     FROM members WHERE uuid = :uuid AND {tenant_scope}',
    ['uuid' => $uuid]
)->fetch();

if ($member === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$memberId = (int) $member['id'];

// Current holdings, per product. A zero holding is shown when the member once
// held shares and no longer does — that's information, not noise.
$holdings = Database::scoped(
    'SELECT ms.shares_held, sp.name AS product_name, sp.share_value_minor
     FROM member_shares ms
     JOIN share_products sp ON sp.id = ms.product_id
     WHERE ms.member_id = :m AND ms.{tenant_scope}
     ORDER BY sp.name ASC',
    ['m' => $memberId]
)->fetchAll();

$totalShares = 0;
$totalValue = 0;
foreach ($holdings as $h) {
    $totalShares += (int) $h['shares_held'];
    $totalValue += (int) $h['shares_held'] * (int) $h['share_value_minor'];
}

// Movement history from the ledger.
$txnCount = (int) Database::scoped(
    'SELECT COUNT(*) AS c FROM share_transactions WHERE member_id = :m AND {tenant_scope}',
    ['m' => $memberId]
)->fetch()['c'];

$paginator = Paginator::fromRequest($txnCount, 15);

$movements = Database::scoped(
    "SELECT st.type, st.shares_count, st.amount_minor, st.created_at,
            sp.name AS product_name,
            u.full_name AS performed_by_name,
            cp.first_name AS cp_first, cp.last_name AS cp_last, cp.member_no AS cp_no
     FROM share_transactions st
     JOIN share_products sp ON sp.id = st.product_id
     JOIN users u ON u.id = st.performed_by
     LEFT JOIN members cp ON cp.id = st.counterparty_member_id
     WHERE st.member_id = :m AND st.{tenant_scope}
     ORDER BY st.created_at DESC, st.id DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    ['m' => $memberId]
)->fetchAll();

// Anything of theirs still awaiting a manager — worth surfacing so staff don't
// re-submit a request that's already in the queue.
$pendingHere = Database::scoped(
    "SELECT request_type, shares_count, amount_minor, created_at
     FROM pending_share_requests
     WHERE status = 'pending' AND (member_id = :m OR counterparty_member_id = :m2) AND {tenant_scope}
     ORDER BY created_at ASC",
    ['m' => $memberId, 'm2' => $memberId]
)->fetchAll();

$typeLabels = [
    'purchase' => 'Purchase',
    'transfer_in' => 'Transfer in',
    'transfer_out' => 'Transfer out',
];

$pageTitle = $member['first_name'] . ' ' . $member['last_name'] . ' — shares';
$activeNavItem = 'shares';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/shares.css">

<main class="app-content sh" id="main-content">

    <a href="/shares/list" class="sh-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to share register
    </a>

    <div class="cert">
        <div>
            <h1><?= e($member['first_name'] . ' ' . $member['last_name']) ?></h1>
            <div class="no"><?= e($member['member_no']) ?></div>
            <div class="chips">
                <span class="chip"><?= e((string) $member['status']) ?></span>
                <?php if ($totalShares > 0): ?>
                    <span class="chip">Shareholder</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="cert-tot">
            <div class="l">Total holding</div>
            <div class="v"><?= e(number_format($totalShares)) ?></div>
            <div class="s">shares · <?= e($money($totalValue)) ?></div>
        </div>
    </div>

    <?php if ($member['status'] !== 'active'): ?>
        <div class="sh-alert err">
            This member is <strong><?= e((string) $member['status']) ?></strong>. New shares cannot be issued or
            transferred to them until they are active again.
        </div>
    <?php endif; ?>

    <?php if ($pendingHere !== []): ?>
        <div class="sh-alert" style="background:#fff8e1;border:1px solid #ffe082;color:#7a5c00;">
            <strong><?= e((string) count($pendingHere)) ?> request<?= count($pendingHere) === 1 ? '' : 's' ?> awaiting manager approval</strong>
            <?php foreach ($pendingHere as $pr): ?>
                <div style="margin-top:5px;font-size:.83rem;">
                    <?= e(ucfirst((string) $pr['request_type'])) ?> ·
                    <?= e(number_format((int) $pr['shares_count'])) ?> shares
                    <?php if ((int) $pr['amount_minor'] > 0): ?>
                        · <?= e($money((int) $pr['amount_minor'])) ?>
                    <?php endif; ?>
                    · <?= e(date('d M Y', strtotime((string) $pr['created_at']))) ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Holdings by product -->
    <div class="sh-card" style="margin-bottom:16px;">
        <div class="sh-card-head">
            <div class="ttl">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2v20"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                <h2>Holdings</h2>
            </div>
            <?php if ($canSeeMember): ?>
                <a class="hbtn hbtn-outline" href="/members/view?uuid=<?= e($member['uuid']) ?>">
                    <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    Member profile
                </a>
            <?php endif; ?>
        </div>

        <?php if ($holdings === []): ?>
            <div class="sh-empty">
                <p>Holds no shares</p>
                <span>This member has never been issued shares.</span>
            </div>
        <?php else: ?>
            <div class="sh-wrap">
                <table class="sh-table">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th style="text-align:right">Shares held</th>
                            <th style="text-align:right">Price per share</th>
                            <th style="text-align:right">Value</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($holdings as $h): ?>
                            <?php $shares = (int) $h['shares_held']; $unit = (int) $h['share_value_minor']; ?>
                            <tr>
                                <td style="font-weight:600;"><?= e($h['product_name']) ?></td>
                                <td class="num"><?= e(number_format($shares)) ?></td>
                                <td class="num" style="font-weight:500;"><?= e($money($unit)) ?></td>
                                <td class="num"><?= e($money($shares * $unit)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- Movement history -->
    <div class="sh-card">
        <div class="sh-card-head">
            <div class="ttl">
                <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/></svg>
                <h2>Movement history</h2>
            </div>
            <span class="sh-muted"><?= e((string) $txnCount) ?> movement<?= $txnCount === 1 ? '' : 's' ?></span>
        </div>

        <?php if ($movements === []): ?>
            <div class="sh-empty">
                <p>No movements yet</p>
                <span>Purchases and transfers will appear here once approved.</span>
            </div>
        <?php else: ?>
            <div class="sh-wrap">
                <table class="sh-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Product</th>
                            <th>Counterparty</th>
                            <th style="text-align:right">Shares</th>
                            <th style="text-align:right">Amount</th>
                            <th>Approved by</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($movements as $mv): ?>
                            <?php
                            $isOut = $mv['type'] === 'transfer_out';
                            $shares = (int) $mv['shares_count'];
                            ?>
                            <tr>
                                <td class="sh-muted"><?= e(date('d M Y H:i', strtotime((string) $mv['created_at']))) ?></td>
                                <td><span class="hbadge <?= e((string) $mv['type']) ?>"><?= e($typeLabels[$mv['type']] ?? (string) $mv['type']) ?></span></td>
                                <td><?= e($mv['product_name']) ?></td>
                                <td>
                                    <?php if ($mv['cp_first'] !== null): ?>
                                        <?= e($mv['cp_first'] . ' ' . $mv['cp_last']) ?>
                                        <div class="sh-sub"><?= e((string) $mv['cp_no']) ?></div>
                                    <?php else: ?>
                                        <span class="sh-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="num" style="color:<?= $isOut ? '#c62828' : '#2e7d32' ?>;">
                                    <?= $isOut ? '−' : '+' ?><?= e(number_format($shares)) ?>
                                </td>
                                <td class="num" style="font-weight:500;">
                                    <?= (int) $mv['amount_minor'] > 0 ? e($money((int) $mv['amount_minor'])) : '<span class="sh-muted">—</span>' ?>
                                </td>
                                <td class="sh-muted"><?= e((string) $mv['performed_by_name']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($paginator->totalPages() > 1): ?>
                <div class="sh-pager">
                    <span class="sh-pager-info">
                        Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?>
                    </span>
                    <div class="sh-pages">
                        <?php
                        $cur = $paginator->currentPage();
                        $last = $paginator->totalPages();
                        $base = '?uuid=' . urlencode((string) $member['uuid']) . '&page=';
                        ?>
                        <a class="sh-page <?= $paginator->hasPrevious() ? '' : 'disabled' ?>" href="<?= e($base . max(1, $cur - 1)) ?>">&lsaquo;</a>
                        <?php
                        $from = max(1, $cur - 2);
                        $to = min($last, $from + 4);
                        $from = max(1, $to - 4);
                        for ($p = $from; $p <= $to; $p++):
                        ?>
                            <a class="sh-page <?= $p === $cur ? 'active' : '' ?>" href="<?= e($base . $p) ?>"><?= e((string) $p) ?></a>
                        <?php endfor; ?>
                        <a class="sh-page <?= $paginator->hasNext() ? '' : 'disabled' ?>" href="<?= e($base . min($last, $cur + 1)) ?>">&rsaquo;</a>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
