<?php

declare(strict_types=1);

/**
 * POST /accounting/new_journal
 *
 * Posts a manual journal entry. Parses the line rows, converts amounts to
 * minor units, drops blank lines, and hands the result to JournalService,
 * which is the authority on balance — if debits don't equal credits, or a
 * line is two-sided, it throws and nothing is written.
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
use App\Core\JournalService;
use App\Core\Money;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('accounting.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_journal(string $message): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', ['general' => $message]);
    redirect_to('/accounting/new_journal');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'accounting.new_journal');
} catch (\RuntimeException $e) {
    fail_journal($e->getMessage());
}

// A manual journal moves the books. Without an idempotency key a double-click
// posted the same adjustment twice, and a duplicated ledger entry is a genuinely
// nasty thing to unpick after the fact.
$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_journal('Invalid request. Please reload the form and try again.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

// The entry date must be a REAL date ('2026-99-99' is the right shape but not a
// date), and it must not be in the FUTURE.
//
// Backdating is allowed and normal — correcting last month is ordinary
// bookkeeping. Forward-dating is not: an entry dated next year would sit in the
// ledger affecting nothing today, then silently appear in a past-dated statement
// later, and it is a well-worn route for both honest error and dishonest
// smoothing. Every real ledger refuses it.
//
// (Once a year-end close exists, the stricter rule is that the date must fall in
// an OPEN period. This is the correct guard until then.)
$entryDate = FinancialPeriod::validDate($_POST['entry_date'] ?? null);
if ($entryDate === null) {
    fail_journal('Enter a valid entry date.');
}
if ($entryDate > date('Y-m-d')) {
    fail_journal('An entry cannot be dated in the future. Use today\'s date, or an earlier one.');
}

$memo = trim((string) ($_POST['memo'] ?? '')) ?: null;

$accountIds = $_POST['account_id'] ?? [];
$debits = $_POST['debit'] ?? [];
$credits = $_POST['credit'] ?? [];

if (!is_array($accountIds) || !is_array($debits) || !is_array($credits)) {
    fail_journal('Malformed entry.');
}

$lines = [];
foreach ($accountIds as $idx => $accountId) {
    $accountId = (int) $accountId;
    $debitRaw = trim((string) ($debits[$idx] ?? ''));
    $creditRaw = trim((string) ($credits[$idx] ?? ''));

    // Skip fully-blank rows.
    if ($accountId <= 0 && $debitRaw === '' && $creditRaw === '') {
        continue;
    }
    if ($accountId <= 0) {
        fail_journal('Every line with an amount must have an account selected.');
    }
    if ($debitRaw !== '' && $creditRaw !== '') {
        fail_journal('A line cannot have both a debit and a credit.');
    }
    if ($debitRaw === '' && $creditRaw === '') {
        fail_journal('Every line with an account must have a debit or a credit.');
    }

    try {
        $amount = Money::fromDecimalString($debitRaw !== '' ? $debitRaw : $creditRaw, $currency, $decimals);
    } catch (\InvalidArgumentException) {
        fail_journal('Enter valid amounts.');
    }
    if ($amount->minorUnits() <= 0) {
        fail_journal('Amounts must be greater than zero.');
    }

    $lines[] = $debitRaw !== ''
        ? ['account_id' => $accountId, 'debit' => $amount->minorUnits()]
        : ['account_id' => $accountId, 'credit' => $amount->minorUnits()];
}

if (count($lines) < 2) {
    fail_journal('A journal entry needs at least two lines.');
}

// The key is claimed INSIDE the same transaction as the posting, so a failed
// attempt releases it. Committing it first would mean an entry that failed to
// balance burned the key, and the corrected retry would be told "already posted"
// while no entry existed. beginTransaction is depth-counted, so JournalService
// opening its own transaction inside this one is safe.
try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'accounting.new_journal')) {
        Database::rollBack();
        flash_set('accounting_error', 'This journal entry has already been submitted.');
        redirect_to('/accounting/journal');
    }

    $journalId = JournalService::post(
        $tenant->id(),
        $entryDate,
        $memo,
        null, // manual entry: no source event
        null,
        $lines,
        (int) SessionManager::userId()
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    // Balance / unknown-account / validation errors are safe and useful to show —
    // and the key is released, so correcting and resubmitting actually works.
    fail_journal($e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'accounting.new_journal']);
    fail_journal('Failed to post the entry due to a server error.');
}

AuditLogger::log('accounting.manual_journal_posted', 'journal_entry', $journalId, [
    'line_count' => count($lines),
]);

flash_set('accounting_success', 'Journal entry posted.');
redirect_to('/accounting/journal');
