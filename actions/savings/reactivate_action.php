<?php

declare(strict_types=1);

/**
 * POST /savings/reactivate
 *
 * A manager reactivates a DORMANT savings account, returning it to 'active' so
 * deposits and withdrawals can be recorded again.
 *
 * This exists because dormancy is a hard block (SavingsService refuses member-
 * facing movements on a dormant account). Without a way back, a dormant account
 * would be frozen forever — the block only makes sense paired with a deliberate,
 * audited, permissioned way to lift it.
 *
 * Requires savings.reactivate. Note the role model grants this via the
 * "savings.*" wildcard that managers/admins already hold, while a cashier — who
 * has only the specific savings.deposit / savings.withdraw.request grants —
 * does not. That's the intent: the person taking cash over the counter should
 * not also be the person who un-freezes the account.
 *
 * Only 'dormant' can be reactivated. A CLOSED account is deliberately NOT
 * reachable here: closure is an end state with its own process, and quietly
 * reopening one through a "reactivate" button would bypass it.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('savings.reactivate');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$accountUuid = $_POST['account_uuid'] ?? '';

function fail_reactivate(string $accountUuid, string $message): never
{
    flash_set('savings_error', $message);
    redirect_to('/savings/view?uuid=' . urlencode($accountUuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'savings.reactivate');
} catch (\RuntimeException $e) {
    fail_reactivate($accountUuid, $e->getMessage());
}

if (!Uuid::isValid($accountUuid)) {
    redirect_to('/savings/accounts');
}

$tenant = TenantContext::current();

$account = Database::scoped(
    'SELECT id, status, account_no FROM savings_accounts WHERE uuid = :uuid AND {tenant_scope}',
    ['uuid' => $accountUuid]
)->fetch();

if ($account === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

if ($account['status'] === 'closed') {
    fail_reactivate($accountUuid, 'A closed account cannot be reactivated.');
}

if ($account['status'] === 'active') {
    fail_reactivate($accountUuid, 'This account is already active.');
}

// Conditional UPDATE: if two managers click at once, the second matches zero
// rows rather than re-running the reactivation and writing a second audit entry.
$stmt = Database::scoped(
    "UPDATE savings_accounts
     SET status = 'active'
     WHERE uuid = :uuid AND status = 'dormant' AND {tenant_scope}",
    ['uuid' => $accountUuid]
);

if ($stmt->rowCount() === 0) {
    fail_reactivate($accountUuid, 'This account was already actioned by someone else.');
}

AuditLogger::log('savings.account_reactivated', 'savings_account', (int) $account['id'], [
    'account_no' => $account['account_no'],
    'reactivated_by' => (int) SessionManager::userId(),
]);

flash_set('savings_success', 'Account reactivated. Deposits and withdrawals can be recorded again.');
redirect_to('/savings/view?uuid=' . urlencode($accountUuid));
