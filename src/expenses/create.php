<?php

declare(strict_types=1);

/**
 * src/expenses/create.php (GET /expenses/create)
 *
 * Request an operating expense. Nothing is paid and nothing hits the ledger here —
 * the expense enters as pending_approval and a DIFFERENT person must approve it.
 *
 * The date matters more than it looks. The expense will post to the ledger on the
 * day it was INCURRED, not the day it gets approved, so it lands in the right
 * accounting period. That also means it cannot be dated in the future: you cannot
 * have incurred a cost that has not happened yet, and the ledger refuses
 * future-dated entries anyway.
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
require_permission('expenses.request');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$accounts = Database::scoped(
    "SELECT code, name FROM chart_of_accounts
     WHERE account_type = 'expense' AND status = 'active' AND {tenant_scope} ORDER BY code"
)->fetchAll();

// Show what's actually available, so nobody requests 500,000 from a till holding
// 80,000 and only finds out at approval.
$cashAvailable = null;
$bankAvailable = null;
if (RoleChecker::hasPermission((int) SessionManager::roleId(), 'accounting.view')) {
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

$pageTitle = 'Record expense';
$activeNavItem = 'expenses';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/expenses.css">

<main class="app-content ex" id="main-content">

    <a href="/expenses/list" class="ex-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to expenses
    </a>

    <div class="ex-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Record expense
            </h1>
            <p>Submitted for approval. Nothing is paid and nothing hits the ledger until someone else approves it.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="ex-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <?php if ($accounts === []): ?>
        <div class="ex-card">
            <div class="ex-empty">
                <p>No expense accounts</p>
                <span>The chart of accounts has no active expense account to post to.</span>
            </div>
        </div>
    <?php else: ?>
        <form method="POST" action="/expenses/create" data-guard-resubmit novalidate>
            <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('expenses.create')) ?>">
            <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">

            <div class="ex-card">
                <div class="ex-body">
                    <div class="hfld">
                        <label for="gl_account_code">Expense account</label>
                        <select id="gl_account_code" name="gl_account_code" required
                                class="<?= validation_error('gl_account_code') !== '' ? 'field-error' : '' ?>">
                            <option value="">Choose an account…</option>
                            <?php foreach ($accounts as $a): ?>
                                <option value="<?= e((string) $a['code']) ?>" <?= old('gl_account_code') === $a['code'] ? 'selected' : '' ?>>
                                    <?= e($a['code'] . ' · ' . $a['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="hint">Which kind of cost this is. It decides where the expense lands in the accounts.</div>
                        <?php if (validation_error('gl_account_code') !== ''): ?>
                            <div class="field-error-message"><?= validation_error('gl_account_code') ?></div>
                        <?php endif; ?>
                    </div>

                    <div class="ex-grid-2">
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
                            <label for="incurred_on">Date incurred</label>
                            <input type="date" id="incurred_on" name="incurred_on"
                                   value="<?= e(old('incurred_on') ?: date('Y-m-d')) ?>"
                                   max="<?= e(date('Y-m-d')) ?>" required>
                            <div class="hint">The day the cost was actually incurred — that is the date it posts to the ledger.</div>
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
                        <div class="hint">Approval will be refused if this account does not hold enough. You cannot pay out money the SACCO is not holding.</div>
                    </div>

                    <div class="hfld">
                        <label for="description">Note <span class="ex-muted" style="font-weight:400;">(optional)</span></label>
                        <input type="text" id="description" name="description" value="<?= old('description') ?>"
                               maxlength="255" placeholder="What this was for" autocomplete="off">
                        <div class="hint">Whoever approves this should be able to tell what they are approving.</div>
                    </div>
                </div>
            </div>

            <button type="submit" class="hsubmit" style="max-width:260px;" data-loading-text="Submitting…">
                Submit for approval
            </button>
        </form>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
