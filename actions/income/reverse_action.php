<?php

declare(strict_types=1);

/**
 * POST /income/reverse — reverse an income entry that should never have been
 * recorded at all (as opposed to correcting one that was recorded wrongly).
 *
 * The record is NOT deleted. Deleting it would remove the evidence that money was
 * once claimed to have been received — which is precisely the thing an auditor,
 * or a member querying their receipt, would need to see. Instead an equal and
 * opposite ledger entry cancels it out, and the entry stays on the books marked
 * reversed, with a reason and the name of whoever did it.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\IdempotencyGuard;
use App\Core\OperationsService;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('income.record');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'income.reverse');
} catch (\RuntimeException $e) {
    flash_set('income_error', $e->getMessage());
    redirect_to('/income/list');
}

$uuid = (string) ($_POST['uuid'] ?? '');
if (!Uuid::isValid($uuid)) {
    redirect_to('/income/list');
}

$idempotencyKey = (string) ($_POST['idempotency_key'] ?? '');
if (!Uuid::isValid($idempotencyKey)) {
    flash_set('income_error', 'Invalid request. Please reload and try again.');
    redirect_to('/income/list');
}

$reason = trim((string) ($_POST['reason'] ?? ''));
if ($reason === '') {
    flash_set('income_error', 'Give a reason for reversing this entry.');
    redirect_to('/income/list');
}
$reason = mb_substr($reason, 0, 255);

$tenant = TenantContext::current();

$record = Database::scoped(
    'SELECT id, status FROM income_records WHERE uuid = :uuid AND {tenant_scope}',
    ['uuid' => $uuid]
)->fetch();

if ($record === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}
if ($record['status'] !== 'posted') {
    flash_set('income_error', 'That entry has already been ' . $record['status'] . '.');
    redirect_to('/income/list');
}

try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'income.reverse')) {
        Database::rollBack();
        flash_set('income_error', 'This entry has already been reversed.');
        redirect_to('/income/list');
    }

    $reversalId = OperationsService::reverseIncome(
        $tenant->id(),
        (int) $record['id'],
        $reason,
        (int) SessionManager::userId()
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    flash_set('income_error', $e->getMessage());
    redirect_to('/income/list');
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'income.reverse']);
    flash_set('income_error', 'Failed to reverse the entry due to a server error.');
    redirect_to('/income/list');
}

AuditLogger::log('income.reversed', 'income', (int) $record['id'], [
    'reason' => $reason,
    'reversal_journal_entry_id' => $reversalId,
]);

flash_set('income_success', 'Reversed. An equal and opposite entry cancels it in the ledger; the record stays on the books marked reversed.');
redirect_to('/income/list');
