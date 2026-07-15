<?php

declare(strict_types=1);

/**
 * src/shares/pending.php (GET /shares/pending)
 *
 * The manager's approval queue for share purchases and transfers. Nothing here
 * has taken effect — a pending row is a request, not a movement.
 *
 * Kept as CARDS: each row is a decision needing context (who, how many, from
 * whom to whom, at what price) plus a required rejection reason. A table row
 * cannot carry that without becoming unreadable.
 *
 * Two things are shown that the old queue didn't, both because the server would
 * otherwise refuse the approval AFTER the manager clicked:
 *   - whether the receiving member is still ACTIVE (a member suspended since the
 *     request can no longer be issued or sent shares);
 *   - whether the sender still HOLDS enough shares (holdings move between
 *     request and approval).
 * The server re-checks both against locked rows regardless — this just means the
 * manager isn't clicking a button that was always going to fail.
 *
 * Visible to anyone who can approve at least one request type; each card's
 * buttons are then gated on the permission for THAT card's type.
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

require_login();

$roleId = (int) SessionManager::roleId();
$canApprovePurchase = RoleChecker::hasPermission($roleId, 'shares.purchase.approve');
$canApproveTransfer = RoleChecker::hasPermission($roleId, 'shares.transfer.approve');

if (!$canApprovePurchase && !$canApproveTransfer) {
    http_response_code(403);
    require __DIR__ . '/../../errors/403.php';
    exit;
}

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$myUserId = (int) SessionManager::userId();

// requested_by is NOT NULL (staff-initiated only), so the INNER JOIN on users is
// safe here — unlike the savings withdrawal queue, where member-portal requests
// leave it NULL and an INNER JOIN silently hid them.
$pending = Database::scoped(
    "SELECT pr.uuid, pr.request_type, pr.shares_count, pr.amount_minor, pr.note, pr.created_at,
            pr.requested_by, pr.member_id, pr.counterparty_member_id, pr.product_id,
            sp.name AS product_name,
            m.first_name, m.last_name, m.member_no, m.status AS member_status, m.uuid AS member_uuid,
            cp.first_name AS cp_first_name, cp.last_name AS cp_last_name,
            cp.member_no AS cp_member_no, cp.status AS cp_status, cp.uuid AS cp_uuid,
            u.full_name AS requested_by_name,
            COALESCE(sender_ms.shares_held, 0) AS sender_holds
     FROM pending_share_requests pr
     JOIN share_products sp ON sp.id = pr.product_id
     JOIN members m ON m.id = pr.member_id
     LEFT JOIN members cp ON cp.id = pr.counterparty_member_id
     JOIN users u ON u.id = pr.requested_by
     LEFT JOIN member_shares sender_ms
            ON sender_ms.member_id = pr.member_id
           AND sender_ms.product_id = pr.product_id
           AND sender_ms.tenant_id = pr.tenant_id
     WHERE pr.status = 'pending' AND pr.{tenant_scope}
     ORDER BY pr.created_at ASC"
)->fetchAll();

$totalPurchaseValue = 0;
foreach ($pending as $pr) {
    if ($pr['request_type'] === 'purchase') {
        $totalPurchaseValue += (int) $pr['amount_minor'];
    }
}

$pageTitle = 'Share approvals';
$activeNavItem = 'shares';
$successMessage = flash_get('shares_success');
$errorMessage = flash_get('shares_error');

// One token per intent per page load, reused across every card. Csrf::token()
// OVERWRITES the stored token for an intent on each call, so generating inside
// the loop would leave only the LAST card's token valid and every other card
// would fail the security check.
$approveToken = Csrf::token('shares.approve');
$rejectToken = Csrf::token('shares.reject');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/shares.css">

<main class="app-content sh" id="main-content">

    <a href="/shares/list" class="sh-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to share register
    </a>

    <div class="sh-head amber">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                Share approvals
            </h1>
            <p>No shares have moved. They move only when you approve.</p>
        </div>
        <div class="sh-pills">
            <div class="sh-pill"><span class="n"><?= e((string) count($pending)) ?></span><span class="l">Awaiting you</span></div>
            <?php if ($totalPurchaseValue > 0): ?>
                <div class="sh-pill"><span class="n"><?= e($money($totalPurchaseValue)) ?></span><span class="l">Purchase value</span></div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="sh-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="sh-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <?php if ($pending === []): ?>
        <div class="sh-card">
            <div class="sh-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                <p>Nothing to approve</p>
                <span>No share requests are awaiting a decision.</span>
            </div>
        </div>
    <?php else: ?>
        <?php foreach ($pending as $pr): ?>
            <?php
            $isPurchase = $pr['request_type'] === 'purchase';
            $shares = (int) $pr['shares_count'];
            $amount = (int) $pr['amount_minor'];

            // May THIS user decide THIS card? Permission is per request type.
            $mayDecide = $isPurchase ? $canApprovePurchase : $canApproveTransfer;

            // Maker != checker (server-enforced; shown so the button isn't a trap).
            $isOwnRequest = (int) $pr['requested_by'] === $myUserId;

            // Blockers the server would raise at approval time.
            $recipientStatus = $isPurchase ? $pr['member_status'] : $pr['cp_status'];
            $recipientInactive = $recipientStatus !== 'active';

            $senderHolds = (int) $pr['sender_holds'];
            $senderShort = !$isPurchase && $senderHolds < $shares;

            $blocked = $recipientInactive || $senderShort;
            ?>
            <div class="pr-card">
                <div class="pr-top">
                    <div style="flex:1; min-width:260px;">
                        <span class="hbadge <?= $isPurchase ? 'purchase' : 'transfer' ?>"><?= e((string) $pr['request_type']) ?></span>

                        <div class="pr-shares" style="margin-top:8px;"><?= e(number_format($shares)) ?> shares</div>
                        <?php if ($isPurchase && $amount > 0): ?>
                            <div class="pr-amt"><?= e($money($amount)) ?></div>
                        <?php endif; ?>

                        <div class="pr-flow">
                            <?php if ($isPurchase): ?>
                                <span class="sh-muted">Issue to</span>
                                <span class="pr-party">
                                    <span class="n"><?= e($pr['first_name'] . ' ' . $pr['last_name']) ?></span>
                                    <span class="s"><?= e($pr['member_no']) ?></span>
                                </span>
                            <?php else: ?>
                                <span class="pr-party">
                                    <span class="n"><?= e($pr['first_name'] . ' ' . $pr['last_name']) ?></span>
                                    <span class="s"><?= e($pr['member_no']) ?> · holds <?= e(number_format($senderHolds)) ?></span>
                                </span>
                                <span class="pr-arrow">&rarr;</span>
                                <span class="pr-party">
                                    <span class="n"><?= e($pr['cp_first_name'] . ' ' . $pr['cp_last_name']) ?></span>
                                    <span class="s"><?= e((string) $pr['cp_member_no']) ?></span>
                                </span>
                            <?php endif; ?>
                        </div>

                        <div class="pr-meta">
                            <?= e($pr['product_name']) ?>
                            · Requested by <strong><?= e((string) $pr['requested_by_name']) ?></strong>
                            · <?= e(date('d M Y, H:i', strtotime((string) $pr['created_at']))) ?>
                        </div>

                        <?php if ($pr['note'] !== null && $pr['note'] !== ''): ?>
                            <div class="pr-note"><?= e((string) $pr['note']) ?></div>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($senderShort): ?>
                    <div class="pr-warn">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        <span>The sender now holds only <strong><?= e(number_format($senderHolds)) ?></strong> share(s) — fewer than the
                        <?= e(number_format($shares)) ?> requested. Approving will be refused; reject this and raise a new request.</span>
                    </div>
                <?php endif; ?>

                <?php if ($recipientInactive): ?>
                    <div class="pr-warn">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        <span>The receiving member is <strong><?= e((string) $recipientStatus) ?></strong>, not active. Shares cannot be
                        issued or transferred to them until that changes; approving will be refused.</span>
                    </div>
                <?php endif; ?>

                <?php if (!$mayDecide): ?>
                    <div class="pr-warn">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <span>You don't have permission to decide <?= e((string) $pr['request_type']) ?> requests.</span>
                    </div>
                <?php elseif ($isOwnRequest): ?>
                    <div class="pr-warn">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        <span>You submitted this request, so you can't decide it yourself. Another manager must review it.</span>
                    </div>
                <?php else: ?>
                    <div class="pr-actions">
                        <form method="POST" action="/shares/approve" data-guard-resubmit>
                            <input type="hidden" name="_csrf_token" value="<?= e($approveToken) ?>">
                            <input type="hidden" name="uuid" value="<?= e($pr['uuid']) ?>">
                            <button type="submit" class="pr-approve" <?= $blocked ? 'disabled style="opacity:.5;cursor:not-allowed;"' : '' ?>
                                    data-loading-text="Approving…">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                                Approve
                            </button>
                        </form>

                        <form method="POST" action="/shares/reject" class="pr-reject-form" data-guard-resubmit>
                            <input type="hidden" name="_csrf_token" value="<?= e($rejectToken) ?>">
                            <input type="hidden" name="uuid" value="<?= e($pr['uuid']) ?>">
                            <input type="text" name="decision_note" maxlength="255" required
                                   placeholder="Reason for rejection (required)" autocomplete="off">
                            <button type="submit" class="pr-reject">Reject</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
