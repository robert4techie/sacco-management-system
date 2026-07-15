<?php

declare(strict_types=1);

/**
 * src/assets/list.php (GET /assets/list)
 *
 * The fixed-asset register: what the SACCO owns, what it has been written down to,
 * and what it is still worth on the books.
 *
 * NET BOOK VALUE = cost - accumulated depreciation. That is the figure that appears
 * on the balance sheet, and the one that matters: an asset's original cost tells you
 * what you paid, not what you have.
 *
 * Depreciation is charged as a MONTH-END RUN across the whole register, not by
 * remembering to click each asset. A missed asset quietly overstates both the
 * surplus and the balance sheet for as long as nobody notices.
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
use App\Core\Money;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('assets.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$canManage = RoleChecker::hasPermission((int) SessionManager::roleId(), 'assets.manage');

$statusFilter = in_array($_GET['status'] ?? '', ['in_use', 'disposed'], true) ? (string) $_GET['status'] : null;
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$conditions = ['{tenant_scope}'];
$params = [];
if ($statusFilter !== null) {
    $conditions[] = 'status = :status';
    $params['status'] = $statusFilter;
}
if ($search !== '') {
    $conditions[] = '(name LIKE :q_name OR category LIKE :q_cat)';
    $params['q_name'] = '%' . $search . '%';
    $params['q_cat'] = '%' . $search . '%';
}
$where = implode(' AND ', $conditions);

$assets = Database::scoped(
    "SELECT uuid, name, category, purchase_cost_minor, accumulated_depreciation_minor,
            salvage_value_minor, status, purchase_date, last_depreciated_on,
            depreciation_method, disposal_gain_loss_minor
     FROM fixed_assets WHERE {$where}
     ORDER BY status ASC, name ASC",
    $params
)->fetchAll();

// Only assets STILL OWNED count toward the register's value. A disposed asset is
// not the SACCO's any more; including it would overstate the balance sheet.
$totals = Database::scoped(
    "SELECT COUNT(*) c,
            COALESCE(SUM(purchase_cost_minor),0) cost,
            COALESCE(SUM(purchase_cost_minor - accumulated_depreciation_minor),0) nbv
     FROM fixed_assets WHERE status = 'in_use' AND {tenant_scope}"
)->fetch();

$inUseCount = (int) $totals['c'];
$totalCost = (int) $totals['cost'];
$totalNbv = (int) $totals['nbv'];

// How many assets are behind on depreciation? Anything not charged through the end
// of last month.
$lastMonthEnd = date('Y-m-t', strtotime('last day of previous month'));
$behind = (int) Database::scoped(
    "SELECT COUNT(*) c FROM fixed_assets
     WHERE status = 'in_use'
       AND purchase_date <= :cutoff
       AND (last_depreciated_on IS NULL OR last_depreciated_on < :cutoff2)
       AND (purchase_cost_minor - salvage_value_minor) > accumulated_depreciation_minor
       AND {tenant_scope}",
    ['cutoff' => $lastMonthEnd, 'cutoff2' => $lastMonthEnd]
)->fetch()['c'];

$pageTitle = 'Fixed assets';
$activeNavItem = 'assets';
$successMessage = flash_get('assets_success');
$errorMessage = flash_get('assets_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/assets.css">

<main class="app-content as" id="main-content">

    <div class="as-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/></svg>
                Fixed assets
            </h1>
            <p>What the SACCO owns, and what it is still worth on the books.</p>
        </div>
        <div class="as-pills">
            <div class="as-pill"><span class="n"><?= e($money($totalNbv)) ?></span><span class="l">Net book value</span></div>
            <div class="as-pill"><span class="n"><?= e((string) $inUseCount) ?></span><span class="l">In use</span></div>
            <?php if ($canManage): ?>
                <a class="as-cta" href="/assets/create">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Acquire asset
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="as-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="as-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <?php if ($canManage && $behind > 0): ?>
        <div class="as-card">
            <div class="as-body">
                <div class="as-warn" style="margin-bottom:14px;">
                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <span>
                        <strong><?= e((string) $behind) ?> asset<?= $behind === 1 ? ' is' : 's are' ?> behind on depreciation</strong>
                        through <?= e(date('F Y', strtotime($lastMonthEnd))) ?>.
                        Until it is charged, those assets are carried at more than they are worth — which overstates
                        both the balance sheet and the surplus.
                    </span>
                </div>
                <form method="POST" action="/assets/run_depreciation" data-guard-resubmit>
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('assets.run_depreciation')) ?>">
                    <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                    <button type="submit" class="hbtn hbtn-primary" data-loading-text="Running…">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                        Run depreciation to <?= e(date('M Y', strtotime($lastMonthEnd))) ?>
                    </button>
                </form>
                <p class="as-post" style="margin:12px 0 0;">
                    Charges every asset for each complete month it has been owned, posting each month's charge on that
                    month's last day. The current month is never charged — it is not over yet.
                </p>
            </div>
        </div>
    <?php endif; ?>

    <div class="as-card">
        <form class="as-tools" method="GET" action="/assets/list">
            <div class="as-tl">
                <div class="as-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search name or category…" autocomplete="off">
                </div>
                <select class="as-select" name="status" aria-label="Status">
                    <option value="">All assets</option>
                    <option value="in_use" <?= $statusFilter === 'in_use' ? 'selected' : '' ?>>In use</option>
                    <option value="disposed" <?= $statusFilter === 'disposed' ? 'selected' : '' ?>>Disposed</option>
                </select>
                <button type="submit" class="hbtn hbtn-outline">Filter</button>
            </div>
            <div class="as-tr">
                <span class="as-count">cost <?= e($money($totalCost)) ?> · NBV <?= e($money($totalNbv)) ?></span>
            </div>
        </form>

        <?php if ($assets === []): ?>
            <div class="as-empty">
                <p>No assets</p>
                <span>Nothing in the register<?= $search !== '' || $statusFilter !== null ? ' matches that filter' : ' yet' ?>.</span>
            </div>
        <?php else: ?>
            <div class="as-wrap">
                <table class="as-table">
                    <thead>
                        <tr>
                            <th>Asset</th>
                            <th style="text-align:right;width:130px">Cost</th>
                            <th style="text-align:right;width:140px">Depreciated</th>
                            <th style="text-align:right;width:150px">Net book value</th>
                            <th style="width:110px">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assets as $a): ?>
                            <?php
                            $cost = (int) $a['purchase_cost_minor'];
                            $accum = (int) $a['accumulated_depreciation_minor'];
                            $nbv = $cost - $accum;
                            $depreciable = max(1, $cost - (int) $a['salvage_value_minor']);
                            $pct = min(100, (int) round(($accum / $depreciable) * 100));
                            $isDisposed = $a['status'] === 'disposed';
                            ?>
                            <tr class="<?= $isDisposed ? 'as-row-dead' : '' ?>">
                                <td>
                                    <a class="as-link" href="/assets/view?uuid=<?= e((string) $a['uuid']) ?>"><?= e((string) $a['name']) ?></a>
                                    <div class="as-sub">
                                        <?= e((string) $a['category']) ?>
                                        · bought <?= e(date('M Y', strtotime((string) $a['purchase_date']))) ?>
                                        <?php if ($isDisposed && $a['disposal_gain_loss_minor'] !== null): ?>
                                            <?php $gl = (int) $a['disposal_gain_loss_minor']; ?>
                                            · <span class="<?= $gl >= 0 ? 'as-gain' : 'as-loss' ?>">
                                                <?= $gl >= 0 ? 'gain' : 'loss' ?> <?= e($money(abs($gl))) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!$isDisposed): ?>
                                        <div class="as-bar"><span style="width:<?= e((string) $pct) ?>%;"></span></div>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= e($money($cost)) ?></td>
                                <td class="num as-muted"><?= e($money($accum)) ?></td>
                                <td class="num as-nbv"><?= e($money($nbv)) ?></td>
                                <td><span class="as-badge <?= e((string) $a['status']) ?>"><?= e(str_replace('_', ' ', (string) $a['status'])) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="cl">
                            <td style="font-weight:800;">Total (assets still owned)</td>
                            <td class="num" style="font-weight:800;"><?= e($money($totalCost)) ?></td>
                            <td class="num" style="font-weight:800;"><?= e($money($totalCost - $totalNbv)) ?></td>
                            <td class="num" style="font-weight:800;"><?= e($money($totalNbv)) ?></td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="as-note">
                Net book value is cost less accumulated depreciation — the figure that appears on the balance sheet.
                Disposed assets are excluded from the totals: they are not the SACCO's any more, and counting them
                would overstate what it owns.
            </p>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
