<?php

declare(strict_types=1);

/**
 * src/assets/view.php (GET /assets/view?uuid=…)
 *
 * One asset: what it cost, what has been written off against it, what it is worth
 * now — and, if it has gone, what happened to it.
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

$uuid = (string) ($_GET['uuid'] ?? '');
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$asset = Database::scoped(
    'SELECT fa.*, u.full_name AS created_by_name, d.full_name AS disposed_by_name
     FROM fixed_assets fa
     LEFT JOIN users u ON u.id = fa.created_by
     LEFT JOIN users d ON d.id = fa.disposed_by
     WHERE fa.uuid = :uuid AND fa.{tenant_scope}',
    ['uuid' => $uuid]
)->fetch();

if ($asset === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$canManage = RoleChecker::hasPermission((int) SessionManager::roleId(), 'assets.manage');

$cost = (int) $asset['purchase_cost_minor'];
$accum = (int) $asset['accumulated_depreciation_minor'];
$salvage = (int) $asset['salvage_value_minor'];
$nbv = $cost - $accum;
$depreciable = max(1, $cost - $salvage);
$pct = min(100, (int) round(($accum / $depreciable) * 100));

$isDisposed = $asset['status'] === 'disposed';
$fullyDepreciated = ($cost - $salvage) <= $accum;

// Depreciation is only ever charged for COMPLETE months.
$lastMonthEnd = date('Y-m-t', strtotime('last day of previous month'));
$isBehind = !$isDisposed
    && !$fullyDepreciated
    && (string) $asset['purchase_date'] <= $lastMonthEnd
    && ($asset['last_depreciated_on'] === null || (string) $asset['last_depreciated_on'] < $lastMonthEnd);

$depreciationHistory = Database::scoped(
    "SELECT je.entry_date, je.memo, SUM(jel.debit_minor) AS amount
     FROM journal_entries je
     JOIN journal_entry_lines jel ON jel.journal_entry_id = je.id AND jel.debit_minor > 0
     JOIN chart_of_accounts coa ON coa.id = jel.account_id AND coa.tenant_id = jel.tenant_id
     WHERE je.source_type = 'asset_depreciation'
       AND je.source_id = :aid
       AND coa.code = '5050'
       AND je.{tenant_scope}
     GROUP BY je.id
     ORDER BY je.entry_date DESC
     LIMIT 24",
    ['aid' => (int) $asset['id']]
)->fetchAll();

$pageTitle = (string) $asset['name'];
$activeNavItem = 'assets';
$successMessage = flash_get('assets_success');
$errorMessage = flash_get('assets_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/assets.css">

<main class="app-content as" id="main-content">

    <a href="/assets/list" class="as-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to the register
    </a>

    <div class="as-head">
        <div>
            <h1><?= e((string) $asset['name']) ?></h1>
            <p><?= e((string) $asset['category']) ?> · bought <?= e(date('j M Y', strtotime((string) $asset['purchase_date']))) ?></p>
        </div>
        <div class="as-pills">
            <div class="as-pill"><span class="n"><?= e($money($nbv)) ?></span><span class="l">Net book value</span></div>
            <span class="as-badge <?= e((string) $asset['status']) ?>" style="font-size:.75rem;padding:7px 15px;">
                <?= e(str_replace('_', ' ', (string) $asset['status'])) ?>
            </span>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="as-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="as-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="as-card">
        <table class="as-kv">
            <tr><td>Purchase cost</td><td><strong><?= e($money($cost)) ?></strong> · paid from <?= e((string) $asset['paid_from']) ?></td></tr>
            <tr><td>Accumulated depreciation</td><td><?= e($money($accum)) ?> <span class="as-muted">(<?= e((string) $pct) ?>% written off)</span></td></tr>
            <tr><td>Net book value</td><td><span class="as-nbv" style="font-size:1.05rem;"><?= e($money($nbv)) ?></span></td></tr>
            <tr><td>Salvage value</td><td><?= e($money($salvage)) ?> <span class="as-muted">— depreciation never goes below this</span></td></tr>
            <tr>
                <td>Method</td>
                <td>
                    <?= $asset['depreciation_method'] === 'reducing_balance' ? 'Reducing balance' : 'Straight line' ?>
                    over <?= e((string) $asset['useful_life_years']) ?> year<?= (int) $asset['useful_life_years'] === 1 ? '' : 's' ?>
                    <span class="as-muted">· charged monthly</span>
                </td>
            </tr>
            <tr>
                <td>Depreciated through</td>
                <td>
                    <?= $asset['last_depreciated_on'] !== null
                        ? e(date('F Y', strtotime((string) $asset['last_depreciated_on'])))
                        : '<span class="as-muted">never charged</span>' ?>
                </td>
            </tr>

            <?php if ($isDisposed): ?>
                <tr><td>Disposed</td><td><?= e(ucfirst((string) $asset['disposal_type'])) ?> on <?= e(date('j M Y', strtotime((string) $asset['disposed_on']))) ?> by <?= e((string) ($asset['disposed_by_name'] ?? '—')) ?></td></tr>
                <tr><td>Proceeds</td><td><?= e($money((int) ($asset['disposal_proceeds_minor'] ?? 0))) ?></td></tr>
                <?php $gl = (int) ($asset['disposal_gain_loss_minor'] ?? 0); ?>
                <tr>
                    <td>Gain / loss</td>
                    <td>
                        <span class="<?= $gl >= 0 ? 'as-gain' : 'as-loss' ?>">
                            <?= $gl > 0 ? 'Gain of ' : ($gl < 0 ? 'Loss of ' : 'Neither — ') ?><?= e($money(abs($gl))) ?>
                        </span>
                        <div class="as-sub">Proceeds less book value. Not an error — it means the depreciation estimate was slightly off, which it always is.</div>
                    </td>
                </tr>
                <?php if (!empty($asset['disposal_reason'])): ?>
                    <tr><td>Reason</td><td><?= e((string) $asset['disposal_reason']) ?></td></tr>
                <?php endif; ?>
            <?php endif; ?>
        </table>

        <?php if ($canManage && !$isDisposed): ?>
            <div class="as-decide" style="border-top:2px solid var(--h-line);background:linear-gradient(180deg,#f8fbf9,#fff);padding:20px;">
                <?php if ($fullyDepreciated): ?>
                    <p class="as-post" style="margin-bottom:14px;">
                        Fully depreciated to its salvage value of <?= e($money($salvage)) ?>. Nothing further will be charged —
                        depreciation never takes an asset below what it could still be sold for.
                    </p>
                <?php elseif ($isBehind): ?>
                    <p class="as-post">
                        Depreciation is owed through <strong><?= e(date('F Y', strtotime($lastMonthEnd))) ?></strong>.
                        Each complete month is posted on that month's last day, so the charge lands in the period it
                        belongs to.<br>
                        <code>Dr Depreciation Expense</code><code>Cr Accumulated Depreciation</code>
                    </p>
                    <form method="POST" action="/assets/depreciate" data-guard-resubmit style="margin-bottom:16px;">
                        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('assets.depreciate')) ?>">
                        <input type="hidden" name="uuid" value="<?= e((string) $asset['uuid']) ?>">
                        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                        <button type="submit" class="hbtn hbtn-primary" data-loading-text="Charging…">Charge depreciation due</button>
                    </form>
                <?php else: ?>
                    <p class="as-post" style="margin-bottom:14px;">Depreciation is up to date through <?= e(date('F Y', strtotime((string) $asset['last_depreciated_on']))) ?>.</p>
                <?php endif; ?>

                <a href="/assets/dispose?uuid=<?= e((string) $asset['uuid']) ?>" class="hbtn hbtn-outline">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                    Dispose of this asset
                </a>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($depreciationHistory !== []): ?>
        <div class="as-card">
            <div class="as-card-head">
                <div class="ttl"><h2>Depreciation charged</h2></div>
                <span class="as-muted">Each month posted on its own month-end</span>
            </div>
            <div class="as-wrap">
                <table class="as-table">
                    <thead>
                        <tr><th style="width:130px">Posted</th><th>Entry</th><th style="text-align:right;width:140px">Charge</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($depreciationHistory as $h): ?>
                            <tr>
                                <td class="as-muted"><?= e(date('d M Y', strtotime((string) $h['entry_date']))) ?></td>
                                <td><?= e((string) $h['memo']) ?></td>
                                <td class="num"><?= e($money((int) $h['amount'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
