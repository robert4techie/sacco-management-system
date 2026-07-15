<?php

declare(strict_types=1);

/**
 * POST /shares/transfer
 *
 * Creates a pending share-transfer request (maker). No holdings change here — a
 * manager approves first. The sender's current holding is checked as an early
 * guard, but the authoritative sufficiency check happens at approval time
 * against a row-locked holding (ShareService::confirmTransfer), since holdings
 * can change between request and approval.
 *
 * Two fixes worth knowing about:
 *
 * 1. Self-transfer is now rejected by comparing the RESOLVED MEMBER IDS, not the
 *    two typed member numbers. Member lookup is case-insensitive in MySQL, so
 *    "kpas-000001" and "KPAS-000001" are the same member but are not the same
 *    string — the old check passed them through and created a pending transfer
 *    that could never be approved (confirmTransfer rightly refuses it), quietly
 *    clogging the manager's queue.
 *
 * 2. The idempotency key is claimed in the SAME transaction as the pending row,
 *    so a failed INSERT rolls the key back instead of burning it and falsely
 *    reporting "already submitted" on retry.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\IdempotencyGuard;
use App\Core\SessionManager;
use App\Core\ShareService;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();
require_permission('shares.transfer.request');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_transfer(string $message, array $errors = []): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', array_merge(['general' => $message], $errors));
    redirect_to('/shares/transfer');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'shares.transfer');
} catch (\RuntimeException $e) {
    fail_transfer($e->getMessage());
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_transfer('Invalid request. Please try again.');
}

$validator = new Validator($_POST);
$validator->required('from_member_no')->maxLength('from_member_no', 30);
$validator->required('to_member_no')->maxLength('to_member_no', 30);
$validator->required('shares_count')->numeric('shares_count');
$validator->optional('note')->maxLength('note', 255);

if ($validator->fails()) {
    fail_transfer('Please correct the errors below.', $validator->errors());
}

$data = $validator->validated();
$tenant = TenantContext::current();

$sharesCount = (int) $data['shares_count'];
if ($sharesCount <= 0) {
    fail_transfer('Number of shares must be greater than zero.', ['shares_count' => 'Enter a positive whole number.']);
}

$productId = (int) ($_POST['product_id'] ?? 0);
$product = Database::scoped(
    "SELECT id FROM share_products WHERE id = :id AND status = 'active' AND {tenant_scope}",
    ['id' => $productId]
)->fetch();

if ($product === false) {
    fail_transfer('The selected share product is not available.');
}

$fromMember = Database::scoped(
    "SELECT id, status FROM members WHERE member_no = :no AND {tenant_scope}",
    ['no' => $data['from_member_no']]
)->fetch();
$toMember = Database::scoped(
    "SELECT id, status FROM members WHERE member_no = :no AND {tenant_scope}",
    ['no' => $data['to_member_no']]
)->fetch();

if ($fromMember === false) {
    fail_transfer('No member found with the "from" number.', ['from_member_no' => 'Unknown member number.']);
}
if ($toMember === false) {
    fail_transfer('No member found with the "to" number.', ['to_member_no' => 'Unknown member number.']);
}
if ($toMember['status'] !== 'active') {
    fail_transfer('The recipient must be an active member.', ['to_member_no' => 'Member is not active.']);
}

// Self-transfer guard, on the RESOLVED IDS rather than the typed strings.
// Comparing the member numbers as text misses the case where two different
// spellings ("kpas-000001" / "KPAS-000001") resolve to the same member.
if ((int) $fromMember['id'] === (int) $toMember['id']) {
    fail_transfer('Sender and recipient must be different members.', ['to_member_no' => 'Choose a different member.']);
}

// Early sufficiency guard (authoritative check is at approval time).
$held = ShareService::sharesHeld($tenant->id(), (int) $fromMember['id'], (int) $product['id']);
if ($held < $sharesCount) {
    fail_transfer("The sending member only holds {$held} share(s).", ['shares_count' => 'Not enough shares to transfer.']);
}

$pendingUuid = Uuid::v4();
$alreadySubmitted = false;

try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'shares.transfer')) {
        Database::rollBack();
        $alreadySubmitted = true;
    } else {
        Database::raw(
            'INSERT INTO pending_share_requests
                (tenant_id, uuid, request_type, product_id, member_id, counterparty_member_id, shares_count, amount_minor, note, requested_by)
             VALUES (:tenant_id, :uuid, :type, :product_id, :from_member, :to_member, :shares, 0, :note, :requested_by)',
            [
                'tenant_id' => $tenant->id(),
                'uuid' => $pendingUuid,
                'type' => 'transfer',
                'product_id' => $product['id'],
                'from_member' => $fromMember['id'],
                'to_member' => $toMember['id'],
                'shares' => $sharesCount,
                'note' => $data['note'] ?? null,
                'requested_by' => SessionManager::userId(),
            ]
        );

        AuditLogger::log('shares.transfer_requested', 'pending_share_request', null, [
            'from_member_id' => (int) $fromMember['id'],
            'to_member_id' => (int) $toMember['id'],
            'shares_count' => $sharesCount,
            'pending_uuid' => $pendingUuid,
        ]);

        Database::commit();
    }
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'shares.transfer']);
    fail_transfer('Could not submit the transfer request. Please try again.');
}

if ($alreadySubmitted) {
    flash_set('shares_success', 'This transfer request was already submitted.');
    redirect_to('/shares/list');
}

flash_set('shares_success', 'Share transfer submitted for manager approval.');
redirect_to('/shares/list');
