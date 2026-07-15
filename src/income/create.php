<?php

declare(strict_types=1);

/**
 * src/income/create.php (GET /income/create)
 *
 * Record other income. This posts to the ledger IMMEDIATELY — Dr Cash/Bank,
 * Cr the matching income account — with no approval step, because money coming in
 * carries far less risk than money going out.
 *
 * That immediacy is why the date cannot be in the future (you have not received
 * money you have not received) and why a mistake has to be corrected rather than
 * edited: it is already in the accounts the moment you press the button.
 *
 * Interest income is deliberately NOT offered here. The loan module posts it
 * automatically as repayments come in; recording it by hand would count the same
 * income twice.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('income.record');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$currency = (string) $tenant->setting('currency_code', 'UGX');

$categories = [
    'membership_fee' => 'Membership fee',
    'loan_processing_fee' => 'Loan processing fee',
    'fine' => 'Fine / penalty',
    'other' => 'Other income',
];

$oldInto = old('received_into') ?: 'cash';

$pageTitle = 'Record income';
$activeNavItem = 'income';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/income.css">

<main class="app-content in" id="main-content">

    <a href="/income/list" class="in-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to income
    </a>

    <div class="in-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Record income
            </h1>
            <p>This posts to the ledger straight away — there is no approval step.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="in-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <div class="in-warn">
        <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <span>
            Check the amount before you submit. This hits the accounts immediately, and a posted ledger entry can
            never simply be edited — a mistake has to be <strong>corrected</strong>, which reverses the wrong entry and
            posts a new one. Both then stay on the record permanently. That is doable, but it is a lot tidier to get it
            right the first time.
        </span>
    </div>

    <form method="POST" action="/income/create" data-guard-resubmit novalidate>
        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('income.create')) ?>">
        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">

        <div class="in-card">
            <div class="in-body">
                <div class="hfld">
                    <label for="category">Category</label>
                    <select id="category" name="category" required>
                        <?php foreach ($categories as $val => $label): ?>
                            <option value="<?= e($val) ?>" <?= old('category') === $val ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hint">This decides which income account it credits. Interest on loans is posted automatically by the loan module — recording it here would count it twice.</div>
                </div>

                <div class="in-grid-2">
                    <div class="hfld">
                        <label for="amount">Amount (<?= e($currency) ?>)</label>
                        <input type="text" id="amount" name="amount" inputmode="decimal" value="<?= old('amount') ?>"
                               placeholder="0.00" required autocomplete="off"
                               class="<?= validation_error('amount') !== '' ? 'field-error' : '' ?>">
                        <?php if (validation_error('amount') !== ''): ?>
                            <div class="field-error-message"><?= validation_error('amount') ?></div>
                        <?php endif; ?>
                    </div>

                    <div class="hfld">
                        <label for="received_on">Date received</label>
                        <input type="date" id="received_on" name="received_on"
                               value="<?= e(old('received_on') ?: date('Y-m-d')) ?>"
                               max="<?= e(date('Y-m-d')) ?>" required>
                        <div class="hint">Cannot be in the future — the SACCO has not received it yet.</div>
                    </div>
                </div>

                <div class="hfld">
                    <label for="received_into">Received into</label>
                    <select id="received_into" name="received_into" required>
                        <option value="cash" <?= $oldInto === 'cash' ? 'selected' : '' ?>>Cash on hand</option>
                        <option value="bank" <?= $oldInto === 'bank' ? 'selected' : '' ?>>Bank account</option>
                    </select>
                    <div class="hint">Where the money actually went. This is the account that gets debited.</div>
                </div>

                <div class="hfld">
                    <label for="description">Note <span class="in-muted" style="font-weight:400;">(optional)</span></label>
                    <input type="text" id="description" name="description" value="<?= old('description') ?>"
                           maxlength="255" placeholder="What this was for" autocomplete="off">
                </div>
            </div>
        </div>

        <button type="submit" class="hsubmit" style="max-width:240px;" data-loading-text="Recording…">
            Record income
        </button>
    </form>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
