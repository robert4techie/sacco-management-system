<?php

declare(strict_types=1);

/**
 * POST /members/reject
 *
 * The rejection counterpart to approve_action.php — same guards (permission,
 * maker != checker, still-pending conditional UPDATE), plus a required
 * reason that's recorded on the member and in the audit trail so the
 * decision is explainable later.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';   // <-- add this
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();
require_permission('members.approve');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$memberUuid = $_POST['uuid'] ?? '';

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'members.reject');
} catch (\RuntimeException $e) {
    flash_set('members_error', $e->getMessage());
    redirect_to('/members/view?uuid=' . urlencode($memberUuid));
}

if (!Uuid::isValid($memberUuid)) {
    redirect_to('/members/list');
}

$validator = new Validator($_POST);
$validator->required('reason')->maxLength('reason', 255);
if ($validator->fails()) {
    flash_set('members_error', 'A rejection reason is required.');
    redirect_to('/members/view?uuid=' . urlencode($memberUuid));
}

$tenant = TenantContext::current();
$approverId = SessionManager::userId();
$reason = $validator->validated()['reason'];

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

if ((int) $member['created_by'] === (int) $approverId) {
    AuditLogger::log('member.reject_denied_self', 'member', (int) $member['id'], ['reason' => 'maker_equals_checker']);
    flash_set('members_error', 'You cannot reject a member you registered yourself. A different manager must review.');
    redirect_to('/members/view?uuid=' . urlencode($memberUuid));
}

$stmt = Database::scoped(
    "UPDATE members
     SET status = 'rejected', rejected_by = :approver, rejected_at = NOW(), rejection_reason = :reason
     WHERE uuid = :uuid AND status = 'pending_approval' AND {tenant_scope}",
    ['approver' => $approverId, 'reason' => $reason, 'uuid' => $memberUuid]
);

if ($stmt->rowCount() === 0) {
    flash_set('members_error', 'This member was already actioned by someone else.');
    redirect_to('/members/view?uuid=' . urlencode($memberUuid));
}

AuditLogger::log('member.rejected', 'member', (int) $member['id'], ['reason' => $reason]);

flash_set('members_success', 'Member registration rejected.');
redirect_to('/members/view?uuid=' . urlencode($memberUuid));
