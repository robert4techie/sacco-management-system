<?php

declare(strict_types=1);

/**
 * POST /assets/depreciate — charge one period's depreciation on an asset.
 * OperationsService computes the amount (straight-line or reducing-balance),
 * posts Dr Depreciation Expense / Cr Accumulated Depreciation, and won't
 * charge past salvage or double-charge a period. Idempotency-guarded.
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

$uuid = $_POST['uuid'] ?? '';

function back_asset(string $uuid, string $key, string $message): never
{
    flash_set($key, $message);
    redirect_to('/assets/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'assets.depreciate');
} catch (\RuntimeException $e) {
    back_asset($uuid, 'assets_error', $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/assets/list');
}

$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    back_asset($uuid, 'assets_error', 'Invalid request. Please try again.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

$asset = Database::scoped("SELECT id FROM fixed_assets WHERE uuid = :uuid AND {tenant_scope}", ['uuid' => $uuid])->fetch();
if ($asset === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

// The key is claimed INSIDE the transaction that posts the charge.
//
// It used to be claimed before it, in autocommit — so a FAILED depreciation
// committed the key anyway, and the retry was told "That depreciation was already
// charged" as a GREEN SUCCESS while nothing had been posted. The asset then sat
// undepreciated indefinitely, quietly overstating both the balance sheet and the
// surplus, and the one person who might have noticed had been told it was done.
try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'assets.depreciate')) {
        Database::rollBack();
        back_asset($uuid, 'assets_success', 'That depreciation was already charged.');
    }

    // Charge everything owed up to the end of LAST month. A month that has not
    // finished cannot be depreciated — you cannot charge for use that has not
    // happened yet.
    $upTo = date('Y-m-t', strtotime('last day of previous month'));

    $charged = OperationsService::depreciateAsset(
        $tenant->id(),
        (int) $asset['id'],
        $upTo,
        (int) SessionManager::userId()
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    back_asset($uuid, 'assets_error', $e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'assets.depreciate']);
    back_asset($uuid, 'assets_error', 'Depreciation failed due to a server error.');
}

if ($charged <= 0) {
    back_asset($uuid, 'assets_success', 'No depreciation was due — it is already up to date, or the asset is fully depreciated to its salvage value.');
}

AuditLogger::log('asset.depreciated', 'asset', (int) $asset['id'], ['amount_minor' => $charged]);
back_asset($uuid, 'assets_success', 'Charged ' . Money::fromMinorUnits($charged, $currency, $decimals)->format() . ' depreciation.');
