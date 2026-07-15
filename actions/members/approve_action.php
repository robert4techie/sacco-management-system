<?php

declare(strict_types=1);

/**
 * POST /members/approve
 *
 * The "checker" half of maker-checker. Activates a pending member, but
 * enforces — in the database write itself, not just in the UI — that:
 *
 *   1. The approver holds members.approve.
 *   2. The approver is NOT the same user who registered the member. This
 *      is the whole point of maker-checker (segregation of duties): one
 *      person creating AND approving defeats the control entirely, so it
 *      is checked here server-side where it can't be bypassed by crafting
 *      a request the hidden buttons wouldn't normally allow.
 *   3. The member is still pending_approval — the UPDATE is conditional
 *      on the current status, so two managers approving simultaneously
 *      can't both "win"; the second one's UPDATE matches zero rows.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\SavingsService;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('members.approve');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$memberUuid = $_POST['uuid'] ?? '';

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'members.approve');
} catch (\RuntimeException $e) {
    flash_set('members_error', $e->getMessage());
    redirect_to('/members/view?uuid=' . urlencode($memberUuid));
}

if (!Uuid::isValid($memberUuid)) {
    redirect_to('/members/list');
}

$tenant = TenantContext::current();
$approverId = SessionManager::userId();

$member = Database::scoped(
    'SELECT id, created_by, status FROM members WHERE uuid = :uuid AND {tenant_scope}',
    ['uuid' => $memberUuid]
)->fetch();

if ($member === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

if ($member['status'] !== 'pending_approval') {
    flash_set('members_error', 'This member is not awaiting approval.');
    redirect_to('/members/view?uuid=' . urlencode($memberUuid));
}

// Maker-checker: the approver must be a different person than the maker.
if ((int) $member['created_by'] === (int) $approverId) {
    AuditLogger::log('member.approve_denied_self', 'member', (int) $member['id'], ['reason' => 'maker_equals_checker']);
    flash_set('members_error', 'You cannot approve a member you registered yourself. A different manager must approve.');
    redirect_to('/members/view?uuid=' . urlencode($memberUuid));
}

// Approval and savings-account auto-creation happen together in one
// transaction: a member is only "active" if their default savings account
// was also successfully opened, so the two can never diverge (an active
// member with no account, or an orphaned account for a still-pending
// member). The conditional UPDATE (status still pending_approval) also
// serializes concurrent approvals — the second one matches zero rows.
try {
    Database::beginTransaction();

    $stmt = Database::scoped(
        "UPDATE members
         SET status = 'active', approved_by = :approver, approved_at = NOW()
         WHERE uuid = :uuid AND status = 'pending_approval' AND {tenant_scope}",
        ['approver' => $approverId, 'uuid' => $memberUuid]
    );

    if ($stmt->rowCount() === 0) {
        // Someone else approved/rejected between our read and write.
        Database::rollBack();
        flash_set('members_error', 'This member was already actioned by someone else.');
        redirect_to('/members/view?uuid=' . urlencode($memberUuid));
    }

    // Auto-open the member's default savings account. Guarded so re-running
    // (e.g. a retried request) doesn't create a second account.
    $defaultProduct = Database::scoped(
        "SELECT id FROM savings_products WHERE is_default = 1 AND status = 'active' AND {tenant_scope} LIMIT 1"
    )->fetch();

    if ($defaultProduct !== false) {
        $alreadyHasAccount = Database::scoped(
            'SELECT id FROM savings_accounts WHERE member_id = :member_id AND product_id = :product_id AND {tenant_scope} LIMIT 1',
            ['member_id' => $member['id'], 'product_id' => $defaultProduct['id']]
        )->fetch();

        if ($alreadyHasAccount === false) {
            $account = SavingsService::openAccount(
                $tenant->id(),
                $tenant->slug(),
                (int) $member['id'],
                (int) $defaultProduct['id']
            );
            AuditLogger::log('savings.account_opened', 'savings_account', $account['account_id'], [
                'member_id' => (int) $member['id'],
                'account_no' => $account['account_no'],
                'via' => 'member_approval',
            ]);
        }
    }

    Database::commit();
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'members.approve']);
    flash_set('members_error', 'Approval failed due to a server error. Please try again.');
    redirect_to('/members/view?uuid=' . urlencode($memberUuid));
}

AuditLogger::log('member.approved', 'member', (int) $member['id']);

flash_set('members_success', 'Member approved and activated, and a savings account was opened.');
redirect_to('/members/view?uuid=' . urlencode($memberUuid));
