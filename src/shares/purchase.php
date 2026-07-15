<?php

declare(strict_types=1);

/**
 * src/shares/purchase.php (GET /shares/purchase)
 *
 * Form to initiate a share purchase. Submitting creates a PENDING request
 * (maker); a manager must approve before any shares are issued.
 *
 * The amount is computed server-side from the share price AT REQUEST TIME and
 * stored on the pending row — so the member pays the price they agreed to, even
 * if the product price changes before a manager gets to it. The cost preview
 * here is that same arithmetic shown live; it is indicative only in the sense
 * that the server recomputes it and does not trust anything posted from here.
 *
 * (The previous version of this comment claimed the price was taken at approval
 * time. It never was — and it shouldn't be.)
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
require_permission('shares.purchase.request');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$product = Database::scoped(
    "SELECT id, name, share_value_minor, min_shares
     FROM share_products WHERE status = 'active' AND {tenant_scope} ORDER BY id LIMIT 1"
)->fetch();

$pageTitle = 'Record share purchase';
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

    <div class="sh-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Record share purchase
            </h1>
            <p>Goes to a manager for approval — no shares are issued until then.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="sh-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <?php if ($product === false): ?>
        <div class="sh-card">
            <div class="sh-empty">
                <p>No active share product</p>
                <span>Configure a share product before recording purchases.</span>
            </div>
        </div>
    <?php else: ?>
        <?php
        $shareValueMinor = (int) $product['share_value_minor'];
        $minShares = (int) $product['min_shares'];
        ?>
        <div class="sh-form-grid">

            <div class="sh-card">
                <div class="sh-card-head">
                    <div class="ttl">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                        <h2>Purchase details</h2>
                    </div>
                </div>

                <div class="sh-fbody">
                    <form method="POST" action="/shares/purchase" data-guard-resubmit novalidate
                          id="share-form"
                          data-lookup-url="/api/share_member_lookup"
                          data-share-value="<?= e((string) $shareValueMinor) ?>"
                          data-min-shares="<?= e((string) $minShares) ?>"
                          data-currency="<?= e($currency) ?>"
                          data-decimals="<?= e((string) $decimals) ?>"
                          data-mode="purchase">

                        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('shares.purchase')) ?>">
                        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                        <input type="hidden" name="product_id" id="product_id" value="<?= e((string) $product['id']) ?>">

                        <div class="hfld <?= validation_error('member_no') !== '' ? 'invalid' : '' ?>" data-field="member_no">
                            <label for="member_no">Member number</label>
                            <input type="text" id="member_no" name="member_no" value="<?= old('member_no') ?>"
                                   placeholder="e.g. KPAS-000001" autocomplete="off" required
                                   data-lookup="buyer">
                            <div class="err"><?= validation_error('member_no') !== '' ? validation_error('member_no') : 'Enter a member number.' ?></div>
                        </div>

                        <!-- Filled live by shares-form.js; server re-checks everything on submit. -->
                        <div class="lk hidden" id="lk-buyer" data-lookup-card="buyer"></div>

                        <div class="hfld <?= validation_error('shares_count') !== '' ? 'invalid' : '' ?>" data-field="shares_count">
                            <label for="shares_count">Number of shares</label>
                            <input class="big" type="text" id="shares_count" name="shares_count" inputmode="numeric"
                                   value="<?= old('shares_count') ?>" placeholder="0" autocomplete="off" required>
                            <div class="err"><?= validation_error('shares_count') !== '' ? validation_error('shares_count') : 'Enter a whole number of shares.' ?></div>
                            <div class="hint">
                                Minimum <?= e(number_format($minShares)) ?> ·
                                <?= e($money($shareValueMinor)) ?> per share
                            </div>
                        </div>

                        <div class="hfld">
                            <label for="note">Note (optional)</label>
                            <input type="text" id="note" name="note" maxlength="255" value="<?= old('note') ?>" autocomplete="off">
                        </div>

                        <button type="submit" class="hsubmit" id="share-submit" data-loading-text="Submitting…">
                            Submit for approval
                        </button>
                    </form>
                </div>
            </div>

            <!-- Live cost preview -->
            <div class="sh-card sh-preview">
                <div class="sh-card-head">
                    <div class="ttl">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><line x1="2" y1="12" x2="22" y2="12"/></svg>
                        <h2>Cost</h2>
                    </div>
                </div>
                <div class="sh-fbody">
                    <div class="pv-row">
                        <span class="l">Product</span>
                        <span class="v"><?= e($product['name']) ?></span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Price per share</span>
                        <span class="v"><?= e($money($shareValueMinor)) ?></span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Shares</span>
                        <span class="v" id="pv-shares">—</span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Currently holds</span>
                        <span class="v" id="pv-held">—</span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Holding after purchase</span>
                        <span class="v" id="pv-after">—</span>
                    </div>

                    <div class="pv-total">
                        <span class="l">Total cost</span>
                        <span class="v" id="pv-total"><?= e($money(0)) ?></span>
                    </div>

                    <p class="pv-note">
                        The price is fixed at the moment this request is submitted, so the member pays what they
                        agreed to even if the share price changes before a manager approves.
                    </p>
                </div>
            </div>
        </div>
    <?php endif; ?>
</main>

<script src="/js/shares-form.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
