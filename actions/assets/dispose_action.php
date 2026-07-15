<?php

declare(strict_types=1);

/**
 * POST /assets/dispose — sell or scrap an asset and take it off the balance sheet.
 *
 * There was previously no way to do this at all, so the SACCO went on reporting
 * that it owned things it had long since sold or thrown away.
 *
 * OperationsService::disposeAsset does the four-sided entry: it brings depreciation
 * up to the disposal date, removes the asset's cost and its accumulated
 * depreciation, brings in the proceeds, and books the difference as a gain or a
 * loss.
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
require_permission('assets.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = (string) ($_POST['uuid'] ?? '');

function fail_dispose(string $uuid, string $message): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', ['general' => $message]);
    redirect_to('/assets/dispose?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'assets.dispose');
} catch (\RuntimeException $e) {
    fail_dispose($uuid, $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/assets/list');
}

$idempotencyKey = (string) ($_POST['idempotency_key'] ?? '');
if (!Uuid::isValid($idempotencyKey)) {
    fail_dispose($uuid, 'Invalid request. Please reload the form and try again.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');

$asset = Database::scoped(
    "SELECT id, name, status FROM fixed_assets WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();

if ($asset === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}
if ($asset['status'] !== 'in_use') {
    flash_set('assets_error', 'That asset has already been disposed of.');
    redirect_to('/assets/view?uuid=' . urlencode($uuid));
}

$disposalType = (string) ($_POST['disposal_type'] ?? '');
if (!in_array($disposalType, ['sold', 'scrapped'], true)) {
    fail_dispose($uuid, 'Say whether the asset was sold or scrapped.');
}

$disposedOn = FinancialPeriod::validDate($_POST['disposed_on'] ?? null);
if ($disposedOn === null) {
    fail_dispose($uuid, 'Enter a valid disposal date.');
}
if ($disposedOn > date('Y-m-d')) {
    fail_dispose($uuid, 'An asset cannot be disposed of in the future.');
}

$proceedsInto = (string) ($_POST['proceeds_into'] ?? 'cash');
if (!in_array($proceedsInto, ['cash', 'bank'], true)) {
    fail_dispose($uuid, 'Choose where the money was received.');
}

// A scrapped asset raises nothing. If money changed hands it was a sale, and calling
// it something else hides real income.
$proceedsMinor = 0;
if ($disposalType === 'sold') {
    try {
        $proceeds = Money::fromDecimalString((string) ($_POST['proceeds'] ?? '0') ?: '0', $currency, $decimals);
    } catch (\InvalidArgumentException) {
        fail_dispose($uuid, 'Enter a valid amount for the sale proceeds.');
    }
    $proceedsMinor = $proceeds->minorUnits();
    if ($proceedsMinor < 0) {
        fail_dispose($uuid, 'Proceeds cannot be negative.');
    }
}

$reason = trim((string) ($_POST['reason'] ?? '')) ?: null;
if ($reason !== null) {
    $reason = mb_substr($reason, 0, 255);
}

try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'assets.dispose')) {
        Database::rollBack();
        flash_set('assets_error', 'That disposal has already been recorded.');
        redirect_to('/assets/view?uuid=' . urlencode($uuid));
    }

    $result = OperationsService::disposeAsset(
        $tenant->id(),
        (int) $asset['id'],
        $disposalType,
        $disposedOn,
        $proceedsMinor,
        $proceedsInto,
        $reason,
        (int) SessionManager::userId()
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    fail_dispose($uuid, $e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'assets.dispose']);
    fail_dispose($uuid, 'The disposal failed due to a server error.');
}

AuditLogger::log('asset.disposed', 'asset', (int) $asset['id'], [
    'type' => $disposalType,
    'proceeds_minor' => $proceedsMinor,
    'gain_loss_minor' => $result['gain_loss_minor'],
    'nbv_minor' => $result['nbv_minor'],
]);

$gl = $result['gain_loss_minor'];
$outcome = $gl > 0
    ? 'a gain of ' . Money::fromMinorUnits($gl, $currency, $decimals)->format()
    : ($gl < 0
        ? 'a loss of ' . Money::fromMinorUnits(-$gl, $currency, $decimals)->format()
        : 'no gain or loss');

flash_set('assets_success', sprintf(
    '%s disposed of. Its book value was %s, so the disposal produced %s.',
    $asset['name'],
    Money::fromMinorUnits($result['nbv_minor'], $currency, $decimals)->format(),
    $outcome
));
redirect_to('/assets/view?uuid=' . urlencode($uuid));
