<?php

declare(strict_types=1);

/**
 * POST /dividends/declare
 *
 * Declares a dividend. Parses the two rates (percent → basis points),
 * validates, and hands off to DividendService::declare, which snapshots each
 * member's entitlement and enforces the available-surplus ceiling.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\DividendService;
use App\Core\IdempotencyGuard;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('dividends.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_declare(string $message): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', ['general' => $message]);
    redirect_to('/dividends/declare');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'dividends.declare');
} catch (\RuntimeException $e) {
    fail_declare($e->getMessage());
}

// Declaring snapshots every member's entitlement. Without a key, a double-submit
// created TWO declarations of the same dividend for the same year — and if both were
// approved, the SACCO would have appropriated the same surplus twice.
$idempotencyKey = (string) ($_POST['idempotency_key'] ?? '');
if (!Uuid::isValid($idempotencyKey)) {
    fail_declare('Invalid request. Please reload the form and try again.');
}

$year = filter_var($_POST['financial_year'] ?? '', FILTER_VALIDATE_INT);
if ($year === false || $year < 2000 || $year > 2100) {
    fail_declare('Enter a valid financial year.');
}

// Percent strings → basis points. Accept blank as zero.
function pct_to_bps(string $raw): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        return 0;
    }
    if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $raw)) {
        return null;
    }
    return (int) round((float) $raw * 100);
}

$shareBps = pct_to_bps((string) ($_POST['share_rate'] ?? ''));
$savingsBps = pct_to_bps((string) ($_POST['savings_rate'] ?? ''));
if ($shareBps === null || $savingsBps === null) {
    fail_declare('Rates must be percentages like 12 or 7.5.');
}
if ($shareBps === 0 && $savingsBps === 0) {
    fail_declare('Set at least one rate above zero.');
}

$destination = $_POST['destination'] ?? '';
if (!in_array($destination, ['savings', 'shares'], true)) {
    fail_declare('Choose a valid destination.');
}

$tenant = TenantContext::current();

try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'dividends.declare')) {
        Database::rollBack();
        flash_set('dividends_error', 'That dividend has already been declared.');
        redirect_to('/dividends/list');
    }

    $runId = DividendService::declare(
        $tenant->id(),
        (int) $year,
        (int) $shareBps,
        (int) $savingsBps,
        $destination,
        (int) SessionManager::userId()
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    fail_declare($e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'dividends.declare']);
    fail_declare('Failed to declare the dividend due to a server error.');
}

AuditLogger::log('dividend.declared', 'dividend_run', $runId, [
    'financial_year' => $year,
    'share_rate_bps' => $shareBps,
    'savings_rate_bps' => $savingsBps,
    'destination' => $destination,
]);

$uuid = Database::scoped("SELECT uuid FROM dividend_runs WHERE id = :id AND {tenant_scope}", ['id' => $runId])->fetch()['uuid'];
flash_set('dividends_success', 'Dividend declared and sent for approval.');
redirect_to('/dividends/view?uuid=' . urlencode($uuid));
