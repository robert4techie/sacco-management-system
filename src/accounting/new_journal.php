<?php

declare(strict_types=1);

/**
 * src/accounting/new_journal.php (GET /accounting/new_journal)
 *
 * A manual journal entry — for the adjustments the automated postings don't cover
 * (a correction, a depreciation charge, an accrual).
 *
 * THE ONE RULE: debits must equal credits. Every entry has two sides, and the
 * ledger will refuse anything that doesn't balance. The form now tallies both
 * columns live and tells you the difference as you type, so you find out before
 * you submit rather than being bounced back afterwards. That is convenience only —
 * JournalService is the authority and re-checks everything server-side.
 *
 * A line takes exactly ONE of a debit or a credit, never both. If money leaves one
 * account it must arrive in another; a line that is both is not a transaction, it
 * is a typo.
 *
 * The date may be today or earlier — correcting last month is normal bookkeeping —
 * but never in the future. A future-dated entry sits invisible in the ledger and
 * then silently appears in past-dated statements later.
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
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('accounting.manage');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');

$accounts = Database::scoped(
    "SELECT id, code, name, account_type FROM chart_of_accounts
     WHERE status = 'active' AND {tenant_scope} ORDER BY code"
)->fetchAll();

$pageTitle = 'Manual journal entry';
$activeNavItem = 'accounting';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/accounting.css">

<main class="app-content ac" id="main-content">

    <a href="/accounting/journal" class="ac-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to journal
    </a>

    <div class="ac-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Manual journal entry
            </h1>
            <p>Debits must equal credits. Each line takes one or the other, never both.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="ac-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <?php if ($accounts === []): ?>
        <div class="ac-card">
            <div class="ac-empty">
                <p>No active accounts</p>
                <span>The chart of accounts has nothing to post to.</span>
            </div>
        </div>
    <?php else: ?>
        <form method="POST" action="/accounting/new_journal" data-guard-resubmit novalidate
              id="journal-form" data-decimals="<?= e((string) $decimals) ?>" data-currency="<?= e($currency) ?>">
            <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('accounting.new_journal')) ?>">
            <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">

            <div class="ac-card">
                <div class="ac-body">
                    <div class="ac-grid-2">
                        <div class="hfld">
                            <label for="entry_date">Entry date</label>
                            <!-- max=today: the ledger refuses future-dated entries, so the
                                 picker shouldn't offer them either. -->
                            <input type="date" id="entry_date" name="entry_date"
                                   value="<?= e(old('entry_date') ?: date('Y-m-d')) ?>"
                                   max="<?= e(date('Y-m-d')) ?>" required>
                            <div class="hint">Today or earlier. Future dates are not allowed.</div>
                        </div>
                        <div class="hfld">
                            <label for="memo">Memo</label>
                            <input type="text" id="memo" name="memo" maxlength="255" value="<?= old('memo') ?>"
                                   placeholder="Why this entry exists" autocomplete="off">
                            <div class="hint">Whoever reads this in a year should understand it.</div>
                        </div>
                    </div>
                </div>

                <div class="ac-card-head" style="border-top:1px solid var(--h-line);">
                    <div class="ttl">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                        <h2>Lines</h2>
                    </div>
                    <button type="button" class="hbtn hbtn-outline" id="ac-add-line">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        Add line
                    </button>
                </div>

                <div class="ac-body" style="padding-top:8px;">
                    <table class="ac-lines" id="ac-lines">
                        <thead>
                            <tr>
                                <th>Account</th>
                                <th class="r" style="width:150px;">Debit (<?= e($currency) ?>)</th>
                                <th class="r" style="width:150px;">Credit (<?= e($currency) ?>)</th>
                                <th style="width:34px;"></th>
                            </tr>
                        </thead>
                        <tbody id="ac-lines-body">
                            <?php for ($i = 0; $i < 2; $i++): ?>
                                <tr class="ac-line-row">
                                    <td>
                                        <select name="account_id[]">
                                            <option value="">— choose an account —</option>
                                            <?php foreach ($accounts as $a): ?>
                                                <option value="<?= e((string) $a['id']) ?>"><?= e($a['code'] . ' · ' . $a['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td><input type="text" name="debit[]" class="ac-debit" inputmode="decimal" placeholder="0.00" autocomplete="off"></td>
                                    <td><input type="text" name="credit[]" class="ac-credit" inputmode="decimal" placeholder="0.00" autocomplete="off"></td>
                                    <td>
                                        <button type="button" class="ac-del" aria-label="Remove line">
                                            <svg viewBox="0 0 24 24"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                        </button>
                                    </td>
                                </tr>
                            <?php endfor; ?>
                        </tbody>
                    </table>
                </div>

                <div class="ac-tally">
                    <div>
                        <div class="l">Total debits</div>
                        <div class="v" id="ac-total-debit">—</div>
                    </div>
                    <div>
                        <div class="l">Total credits</div>
                        <div class="v" id="ac-total-credit">—</div>
                    </div>
                    <div>
                        <div class="l">Difference</div>
                        <div class="v" id="ac-difference">—</div>
                    </div>
                </div>

                <div class="ac-diff bad" id="ac-balance-msg">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <span id="ac-balance-text">Add at least two lines. Debits must equal credits.</span>
                </div>
            </div>

            <button type="submit" class="hsubmit" id="ac-submit" style="max-width:240px;" data-loading-text="Posting…">
                Post entry
            </button>
        </form>
    <?php endif; ?>
</main>

<script src="/js/accounting-journal.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
