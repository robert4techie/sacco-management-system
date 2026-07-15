<?php

declare(strict_types=1);

/**
 * POST /shares/approve
 *
 * A manager approves a pending share request. This is the ONLY point where
 * a purchase issues shares or a transfer moves them. Enforced server-side:
 *
 *   1. The approver holds the right permission for THIS request's type —
 *      shares.purchase.approve for a purchase, shares.transfer.approve for
 *      a transfer. A user allowed to approve one type isn't implicitly
 *      allowed to approve the other; the check is per-request, after the
 *      row is loaded and its type known.
 *   2. The approver is NOT the requester (maker != checker).
 *   3. The pending row is locked (FOR UPDATE) and flipped to 'approved'
 *      with a conditional UPDATE (still 'pending'), together with the
 *      holding/ledger writes, in one transaction — so a double-click or two
 *      managers acting at once can't apply a request twice. The
 *      transaction-depth counter lets ShareService open its own inner
 *      transaction safely inside this outer one.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\ShareService;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'shares.approve');
} catch (\RuntimeException $e) {
    flash_set('shares_error', $e->getMessage());
    redirect_to('/shares/pending');
}

$pendingUuid = $_POST['uuid'] ?? '';
if (!Uuid::isValid($pendingUuid)) {
    redirect_to('/shares/pending');
}

$tenant = TenantContext::current();
$approverId = (int) SessionManager::userId();
$roleId = (int) SessionManager::roleId();

try {
    Database::beginTransaction();

    $pending = Database::raw(
        "SELECT id, request_type, product_id, member_id, counterparty_member_id,
                shares_count, amount_minor, requested_by, status
         FROM pending_share_requests
         WHERE uuid = :uuid AND tenant_id = :tenant_id
         FOR UPDATE",
        ['uuid' => $pendingUuid, 'tenant_id' => $tenant->id()]
    )->fetch();

    if ($pending === false) {
        Database::rollBack();
        flash_set('shares_error', 'Share request not found.');
        redirect_to('/shares/pending');
    }

    if ($pending['status'] !== 'pending') {
        Database::rollBack();
        flash_set('shares_error', 'This request was already actioned.');
        redirect_to('/shares/pending');
    }

    // Per-type permission — known only now that we've loaded the row.
    $requiredPermission = $pending['request_type'] === 'purchase'
        ? 'shares.purchase.approve'
        : 'shares.transfer.approve';

    if (!RoleChecker::hasPermission($roleId, $requiredPermission)) {
        Database::rollBack();
        http_response_code(403);
        require __DIR__ . '/../../errors/403.php';
        exit;
    }

    // Maker != checker.
    if ((int) $pending['requested_by'] === $approverId) {
        Database::rollBack();
        AuditLogger::log('shares.approve_denied_self', 'pending_share_request', (int) $pending['id'], ['reason' => 'maker_equals_checker']);
        flash_set('shares_error', 'You cannot approve a request you submitted yourself. A different manager must approve.');
        redirect_to('/shares/pending');
    }

    if ($pending['request_type'] === 'purchase') {
        ShareService::confirmPurchase(
            $tenant->id(),
            (int) $pending['member_id'],
            (int) $pending['product_id'],
            (int) $pending['shares_count'],
            (int) $pending['amount_minor'],
            $approverId
        );
    } else {
        // confirmTransfer re-verifies the sender's sufficiency against a
        // locked holding and throws if they no longer hold enough — the
        // early guard at request time isn't trusted here.
        ShareService::confirmTransfer(
            $tenant->id(),
            (int) $pending['member_id'],
            (int) $pending['counterparty_member_id'],
            (int) $pending['product_id'],
            (int) $pending['shares_count'],
            $approverId
        );
    }

    $updated = Database::raw(
        "UPDATE pending_share_requests
         SET status = 'approved', decided_by = :approver, decided_at = NOW()
         WHERE id = :id AND status = 'pending' AND tenant_id = :tenant_id",
        ['approver' => $approverId, 'id' => $pending['id'], 'tenant_id' => $tenant->id()]
    );

    if ($updated->rowCount() === 0) {
        Database::rollBack();
        flash_set('shares_error', 'This request was already actioned.');
        redirect_to('/shares/pending');
    }

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    // A domain error like "not enough shares to transfer" is safe to show.
    flash_set('shares_error', $e->getMessage());
    redirect_to('/shares/pending');
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'shares.approve']);
    flash_set('shares_error', 'Approval failed due to a server error. Please try again.');
    redirect_to('/shares/pending');
}

AuditLogger::log('shares.request_approved', 'pending_share_request', (int) $pending['id'], [
    'request_type' => $pending['request_type'],
    'shares_count' => (int) $pending['shares_count'],
]);

flash_set('shares_success', ucfirst($pending['request_type']) . ' approved.');
redirect_to('/shares/pending');
