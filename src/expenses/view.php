<?php

declare(strict_types=1);

/**
 * src/expenses/view.php (GET /expenses/view?uuid=…)
 *
 * Expense detail and the approval decision.
 *
 * MAKER-CHECKER. Approving is the moment money leaves the SACCO: it posts
 * Dr <expense account> / Cr Cash-or-Bank and marks the expense paid. So the
 * approver must be a DIFFERENT person from the requester. That rule is enforced
 * in the action — the security boundary lives there, not here — but this page
 * must not offer a button that can never work.
 *
 * It used to. Anyone with expenses.approve saw "Approve & pay" on their OWN
 * request, clicked it, and got an error. Now the button is replaced by a plain
 * explanation of why they cannot approve it, and who can.
 *
 * The page also shows the exact double-entry that approval will post, and warns
 * up front if the funding account does not hold enough money — rather than letting
 * someone click Approve and discover it then.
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
require_permission('expenses.view');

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

$expense = Database::scoped(
    "SELECT e.*, req.full_name AS requested_by_name, apr.full_name AS approved_by_name,
            rej.full_name AS rejected_by_name, coa.name AS account_name
     FROM expenses e
     JOIN users req ON req.id = e.requested_by
     LEFT JOIN users apr ON apr.id = e.approved_by
     LEFT JOIN users rej ON rej.id = e.rejected_by
     LEFT JOIN chart_of_accounts coa ON coa.code = e.gl_account_code AND coa.tenant_id = e.tenant_id
     WHERE e.uuid = :uuid AND e.{tenant_scope}",
    ['uuid' => $uuid]
)->fetch();

if ($expense === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$roleId = (int) SessionManager::roleId();
$userId = (int) SessionManager::userId();
$amountMinor = (int) $expense['amount_minor'];

$isPending = $expense['status'] === 'pending_approval';
$hasApprovePerm = RoleChecker::hasPermission($roleId, 'expenses.approve');
$isOwnRequest = (int) $expense['requested_by'] === $userId;

// The requester may not approve their own spend, however senior they are. This is
// the whole point of maker-checker, and the reason an approve button is not shown.
$canDecide = $isPending && $hasApprovePerm && !$isOwnRequest;
$blockedBecauseOwn = $isPending && $hasApprovePerm && $isOwnRequest;

// Is there actually money in the account this would be paid from?
$fundingCode = $expense['paid_from'] === 'bank' ? '1020' : '1010';
$fundingLabel = $expense['paid_from'] === 'bank' ? 'Bank account' : 'Cash on hand';
$availableMinor = 0;
$fundsShort = false;
if ($isPending && RoleChecker::hasPermission($roleId, 'accounting.view')) {
    try {
        $availableMinor = JournalService::accountBalanceByCode($tenant->id(), $fundingCode);
        $fundsShort = $availableMinor < $amountMinor;
    } catch (\RuntimeException) {
        $availableMinor = 0; // account not configured; approval will say so plainly
    }
}

$pageTitle = (string) $expense['category'];
$activeNavItem = 'expenses';
$successMessage = flash_get('expenses_success');
$errorMessage = flash_get('expenses_error');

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
            <h1><?= e((string) $expense['category']) ?></h1>
            <p><?= e($money($amountMinor)) ?> · incurred <?= e(date('j M Y', strtotime((string) $expense['incurred_on']))) ?></p>
        </div>
        <div class="ex-pills">
            <span class="ex-badge <?= e((string) $expense['status']) ?>" style="font-size:.75rem;padding:7px 15px;">
                <?= e(str_replace('_', ' ', (string) $expense['status'])) ?>
            </span>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="ex-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="ex-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="ex-card">
        <table class="ex-kv">
            <tr>
                <td>Amount</td>
                <td><span class="amt"><?= e($money($amountMinor)) ?></span></td>
            </tr>
            <tr>
                <td>Expense account</td>
                <td>
                    <?= e((string) ($expense['gl_account_code'] ?? '—')) ?>
                    <?php if (!empty($expense['account_name'])): ?>
                        · <?= e((string) $expense['account_name']) ?>
                    <?php else: ?>
                        <span class="ex-muted">· account no longer in the chart of accounts</span>
                    <?php endif; ?>
                </td>
            </tr>
            <tr><td>Paid from</td><td><?= e($fundingLabel) ?></td></tr>
            <tr><td>Date incurred</td><td><?= e(date('j F Y', strtotime((string) $expense['incurred_on']))) ?></td></tr>
            <tr><td>Note</td><td><?= e((string) ($expense['description'] ?: '—')) ?></td></tr>
            <tr><td>Requested by</td><td><?= e((string) $expense['requested_by_name']) ?><?= $isOwnRequest ? ' (you)' : '' ?></td></tr>

            <?php if (in_array($expense['status'], ['approved', 'paid'], true)): ?>
                <tr><td>Approved by</td><td><?= e((string) ($expense['approved_by_name'] ?? '—')) ?></td></tr>
            <?php endif; ?>
            <?php if ($expense['status'] === 'rejected'): ?>
                <tr><td>Rejected by</td><td><?= e((string) ($expense['rejected_by_name'] ?? '—')) ?></td></tr>
                <tr><td>Reason</td><td><?= e((string) ($expense['rejection_reason'] ?? '—')) ?></td></tr>
            <?php endif; ?>
            <?php if ($expense['status'] === 'paid' && !empty($expense['journal_entry_id'])): ?>
                <tr>
                    <td>Ledger entry</td>
                    <td><a class="ex-link" href="/accounting/journal">Posted to the journal on <?= e(date('j M Y', strtotime((string) $expense['incurred_on']))) ?></a></td>
                </tr>
            <?php endif; ?>
        </table>

        <?php if ($canDecide): ?>
            <div class="ex-decide">
                <h3>Approval decision</h3>
                <p class="posting">
                    Approving pays this now and posts it to the ledger, dated
                    <strong><?= e(date('j M Y', strtotime((string) $expense['incurred_on']))) ?></strong> —
                    the day it was incurred, not today, so it lands in the right accounting period.<br>
                    <code>Dr <?= e((string) $expense['category']) ?> <?= e($money($amountMinor)) ?></code>
                    <code>Cr <?= e($fundingLabel) ?> <?= e($money($amountMinor)) ?></code>
                </p>

                <?php if ($fundsShort): ?>
                    <div class="ex-blocked" style="margin-bottom:14px;background:#ffebee;border-color:#ef9a9a;color:#b71c1c;">
                        <svg viewBox="0 0 24 24"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        <span>
                            <strong>Not enough money in <?= e(strtolower($fundingLabel)) ?>.</strong>
                            It holds <?= e($money($availableMinor)) ?> and this expense is <?= e($money($amountMinor)) ?>.
                            Approval will be refused — you cannot pay out money the SACCO is not holding, and in a
                            SACCO the till is largely members' savings.
                        </span>
                    </div>
                <?php endif; ?>

                <div class="ex-actions">
                    <form method="POST" action="/expenses/approve" data-guard-resubmit>
                        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('expenses.approve')) ?>">
                        <input type="hidden" name="uuid" value="<?= e((string) $expense['uuid']) ?>">
                        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                        <button type="submit" class="hbtn hbtn-primary" data-loading-text="Posting…" <?= $fundsShort ? 'disabled' : '' ?>>
                            <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                            Approve &amp; pay
                        </button>
                    </form>

                    <form method="POST" action="/expenses/reject" class="reject-row">
                        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('expenses.reject')) ?>">
                        <input type="hidden" name="uuid" value="<?= e((string) $expense['uuid']) ?>">
                        <input type="text" name="reason" placeholder="Reason for rejection" maxlength="255" required>
                        <button type="submit" class="hbtn hbtn-danger">Reject</button>
                    </form>
                </div>
            </div>

        <?php elseif ($blockedBecauseOwn): ?>
            <div class="ex-decide">
                <h3>You cannot approve this</h3>
                <div class="ex-blocked">
                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <span>
                        You requested this expense, so you cannot also approve it — however senior you are.
                        Approving is the moment the money actually leaves, and one person should never be able to
                        both authorise a spend and pay it. Another approver has to sign this off.
                    </span>
                </div>
            </div>

        <?php elseif ($isPending): ?>
            <div class="ex-decide">
                <h3>Awaiting approval</h3>
                <div class="ex-blocked">
                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <span>Nothing has been paid and nothing has been posted to the ledger. This expense is waiting for someone with approval rights to decide on it.</span>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
