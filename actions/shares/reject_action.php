<?php

declare(strict_types=1);

/**
 * POST /shares/reject
 *
 * A manager rejects a pending share request. No holdings change (none ever
 * did — the pending row was never a confirmed movement). Same guards as
 * approval: per-type permission, maker != checker, and a conditional
 * UPDATE so a concurrent decision can't double-action. A reason is required.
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
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'shares.reject');
} catch (\RuntimeException $e) {
    flash_set('shares_error', $e->getMessage());
    redirect_to('/shares/pending');
}

$pendingUuid = $_POST['uuid'] ?? '';
if (!Uuid::isValid($pendingUuid)) {
    redirect_to('/shares/pending');
}

$validator = new Validator($_POST);
$validator->required('decision_note')->maxLength('decision_note', 255);
if ($validator->fails()) {
    flash_set('shares_error', 'A rejection reason is required.');
    redirect_to('/shares/pending');
}

$tenant = TenantContext::current();
$approverId = (int) SessionManager::userId();
$roleId = (int) SessionManager::roleId();
$decisionNote = $validator->validated()['decision_note'];

$pending = Database::scoped(
    'SELECT id, request_type, requested_by, status FROM pending_share_requests WHERE uuid = :uuid AND {tenant_scope}',
    ['uuid' => $pendingUuid]
)->fetch();

if ($pending === false) {
    flash_set('shares_error', 'Share request not found.');
    redirect_to('/shares/pending');
}

if ($pending['status'] !== 'pending') {
    flash_set('shares_error', 'This request was already actioned.');
    redirect_to('/shares/pending');
}

$requiredPermission = $pending['request_type'] === 'purchase'
    ? 'shares.purchase.approve'
    : 'shares.transfer.approve';

if (!RoleChecker::hasPermission($roleId, $requiredPermission)) {
    http_response_code(403);
    require __DIR__ . '/../../errors/403.php';
    exit;
}

if ((int) $pending['requested_by'] === $approverId) {
    AuditLogger::log('shares.reject_denied_self', 'pending_share_request', (int) $pending['id'], ['reason' => 'maker_equals_checker']);
    flash_set('shares_error', 'You cannot reject a request you submitted yourself. A different manager must review.');
    redirect_to('/shares/pending');
}

$stmt = Database::scoped(
    "UPDATE pending_share_requests
     SET status = 'rejected', decided_by = :approver, decided_at = NOW(), decision_note = :note
     WHERE uuid = :uuid AND status = 'pending' AND {tenant_scope}",
    ['approver' => $approverId, 'note' => $decisionNote, 'uuid' => $pendingUuid]
);

if ($stmt->rowCount() === 0) {
    flash_set('shares_error', 'This request was already actioned.');
    redirect_to('/shares/pending');
}

AuditLogger::log('shares.request_rejected', 'pending_share_request', (int) $pending['id'], [
    'request_type' => $pending['request_type'],
    'reason' => $decisionNote,
]);

flash_set('shares_success', ucfirst($pending['request_type']) . ' request rejected.');
redirect_to('/shares/pending');
