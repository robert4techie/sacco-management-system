<?php

declare(strict_types=1);

/**
 * src/api/share_member_lookup.php
 * (GET /api/share_member_lookup?member_no=X&product_id=N)
 *
 * Backs the live member lookup on the purchase and transfer forms: type a member
 * number, immediately see who it is, whether they're active, and how many shares
 * they already hold.
 *
 * This is a CONVENIENCE, never a control. Every fact it returns is re-established
 * server-side when the request is actually submitted, and again when a manager
 * approves. Someone who skips this endpoint entirely gains nothing.
 *
 * Returns 200 with {found:false} rather than 404 for an unknown member number:
 * "no such member" is a normal answer to this question, not an error, and the
 * caller shouldn't have to distinguish it from a broken endpoint.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();

// Anyone who may initiate either kind of request may use the lookup. It exposes
// nothing beyond what the shares list already shows such a user.
$roleId = (int) SessionManager::roleId();
if (!RoleChecker::hasPermission($roleId, 'shares.purchase.request')
    && !RoleChecker::hasPermission($roleId, 'shares.transfer.request')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

header('Content-Type: application/json');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');

$memberNo = trim((string) ($_GET['member_no'] ?? ''));
$productId = isset($_GET['product_id']) && ctype_digit((string) $_GET['product_id'])
    ? (int) $_GET['product_id']
    : 0;

if ($memberNo === '' || $productId === 0) {
    echo json_encode(['found' => false]);
    exit;
}

$member = Database::scoped(
    "SELECT id, uuid, member_no, first_name, last_name, status
     FROM members WHERE member_no = :no AND {tenant_scope}",
    ['no' => $memberNo]
)->fetch();

if ($member === false) {
    echo json_encode(['found' => false]);
    exit;
}

$product = Database::scoped(
    "SELECT id, share_value_minor FROM share_products
     WHERE id = :id AND status = 'active' AND {tenant_scope}",
    ['id' => $productId]
)->fetch();

if ($product === false) {
    echo json_encode(['found' => false]);
    exit;
}

$held = (int) (Database::scoped(
    'SELECT COALESCE(shares_held, 0) AS h FROM member_shares
     WHERE member_id = :m AND product_id = :p AND {tenant_scope}',
    ['m' => (int) $member['id'], 'p' => $productId]
)->fetch()['h'] ?? 0);

$shareValue = (int) $product['share_value_minor'];

echo json_encode([
    'found' => true,
    'name' => $member['first_name'] . ' ' . $member['last_name'],
    'member_no' => $member['member_no'],
    'status' => $member['status'],
    'is_active' => $member['status'] === 'active',
    'shares_held' => $held,
    'holding_value' => Money::fromMinorUnits($held * $shareValue, $currency, $decimals)->format(),
    'share_value_minor' => $shareValue,
    'share_value' => Money::fromMinorUnits($shareValue, $currency, $decimals)->format(),
]);
