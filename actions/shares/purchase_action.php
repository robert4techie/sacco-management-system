<?php

declare(strict_types=1);

/**
 * POST /shares/purchase
 *
 * Creates a pending share-purchase request (maker). No shares are issued here —
 * a manager must approve first (see approve_action). The purchase amount is
 * computed server-side from the share price at REQUEST time and stored on the
 * pending row, so it's fixed to the price the member agreed to even if the
 * product price changes before approval.
 *
 * The idempotency key is claimed in the SAME transaction as the pending row.
 * Previously it was inserted and committed first: if the INSERT then failed, the
 * key survived, and a retry of the same request was told "already submitted"
 * when in fact nothing had been created. Claiming both together means a rollback
 * discards the key with the row, so an honest retry can re-submit, while a true
 * double-submit is still refused exactly once.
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
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();
require_permission('shares.purchase.request');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_purchase(string $message, array $errors = []): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', array_merge(['general' => $message], $errors));
    redirect_to('/shares/purchase');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'shares.purchase');
} catch (\RuntimeException $e) {
    fail_purchase($e->getMessage());
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_purchase('Invalid request. Please try again.');
}

$validator = new Validator($_POST);
$validator->required('member_no')->maxLength('member_no', 30);
$validator->required('shares_count')->numeric('shares_count');
$validator->optional('note')->maxLength('note', 255);

if ($validator->fails()) {
    fail_purchase('Please correct the errors below.', $validator->errors());
}

$data = $validator->validated();
$tenant = TenantContext::current();

$sharesCount = (int) $data['shares_count'];
if ($sharesCount <= 0) {
    fail_purchase('Number of shares must be greater than zero.', ['shares_count' => 'Enter a positive whole number.']);
}

$productId = (int) ($_POST['product_id'] ?? 0);
$product = Database::scoped(
    "SELECT id, share_value_minor, min_shares FROM share_products WHERE id = :id AND status = 'active' AND {tenant_scope}",
    ['id' => $productId]
)->fetch();

if ($product === false) {
    fail_purchase('The selected share product is not available.');
}

if ($sharesCount < (int) $product['min_shares']) {
    fail_purchase('Minimum purchase is ' . $product['min_shares'] . ' shares.', ['shares_count' => 'Below the minimum.']);
}

$member = Database::scoped(
    "SELECT id, status FROM members WHERE member_no = :member_no AND {tenant_scope}",
    ['member_no' => $data['member_no']]
)->fetch();

if ($member === false) {
    fail_purchase('No member found with that number.', ['member_no' => 'Unknown member number.']);
}

if ($member['status'] !== 'active') {
    fail_purchase('Shares can only be issued to an active member.', ['member_no' => 'Member is not active.']);
}

$amountMinor = $sharesCount * (int) $product['share_value_minor'];
$pendingUuid = Uuid::v4();
$alreadySubmitted = false;

try {
    Database::beginTransaction();

    // Claim the key inside the transaction — see the note in the docblock.
    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'shares.purchase')) {
        Database::rollBack();
        $alreadySubmitted = true;
    } else {
        Database::raw(
            'INSERT INTO pending_share_requests
                (tenant_id, uuid, request_type, product_id, member_id, shares_count, amount_minor, note, requested_by)
             VALUES (:tenant_id, :uuid, :type, :product_id, :member_id, :shares, :amount, :note, :requested_by)',
            [
                'tenant_id' => $tenant->id(),
                'uuid' => $pendingUuid,
                'type' => 'purchase',
                'product_id' => $product['id'],
                'member_id' => $member['id'],
                'shares' => $sharesCount,
                'amount' => $amountMinor,
                'note' => $data['note'] ?? null,
                'requested_by' => SessionManager::userId(),
            ]
        );

        AuditLogger::log('shares.purchase_requested', 'pending_share_request', null, [
            'member_id' => (int) $member['id'],
            'shares_count' => $sharesCount,
            'amount_minor' => $amountMinor,
            'pending_uuid' => $pendingUuid,
        ]);

        Database::commit();
    }
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'shares.purchase']);
    fail_purchase('Could not submit the purchase request. Please try again.');
}

if ($alreadySubmitted) {
    flash_set('shares_success', 'This purchase request was already submitted.');
    redirect_to('/shares/list');
}

flash_set('shares_success', 'Share purchase submitted for manager approval.');
redirect_to('/shares/list');
