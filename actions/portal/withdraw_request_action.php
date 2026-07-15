<?php

declare(strict_types=1);

/**
 * POST /portal/withdraw_request — a member requests a withdrawal from one of
 * their OWN savings accounts. Always creates a pending_withdrawal for staff
 * approval; money never moves here. The account is re-verified to belong to
 * the session member (a tampered account_id can't reach another member's
 * account), and the amount must be within the current balance.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\TenantContext;
use App\Core\Uuid;

require_member_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_portal_wd(string $message): never
{
    $scalars = array_filter($_POST, 'is_scalar');
    unset($scalars['_csrf_token']);
    flash_set('old_input', $scalars);
    flash_set('portal_wd_error', $message);
    redirect_to('/portal/withdraw_request');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'portal.withdraw_request');
} catch (\RuntimeException $e) {
    fail_portal_wd($e->getMessage());
}

$tenant = TenantContext::current();
$member = load_current_member();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

$accountId = (int) ($_POST['account_id'] ?? 0);
$note = trim((string) ($_POST['note'] ?? ''));
if ($accountId <= 0) {
    fail_portal_wd('Please choose an account.');
}
if (mb_strlen($note) > 255) {
    fail_portal_wd('Note is too long.');
}

try {
    $amount = Money::fromDecimalString((string) ($_POST['amount'] ?? ''), $currency, $decimals);
} catch (\Throwable $e) {
    fail_portal_wd('Enter a valid amount.');
}
if ($amount->minorUnits() <= 0) {
    fail_portal_wd('Enter an amount greater than zero.');
}

// The account MUST belong to the signed-in member (scoped by member_id).
$account = Database::scoped(
    "SELECT id, account_no, balance_minor, status FROM savings_accounts
     WHERE id = :id AND member_id = :mid AND {tenant_scope}",
    ['id' => $accountId, 'mid' => (int) $member['id']]
)->fetch();
if ($account === false) {
    fail_portal_wd('That account was not found.');
}
if ($account['status'] !== 'active') {
    fail_portal_wd('That account is not active.');
}
if ($amount->minorUnits() > (int) $account['balance_minor']) {
    fail_portal_wd('The amount exceeds your available balance of '
        . Money::fromMinorUnits((int) $account['balance_minor'], $currency, $decimals)->format() . '.');
}

// One open request per account at a time keeps the queue clean.
$existing = Database::scoped(
    "SELECT id FROM pending_withdrawals WHERE account_id = :aid AND status = 'pending' AND {tenant_scope} LIMIT 1",
    ['aid' => $accountId]
)->fetch();
if ($existing !== false) {
    fail_portal_wd('You already have a pending withdrawal request on this account.');
}

$uuid = Uuid::v4();
try {
    Database::raw(
        "INSERT INTO pending_withdrawals
            (tenant_id, account_id, uuid, amount_minor, reason_code, note, requested_by, requested_by_member_id, status)
         VALUES (:tid, :aid, :uuid, :amount, 'over_threshold', :note, NULL, :mid, 'pending')",
        [
            'tid' => $tenant->id(),
            'aid' => $accountId,
            'uuid' => $uuid,
            'amount' => $amount->minorUnits(),
            'note' => $note !== '' ? $note : null,
            'mid' => (int) $member['id'],
        ]
    );
} catch (\Throwable $e) {
    \App\Core\Logger::exception($e, ['context' => 'portal.withdraw_request']);
    fail_portal_wd('We could not submit your request due to a server error. Please try again.');
}

\App\Core\AuditLogger::log('savings.withdrawal_requested_via_portal', 'pending_withdrawal', null, [
    'account_no' => $account['account_no'],
    'amount_minor' => $amount->minorUnits(),
    'member_id' => (int) $member['id'],
]);

flash_set('portal_flash', 'Your withdrawal request for '
    . $amount->format() . ' has been submitted for approval.');
redirect_to('/portal/savings');
