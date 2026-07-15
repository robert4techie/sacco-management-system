<?php

declare(strict_types=1);

/**
 * POST /dividends/distribute
 *
 * Distributes an approved dividend. DividendService::distribute moves each
 * member's amount to the chosen destination (savings credit, or capitalized
 * shares with sub-share remainder to savings) and settles the Dividends
 * Payable liability in the ledger, all in one transaction. An idempotency
 * key stops a double-submit distributing twice.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\DividendService;
use App\Core\FinancialPeriod;
use App\Core\IdempotencyGuard;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('dividends.distribute');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = $_POST['uuid'] ?? '';

function fail_distribute(string $uuid, string $message): never
{
    flash_set('dividends_error', $message);
    redirect_to('/dividends/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'dividends.distribute');
} catch (\RuntimeException $e) {
    fail_distribute($uuid, $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/dividends/list');
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_distribute($uuid, 'Invalid request. Please try again.');
}

$tenant = TenantContext::current();
$run = Database::scoped(
    "SELECT id, status FROM dividend_runs WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($run === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

// ---- THE REGISTRAR'S WRITTEN CONSENT ------------------------------------------
// Uganda requires a SACCO to obtain the Registrar's PRIOR WRITTEN CONSENT before it
// distributes a dividend, and the AGM must have resolved on it. Recording the
// reference is how the SACCO evidences that later — to the Registrar, to an auditor,
// and to its own members.
//
// Note what this is NOT: it is not an override. Consent authorises a distribution out
// of a surplus that genuinely exists; it cannot conjure one. A dividend exceeding
// retained earnings is refused at declaration and stays refused, consent or no
// consent.
$consentRef = trim((string) ($_POST['registrar_consent_ref'] ?? ''));
if ($consentRef === '') {
    fail_distribute($uuid, 'Record the Registrar\'s written consent reference before distributing. '
        . 'Uganda requires the Registrar\'s prior written consent for any dividend.');
}
$consentRef = mb_substr($consentRef, 0, 120);

$consentDate = FinancialPeriod::validDate($_POST['registrar_consent_date'] ?? null);
if ($consentDate === null) {
    fail_distribute($uuid, 'Enter a valid date for the Registrar\'s consent.');
}
if ($consentDate > date('Y-m-d')) {
    fail_distribute($uuid, 'The Registrar\'s consent cannot be dated in the future.');
}

$agmDate = FinancialPeriod::validDate($_POST['agm_resolution_date'] ?? null);
if ($agmDate === null) {
    fail_distribute($uuid, 'Enter a valid date for the AGM resolution.');
}
if ($agmDate > date('Y-m-d')) {
    fail_distribute($uuid, 'The AGM resolution cannot be dated in the future.');
}

// The key is claimed INSIDE the money transaction. It used to be claimed before it,
// in autocommit — so a FAILED distribution burned the key anyway, and the retry was
// told "This dividend was already distributed" as a GREEN SUCCESS while not one
// member had been paid.
try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'dividends.distribute')) {
        Database::rollBack();
        flash_set('dividends_error', 'This dividend has already been distributed.');
        redirect_to('/dividends/view?uuid=' . urlencode($uuid));
    }

    Database::raw(
        'UPDATE dividend_runs
            SET registrar_consent_ref = :ref, registrar_consent_date = :cdate, agm_resolution_date = :adate
          WHERE id = :id AND tenant_id = :tid',
        [
            'ref' => $consentRef,
            'cdate' => $consentDate,
            'adate' => $agmDate,
            'id' => (int) $run['id'],
            'tid' => $tenant->id(),
        ]
    );

    DividendService::distribute($tenant->id(), (int) $run['id'], (int) SessionManager::userId());

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    fail_distribute($uuid, $e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'dividends.distribute']);
    fail_distribute($uuid, 'Distribution failed due to a server error. Nothing was paid out.');
}

AuditLogger::log('dividend.distributed', 'dividend_run', (int) $run['id'], [
    'registrar_consent_ref' => $consentRef,
    'registrar_consent_date' => $consentDate,
    'agm_resolution_date' => $agmDate,
]);
flash_set('dividends_success', 'Dividend distributed to members and posted to the ledger.');
redirect_to('/dividends/view?uuid=' . urlencode($uuid));
