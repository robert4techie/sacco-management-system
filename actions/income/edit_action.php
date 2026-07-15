<?php

declare(strict_types=1);

/**
 * POST /income/edit — correct a previously recorded income entry.
 *
 * This is an "edit" only from the user's point of view. Underneath, NOTHING IS
 * EDITED: the original ledger entry is REVERSED with an equal and opposite entry,
 * and the corrected figures are posted as a new entry. The accounts end up exactly
 * where an edit would have put them, but the mistake and its correction both remain
 * on the record.
 *
 * That is not pedantry. If a posted journal entry could be quietly changed, last
 * month's balance sheet would change with it, an auditor could never trust a figure,
 * and there would be no evidence that anyone had ever altered the books. In a SACCO
 * the money belongs to the members; a change to it that leaves no trace is exactly
 * what a control is supposed to prevent.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\FinancialPeriod;
use App\Core\IdempotencyGuard;
use App\Core\Money;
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

$uuid = (string) ($_POST['uuid'] ?? '');

function fail_edit(string $uuid, string $message): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', ['general' => $message]);
    redirect_to('/income/edit?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'income.edit');
} catch (\RuntimeException $e) {
    fail_edit($uuid, $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/income/list');
}

$idempotencyKey = (string) ($_POST['idempotency_key'] ?? '');
if (!Uuid::isValid($idempotencyKey)) {
    fail_edit($uuid, 'Invalid request. Please reload the form and try again.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');

$original = Database::scoped(
    'SELECT id, status FROM income_records WHERE uuid = :uuid AND {tenant_scope}',
    ['uuid' => $uuid]
)->fetch();

if ($original === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

// Only a live entry can be corrected. Correcting an entry that was already
// reversed would post a second cancellation and corrupt the very accounts the
// correction claims to be fixing.
if ($original['status'] !== 'posted') {
    flash_set('income_error', 'That entry has already been ' . $original['status'] . '. It cannot be changed again.');
    redirect_to('/income/list');
}

$category = (string) ($_POST['category'] ?? '');
if (!in_array($category, ['membership_fee', 'loan_processing_fee', 'fine', 'other'], true)) {
    fail_edit($uuid, 'Choose a valid income category.');
}

$receivedInto = (string) ($_POST['received_into'] ?? '');
if (!in_array($receivedInto, ['cash', 'bank'], true)) {
    fail_edit($uuid, 'Choose a valid destination.');
}

$receivedOn = FinancialPeriod::validDate($_POST['received_on'] ?? null);
if ($receivedOn === null) {
    fail_edit($uuid, 'Enter a valid date.');
}
if ($receivedOn > date('Y-m-d')) {
    fail_edit($uuid, 'Income cannot be dated in the future — the SACCO has not received it yet.');
}

$reason = trim((string) ($_POST['reason'] ?? ''));
if ($reason === '') {
    fail_edit($uuid, 'Give a reason for the correction. A change to the books with no explanation is not a correction.');
}
$reason = mb_substr($reason, 0, 255);

$description = trim((string) ($_POST['description'] ?? '')) ?: null;

try {
    $amount = Money::fromDecimalString((string) ($_POST['amount'] ?? ''), $currency, $decimals);
} catch (\InvalidArgumentException) {
    fail_edit($uuid, 'Enter a valid amount.');
}
if ($amount->minorUnits() <= 0) {
    fail_edit($uuid, 'Amount must be greater than zero.');
}

try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'income.edit')) {
        Database::rollBack();
        flash_set('income_error', 'This correction has already been made.');
        redirect_to('/income/list');
    }

    $result = OperationsService::correctIncome(
        $tenant->id(),
        (int) $original['id'],
        $category,
        OperationsService::incomeAccountCodeFor($category),
        $amount->minorUnits(),
        $receivedInto,
        $receivedOn,
        $description,
        $reason,
        (int) SessionManager::userId()
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    fail_edit($uuid, $e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'income.edit']);
    fail_edit($uuid, 'Failed to correct the entry due to a server error.');
}

AuditLogger::log('income.corrected', 'income', (int) $original['id'], [
    'reason' => $reason,
    'replacement_income_id' => $result['income_id'],
    'reversal_journal_entry_id' => $result['reversal_journal_entry_id'],
]);

flash_set('income_success', 'Corrected. The original entry was reversed in the ledger and the new figures posted — both remain on the record.');
redirect_to('/income/list');
