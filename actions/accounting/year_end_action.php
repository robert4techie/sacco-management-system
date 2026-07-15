<?php

declare(strict_types=1);

/**
 * POST /accounting/year_end — close a financial year.
 *
 * Empties the income and expense accounts into Retained Earnings, then makes the
 * mandatory statutory-reserve transfer. Everything posts on 31 December of the year
 * being closed.
 *
 * This is IRREVERSIBLE and it LOCKS the year: nothing can be posted into it
 * afterwards. That is the entire point — a year whose figures can still change is a
 * year that was never really closed.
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
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\YearEndService;

require_login();
require_permission('accounting.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_close(string $message): never
{
    flash_set('accounting_error', $message);
    redirect_to('/accounting/year_end');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'accounting.year_end');
} catch (\RuntimeException $e) {
    fail_close($e->getMessage());
}

$idempotencyKey = (string) ($_POST['idempotency_key'] ?? '');
if (!Uuid::isValid($idempotencyKey)) {
    fail_close('Invalid request. Please reload the page and try again.');
}

$year = filter_var($_POST['financial_year'] ?? '', FILTER_VALIDATE_INT);
if ($year === false || $year < 2000 || $year > 2100) {
    fail_close('Choose a valid financial year.');
}

// Closing a year is irreversible, so it is typed out in full rather than clicked.
if (trim((string) ($_POST['confirm'] ?? '')) !== (string) $year) {
    fail_close('Type the year you are closing to confirm. This cannot be undone.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');

try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'accounting.year_end')) {
        Database::rollBack();
        flash_set('accounting_error', 'That year has already been closed.');
        redirect_to('/accounting/year_end');
    }

    $result = YearEndService::close($tenant->id(), (int) $year, (int) SessionManager::userId());

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    fail_close($e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'accounting.year_end', 'year' => $year]);
    fail_close('The year-end close failed due to a server error. Nothing was posted.');
}

AuditLogger::log('accounting.year_closed', 'financial_year_close', $result['close_id'], [
    'year' => $year,
    'net_surplus_minor' => $result['net_surplus_minor'],
    'statutory_reserve_minor' => $result['statutory_reserve_minor'],
    'retained_minor' => $result['retained_minor'],
]);

$net = $result['net_surplus_minor'];
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

if ($net >= 0) {
    flash_set('accounting_success', sprintf(
        '%d closed. Surplus of %s: %s transferred to the statutory reserve, %s to retained earnings. '
        . 'The year is now locked — nothing further can be posted into it.',
        $year,
        $money($net),
        $money($result['statutory_reserve_minor']),
        $money($result['retained_minor'])
    ));
} else {
    flash_set('accounting_success', sprintf(
        '%d closed with a DEFICIT of %s, which has reduced retained earnings. No statutory reserve was '
        . 'taken — you cannot reserve a share of a loss. The year is now locked.',
        $year,
        $money(-$net)
    ));
}

redirect_to('/accounting/year_end');
