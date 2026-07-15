<?php

declare(strict_types=1);

/**
 * POST /assets/run_depreciation — the month-end depreciation run.
 *
 * Charges depreciation on EVERY in-use asset, up to the end of last month.
 *
 * This is how a fixed-asset register is actually operated. Depreciation is not
 * something a person remembers to click on each asset individually — that is how
 * assets get missed, and a missed asset quietly overstates the surplus and the
 * balance sheet for as long as nobody notices. It is a period-end routine, run
 * across the whole register at once.
 *
 * Only complete months are charged: a month that has not finished cannot be
 * depreciated, because you cannot charge for use that has not happened yet.
 * Each month's charge is posted on that month's last day, so it lands in the
 * period it belongs to.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\IdempotencyGuard;
use App\Core\Money;
use App\Core\OperationsService;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('assets.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'assets.run_depreciation');
} catch (\RuntimeException $e) {
    flash_set('assets_error', $e->getMessage());
    redirect_to('/assets/list');
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    flash_set('assets_error', 'Invalid request. Please reload and try again.');
    redirect_to('/assets/list');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');

// Everything owed up to the end of last month. Never the current month — it isn't
// over yet.
$upTo = date('Y-m-t', strtotime('last day of previous month'));

try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'assets.run_depreciation')) {
        Database::rollBack();
        flash_set('assets_success', 'That depreciation run has already been done.');
        redirect_to('/assets/list');
    }

    $result = OperationsService::runDepreciation(
        $tenant->id(),
        $upTo,
        (int) SessionManager::userId()
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    flash_set('assets_error', $e->getMessage());
    redirect_to('/assets/list');
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'assets.run_depreciation']);
    flash_set('assets_error', 'The depreciation run failed due to a server error.');
    redirect_to('/assets/list');
}

AuditLogger::log('assets.depreciation_run', 'asset', null, [
    'up_to' => $upTo,
    'assets_charged' => $result['assets'],
    'total_minor' => $result['total_minor'],
    'failures' => $result['failures'],
]);

if ($result['assets'] === 0 && $result['failures'] === []) {
    flash_set('assets_success', 'Nothing was due — depreciation is already up to date through ' . date('F Y', strtotime($upTo)) . '.');
    redirect_to('/assets/list');
}

$message = sprintf(
    'Charged %s across %d asset%s, up to %s.',
    Money::fromMinorUnits($result['total_minor'], $currency, $decimals)->format(),
    $result['assets'],
    $result['assets'] === 1 ? '' : 's',
    date('F Y', strtotime($upTo))
);

// A failure is reported, never swallowed. A silently skipped asset is a wrong
// balance sheet that nobody knows about.
if ($result['failures'] !== []) {
    flash_set('assets_error', $message . ' BUT ' . count($result['failures']) . ' asset(s) could not be charged: '
        . implode(', ', array_slice($result['failures'], 0, 5)) . '. Check the error log and charge them individually.');
} else {
    flash_set('assets_success', $message);
}

redirect_to('/assets/list');
