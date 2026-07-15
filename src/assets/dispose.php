<?php

declare(strict_types=1);

/**
 * src/assets/dispose.php (GET /assets/dispose?uuid=…)
 *
 * Sell or scrap an asset and take it off the balance sheet.
 *
 * The page shows the four-sided entry it will post, and the gain or loss that will
 * fall out of it — because "I sold the old motorbike for 300,000" is a sentence with
 * consequences in four accounts, and the person clicking the button should see them.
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
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('assets.manage');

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
    'SELECT * FROM fixed_assets WHERE uuid = :uuid AND {tenant_scope}',
    ['uuid' => $uuid]
)->fetch();

if ($asset === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}
if ($asset['status'] !== 'in_use') {
    flash_set('assets_error', 'That asset has already been disposed of.');
    redirect_to('/assets/view?uuid=' . urlencode($uuid));
}

$cost = (int) $asset['purchase_cost_minor'];
$accum = (int) $asset['accumulated_depreciation_minor'];
$nbv = $cost - $accum;

$pageTitle = 'Dispose of asset';
$activeNavItem = 'assets';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/assets.css">

<main class="app-content as" id="main-content">

    <a href="/assets/view?uuid=<?= e($uuid) ?>" class="as-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to the asset
    </a>

    <div class="as-head">
        <div>
            <h1>Dispose of <?= e((string) $asset['name']) ?></h1>
            <p>Take it off the balance sheet and book whatever gain or loss falls out.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="as-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <div class="as-warn">
        <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <span>
            This asset's <strong>book value is <?= e($money($nbv)) ?></strong> (cost <?= e($money($cost)) ?>
            less <?= e($money($accum)) ?> of depreciation).
            If you sell it for more than that, the difference is a <strong>gain</strong>; for less, a
            <strong>loss</strong>. Either is normal — it just means the depreciation estimate turned out slightly off,
            which it always does. Depreciation will first be brought up to the disposal date, so the book value the
            proceeds are measured against is the real one.
        </span>
    </div>

    <form method="POST" action="/assets/dispose" data-guard-resubmit novalidate>
        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('assets.dispose')) ?>">
        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
        <input type="hidden" name="uuid" value="<?= e($uuid) ?>">

        <div class="as-card">
            <div class="as-body">
                <div class="hfld">
                    <label for="disposal_type">What happened to it?</label>
                    <select id="disposal_type" name="disposal_type" required>
                        <option value="sold" <?= old('disposal_type') === 'sold' ? 'selected' : '' ?>>Sold — money was received</option>
                        <option value="scrapped" <?= old('disposal_type') === 'scrapped' ? 'selected' : '' ?>>Scrapped — it is simply gone</option>
                    </select>
                    <div class="hint">A scrapped asset raises nothing. If money changed hands, it was a sale — calling it anything else hides real income.</div>
                </div>

                <div class="as-grid-2">
                    <div class="hfld">
                        <label for="proceeds">Sale proceeds (<?= e($currency) ?>)</label>
                        <input type="text" id="proceeds" name="proceeds" inputmode="decimal"
                               value="<?= old('proceeds') ?>" placeholder="0.00" autocomplete="off">
                        <div class="hint">Leave at 0 if it was scrapped.</div>
                    </div>

                    <div class="hfld">
                        <label for="disposed_on">Date disposed</label>
                        <input type="date" id="disposed_on" name="disposed_on"
                               value="<?= e(old('disposed_on') ?: date('Y-m-d')) ?>"
                               max="<?= e(date('Y-m-d')) ?>" required>
                    </div>
                </div>

                <div class="hfld">
                    <label for="proceeds_into">Money received into</label>
                    <select id="proceeds_into" name="proceeds_into">
                        <option value="cash" <?= old('proceeds_into') !== 'bank' ? 'selected' : '' ?>>Cash on hand</option>
                        <option value="bank" <?= old('proceeds_into') === 'bank' ? 'selected' : '' ?>>Bank account</option>
                    </select>
                </div>

                <div class="hfld">
                    <label for="reason">Reason <span class="as-muted" style="font-weight:400;">(optional)</span></label>
                    <input type="text" id="reason" name="reason" value="<?= old('reason') ?>" maxlength="255"
                           placeholder="e.g. Replaced with a newer model" autocomplete="off">
                </div>
            </div>

            <div class="as-body" style="border-top:1px solid var(--h-line);background:#f8fafb;">
                <p class="as-post" style="margin:0;">
                    <strong>This will post:</strong><br>
                    <code>Dr Cash/Bank</code> whatever you received<br>
                    <code>Dr Accumulated Depreciation</code> <?= e($money($accum)) ?> — clearing what was charged against it<br>
                    <code>Cr Fixed Assets</code> <?= e($money($cost)) ?> — removing its original cost<br>
                    <code>Dr/Cr Gain or Loss on Disposal</code> the difference
                </p>
            </div>
        </div>

        <button type="submit" class="hsubmit" style="max-width:280px;" data-loading-text="Disposing…">
            Dispose of this asset
        </button>
    </form>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
