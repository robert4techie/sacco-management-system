<?php

declare(strict_types=1);

/**
 * src/income/edit.php (GET /income/edit?uuid=…)
 *
 * Correct a recorded income entry.
 *
 * This is an "edit" only from where you are standing. Underneath, nothing is
 * edited — the original ledger entry is REVERSED with an equal and opposite entry,
 * and the corrected figures are posted as a new one. The accounts end up precisely
 * where an edit would have left them.
 *
 * The page says so plainly, because the person using it deserves to know what their
 * click actually does to the books.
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
require_permission('income.record');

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

$record = Database::scoped(
    'SELECT ir.*, u.full_name AS recorded_by_name
     FROM income_records ir JOIN users u ON u.id = ir.recorded_by
     WHERE ir.uuid = :uuid AND ir.{tenant_scope}',
    ['uuid' => $uuid]
)->fetch();

if ($record === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

// An entry that has already been reversed or corrected must not be touched again —
// a second cancellation would corrupt the very accounts the correction claims to fix.
if ($record['status'] !== 'posted') {
    flash_set('income_error', 'That entry has already been ' . $record['status'] . '. It cannot be changed again.');
    redirect_to('/income/list');
}

$categories = [
    'membership_fee' => 'Membership fee',
    'loan_processing_fee' => 'Loan processing fee',
    'fine' => 'Fine / penalty',
    'other' => 'Other income',
];

$curCategory = old('category') ?: (string) $record['category'];
$curInto = old('received_into') ?: (string) $record['received_into'];
$curDate = old('received_on') ?: (string) $record['received_on'];
$curAmount = old('amount') ?: number_format((int) $record['amount_minor'] / (10 ** $decimals), $decimals, '.', '');
$curDesc = old('description') !== '' ? old('description') : (string) ($record['description'] ?? '');

$pageTitle = 'Correct income entry';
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
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.12 2.12 0 0 1 3 3L12 15l-4 1 1-4z"/></svg>
                Correct this entry
            </h1>
            <p>Put the figures right. The books will be corrected properly, not quietly rewritten.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="in-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <div class="in-warn">
        <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <span>
            <strong>A posted ledger entry is never edited.</strong> Saving this will
            <strong>reverse</strong> the original with an equal and opposite entry, then post your corrected figures as
            a new one. Your accounts end up exactly where an edit would have put them — but the mistake and its
            correction both stay on the record. That is what protects you, and the member, if anyone ever asks what
            happened to this money.
        </span>
    </div>

    <div class="in-orig">
        <div class="l">The entry being corrected</div>
        <div class="v">
            <strong><?= e($money((int) $record['amount_minor'])) ?></strong>
            · <?= e($categories[$record['category']] ?? (string) $record['category']) ?>
            · into <?= e((string) $record['received_into']) ?>
            · received <?= e(date('j M Y', strtotime((string) $record['received_on']))) ?>
            · recorded by <?= e((string) $record['recorded_by_name']) ?>
        </div>
    </div>

    <form method="POST" action="/income/edit" data-guard-resubmit novalidate>
        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('income.edit')) ?>">
        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
        <input type="hidden" name="uuid" value="<?= e((string) $record['uuid']) ?>">

        <div class="in-card">
            <div class="in-body">
                <div class="hfld">
                    <label for="category">Category</label>
                    <select id="category" name="category" required>
                        <?php foreach ($categories as $val => $label): ?>
                            <option value="<?= e($val) ?>" <?= $curCategory === $val ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="in-grid-2">
                    <div class="hfld">
                        <label for="amount">Correct amount (<?= e($currency) ?>)</label>
                        <input type="text" id="amount" name="amount" inputmode="decimal" value="<?= e($curAmount) ?>"
                               required autocomplete="off"
                               class="<?= validation_error('amount') !== '' ? 'field-error' : '' ?>">
                        <?php if (validation_error('amount') !== ''): ?>
                            <div class="field-error-message"><?= validation_error('amount') ?></div>
                        <?php endif; ?>
                    </div>

                    <div class="hfld">
                        <label for="received_on">Date received</label>
                        <input type="date" id="received_on" name="received_on" value="<?= e($curDate) ?>"
                               max="<?= e(date('Y-m-d')) ?>" required>
                    </div>
                </div>

                <div class="hfld">
                    <label for="received_into">Received into</label>
                    <select id="received_into" name="received_into" required>
                        <option value="cash" <?= $curInto === 'cash' ? 'selected' : '' ?>>Cash on hand</option>
                        <option value="bank" <?= $curInto === 'bank' ? 'selected' : '' ?>>Bank account</option>
                    </select>
                </div>

                <div class="hfld">
                    <label for="description">Note</label>
                    <input type="text" id="description" name="description" value="<?= e($curDesc) ?>"
                           maxlength="255" autocomplete="off">
                </div>

                <div class="hfld">
                    <label for="reason">Reason for the correction <span style="color:#c62828;">*</span></label>
                    <input type="text" id="reason" name="reason" value="<?= old('reason') ?>" maxlength="255"
                           required autocomplete="off" placeholder="e.g. Amount was keyed as 500,000 instead of 50,000">
                    <div class="hint">Required. This is written onto the reversing ledger entry. A change to the books with no explanation is not a correction.</div>
                </div>
            </div>
        </div>

        <button type="submit" class="hsubmit" style="max-width:300px;" data-loading-text="Correcting…">
            Reverse &amp; post the correction
        </button>
    </form>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
