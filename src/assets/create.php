<?php

declare(strict_types=1);

/**
 * src/assets/create.php (GET /assets/create)
 *
 * Acquire a fixed asset. This posts to the ledger immediately:
 *   Dr Fixed Assets / Cr Cash-or-Bank
 *
 * Buying an asset is not an expense — it swaps one asset (money) for another (the
 * thing). It costs the SACCO nothing on the day. The cost is recognised gradually,
 * as DEPRECIATION, over the years the asset is actually used. That is why the useful
 * life and salvage value matter: they decide how much of the cost hits the income
 * statement each month.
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
use App\Core\JournalService;
use App\Core\Money;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('assets.manage');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$branches = Database::scoped(
    "SELECT id, name FROM branches WHERE status = 'active' AND {tenant_scope} ORDER BY name"
)->fetchAll();

// Show what the SACCO can actually afford, so nobody records a 5,000,000 vehicle
// against a till holding 80,000 and only finds out on submit.
$cashAvailable = null;
$bankAvailable = null;
if (RoleChecker::hasPermission((int) SessionManager::roleId(), 'accounting.view')) {
    // NOTE: do NOT use ['1010' => 'cash'] here. PHP silently casts a numeric string
    // array key to an int, so '1010' arrives as int 1010 and the string type hint
    // blows up. Account codes are strings and must stay strings.
    try {
        $cashAvailable = JournalService::accountBalanceByCode($tenant->id(), '1010');
    } catch (\RuntimeException) {
        $cashAvailable = null;
    }
    try {
        $bankAvailable = JournalService::accountBalanceByCode($tenant->id(), '1020');
    } catch (\RuntimeException) {
        $bankAvailable = null;
    }
}

$oldPaidFrom = old('paid_from') ?: 'cash';
$oldMethod = old('depreciation_method') ?: 'straight_line';

$pageTitle = 'Acquire asset';
$activeNavItem = 'assets';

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
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Acquire asset
            </h1>
            <p>Buying an asset is not a cost — it becomes one gradually, as depreciation.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="as-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <form method="POST" action="/assets/create" data-guard-resubmit novalidate>
        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('assets.create')) ?>">
        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">

        <div class="as-card">
            <div class="as-body">
                <div class="as-grid-2">
                    <div class="hfld">
                        <label for="name">Asset name</label>
                        <input type="text" id="name" name="name" value="<?= old('name') ?>" maxlength="150"
                               required autocomplete="off" placeholder="e.g. Office motorcycle">
                        <?php if (validation_error('name') !== ''): ?>
                            <div class="field-error-message"><?= validation_error('name') ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="hfld">
                        <label for="category">Category</label>
                        <input type="text" id="category" name="category" value="<?= old('category') ?>" maxlength="100"
                               required autocomplete="off" placeholder="e.g. Vehicles, Furniture, Computers">
                    </div>
                </div>

                <div class="as-grid-2">
                    <div class="hfld">
                        <label for="amount">Purchase cost (<?= e($currency) ?>)</label>
                        <input type="text" id="amount" name="amount" inputmode="decimal"
                               value="<?= old('amount') ?>" placeholder="0.00" required autocomplete="off"
                               class="<?= validation_error('amount') !== '' ? 'field-error' : '' ?>">
                        <?php if (validation_error('amount') !== ''): ?>
                            <div class="field-error-message"><?= validation_error('amount') ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="hfld">
                        <label for="purchase_date">Purchase date</label>
                        <input type="date" id="purchase_date" name="purchase_date"
                               value="<?= e(old('purchase_date') ?: date('Y-m-d')) ?>"
                               max="<?= e(date('Y-m-d')) ?>" required>
                        <div class="hint">Depreciation is pro-rated from this day — an asset bought on the 20th earns only part of that month's charge.</div>
                    </div>
                </div>

                <div class="hfld">
                    <label for="paid_from">Paid from</label>
                    <select id="paid_from" name="paid_from" required>
                        <option value="cash" <?= $oldPaidFrom === 'cash' ? 'selected' : '' ?>>
                            Cash on hand<?= $cashAvailable !== null ? ' — ' . $money($cashAvailable) . ' available' : '' ?>
                        </option>
                        <option value="bank" <?= $oldPaidFrom === 'bank' ? 'selected' : '' ?>>
                            Bank account<?= $bankAvailable !== null ? ' — ' . $money($bankAvailable) . ' available' : '' ?>
                        </option>
                    </select>
                    <div class="hint">You cannot buy an asset with money the SACCO is not holding — that till is largely members' savings.</div>
                </div>

                <?php if ($branches !== []): ?>
                    <div class="hfld">
                        <label for="branch_id">Branch <span class="as-muted" style="font-weight:400;">(optional)</span></label>
                        <select id="branch_id" name="branch_id">
                            <option value="">Head office / unassigned</option>
                            <?php foreach ($branches as $b): ?>
                                <option value="<?= e((string) $b['id']) ?>" <?= old('branch_id') === (string) $b['id'] ? 'selected' : '' ?>>
                                    <?= e((string) $b['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <div class="as-card-head" style="border-top:1px solid var(--h-line);">
                <div class="ttl"><h2>Depreciation</h2></div>
                <span class="as-muted">How the cost is spread over the asset's life</span>
            </div>

            <div class="as-body">
                <div class="as-grid-2">
                    <div class="hfld">
                        <label for="depreciation_method">Method</label>
                        <select id="depreciation_method" name="depreciation_method" required>
                            <option value="straight_line" <?= $oldMethod === 'straight_line' ? 'selected' : '' ?>>
                                Straight line — the same amount every month
                            </option>
                            <option value="reducing_balance" <?= $oldMethod === 'reducing_balance' ? 'selected' : '' ?>>
                                Reducing balance — more early, less later
                            </option>
                        </select>
                        <div class="hint">Straight line suits furniture and buildings. Reducing balance suits things that lose value fastest when new, like vehicles and computers.</div>
                    </div>

                    <div class="hfld">
                        <label for="useful_life_years">Useful life (years)</label>
                        <input type="number" id="useful_life_years" name="useful_life_years" min="1" max="100"
                               value="<?= e(old('useful_life_years') ?: '5') ?>" required>
                        <div class="hint">How long the SACCO expects to actually use it.</div>
                    </div>
                </div>

                <div class="hfld">
                    <label for="salvage_value">Salvage value (<?= e($currency) ?>)</label>
                    <input type="text" id="salvage_value" name="salvage_value" inputmode="decimal"
                           value="<?= e(old('salvage_value') ?: '0') ?>" autocomplete="off">
                    <div class="hint">What it should still be worth at the end of its life. Depreciation never takes an asset below this.</div>
                </div>
            </div>
        </div>

        <button type="submit" class="hsubmit" style="max-width:240px;" data-loading-text="Recording…">
            Acquire asset
        </button>
    </form>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
