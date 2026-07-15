<?php

declare(strict_types=1);

/**
 * src/shares/transfer.php (GET /shares/transfer)
 *
 * Form to transfer shares from one member to another. Submitting creates a
 * PENDING request (maker); a manager approves before any holdings change.
 *
 * The sender's sufficiency shown here is a courtesy. The authoritative check
 * happens at approval time against a ROW-LOCKED holding
 * (ShareService::confirmTransfer), because the sender's balance can change
 * between request and approval — and a transfer approved on stale numbers would
 * move shares that are no longer there.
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
require_permission('shares.transfer.request');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$product = Database::scoped(
    "SELECT id, name, share_value_minor FROM share_products
     WHERE status = 'active' AND {tenant_scope} ORDER BY id LIMIT 1"
)->fetch();

$pageTitle = 'Transfer shares';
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
                <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
                Transfer shares
            </h1>
            <p>Goes to a manager for approval — no holdings change until then.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="sh-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <?php if ($product === false): ?>
        <div class="sh-card">
            <div class="sh-empty">
                <p>No active share product</p>
                <span>Configure a share product before transferring shares.</span>
            </div>
        </div>
    <?php else: ?>
        <?php $shareValueMinor = (int) $product['share_value_minor']; ?>
        <div class="sh-form-grid">

            <div class="sh-card">
                <div class="sh-card-head">
                    <div class="ttl">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
                        <h2>Transfer details</h2>
                    </div>
                </div>

                <div class="sh-fbody">
                    <form method="POST" action="/shares/transfer" data-guard-resubmit novalidate
                          id="share-form"
                          data-lookup-url="/api/share_member_lookup"
                          data-share-value="<?= e((string) $shareValueMinor) ?>"
                          data-min-shares="1"
                          data-currency="<?= e($currency) ?>"
                          data-decimals="<?= e((string) $decimals) ?>"
                          data-mode="transfer">

                        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('shares.transfer')) ?>">
                        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                        <input type="hidden" name="product_id" id="product_id" value="<?= e((string) $product['id']) ?>">

                        <div class="hfld <?= validation_error('from_member_no') !== '' ? 'invalid' : '' ?>" data-field="from_member_no">
                            <label for="from_member_no">From member (sender)</label>
                            <input type="text" id="from_member_no" name="from_member_no" value="<?= old('from_member_no') ?>"
                                   placeholder="e.g. KPAS-000001" autocomplete="off" required
                                   data-lookup="sender">
                            <div class="err"><?= validation_error('from_member_no') !== '' ? validation_error('from_member_no') : 'Enter the sending member number.' ?></div>
                        </div>
                        <div class="lk hidden" id="lk-sender" data-lookup-card="sender"></div>

                        <div class="hfld <?= validation_error('to_member_no') !== '' ? 'invalid' : '' ?>" data-field="to_member_no">
                            <label for="to_member_no">To member (recipient)</label>
                            <input type="text" id="to_member_no" name="to_member_no" value="<?= old('to_member_no') ?>"
                                   placeholder="e.g. KPAS-000002" autocomplete="off" required
                                   data-lookup="recipient">
                            <div class="err"><?= validation_error('to_member_no') !== '' ? validation_error('to_member_no') : 'Enter the receiving member number.' ?></div>
                        </div>
                        <div class="lk hidden" id="lk-recipient" data-lookup-card="recipient"></div>

                        <div class="hfld <?= validation_error('shares_count') !== '' ? 'invalid' : '' ?>" data-field="shares_count">
                            <label for="shares_count">Shares to transfer</label>
                            <input class="big" type="text" id="shares_count" name="shares_count" inputmode="numeric"
                                   value="<?= old('shares_count') ?>" placeholder="0" autocomplete="off" required>
                            <div class="err"><?= validation_error('shares_count') !== '' ? validation_error('shares_count') : 'Enter a whole number of shares.' ?></div>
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

            <!-- Live transfer preview -->
            <div class="sh-card sh-preview">
                <div class="sh-card-head">
                    <div class="ttl">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/></svg>
                        <h2>Effect</h2>
                    </div>
                </div>
                <div class="sh-fbody">
                    <div class="pv-row">
                        <span class="l">Product</span>
                        <span class="v"><?= e($product['name']) ?></span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Shares moving</span>
                        <span class="v" id="pv-shares">—</span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Sender holds</span>
                        <span class="v" id="pv-held">—</span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Sender left with</span>
                        <span class="v" id="pv-after">—</span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Recipient ends with</span>
                        <span class="v" id="pv-recipient-after">—</span>
                    </div>

                    <div class="pv-total">
                        <span class="l">Value moved</span>
                        <span class="v" id="pv-total"><?= e($money(0)) ?></span>
                    </div>

                    <p class="pv-note">
                        No money changes hands here — a transfer only moves ownership. The sender's holding is
                        re-checked against a locked balance when a manager approves.
                    </p>
                </div>
            </div>
        </div>
    <?php endif; ?>
</main>

<script src="/js/shares-form.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
