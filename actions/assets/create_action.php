<?php

declare(strict_types=1);

/**
 * POST /assets/create — acquire a fixed asset and post its cost to the ledger
 * (Dr Fixed Assets, Cr Cash/Bank) via OperationsService, atomically.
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

function fail_asset(string $message): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', ['general' => $message]);
    redirect_to('/assets/create');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'assets.create');
} catch (\RuntimeException $e) {
    fail_asset($e->getMessage());
}

// Acquiring an asset posts Dr Fixed Assets / Cr Cash. Without a key, a double-click
// bought the same desk twice: two assets on the register, and cash credited twice
// for money that left the building once.
$idempotencyKey = $_POST['idempotency_key'] ?? '';
if (!Uuid::isValid($idempotencyKey)) {
    fail_asset('Invalid request. Please reload the form and try again.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');

$name = trim((string) ($_POST['name'] ?? ''));
$category = trim((string) ($_POST['category'] ?? ''));
$paidFrom = $_POST['paid_from'] ?? '';
$method = $_POST['depreciation_method'] ?? '';
$purchaseDate = $_POST['purchase_date'] ?? '';

if ($name === '' || mb_strlen($name) > 150) {
    fail_asset('Enter a valid asset name.');
}
if ($category === '' || mb_strlen($category) > 100) {
    fail_asset('Enter a valid category.');
}
if (!in_array($paidFrom, ['cash', 'bank'], true)) {
    fail_asset('Choose a valid funding source.');
}
if (!in_array($method, ['straight_line', 'reducing_balance'], true)) {
    fail_asset('Choose a valid depreciation method.');
}
// A real date (strtotime accepts 2026-02-31 and rolls it forward), and never in
// the future — you have not bought a thing you have not bought, and the ledger
// refuses future-dated entries anyway.
$purchaseDate = FinancialPeriod::validDate($purchaseDate);
if ($purchaseDate === null) {
    fail_asset('Enter a valid purchase date.');
}
if ($purchaseDate > date('Y-m-d')) {
    fail_asset('An asset cannot be purchased in the future.');
}

$usefulLife = filter_var($_POST['useful_life_years'] ?? '', FILTER_VALIDATE_INT);
if ($usefulLife === false || $usefulLife < 1 || $usefulLife > 100) {
    fail_asset('Useful life must be a whole number of years (1–100).');
}

try {
    $cost = Money::fromDecimalString((string) ($_POST['amount'] ?? ''), $currency, $decimals);
    $salvage = Money::fromDecimalString((string) ($_POST['salvage_value'] ?? '0') ?: '0', $currency, $decimals);
} catch (\InvalidArgumentException) {
    fail_asset('Enter valid amounts.');
}
if ($cost->minorUnits() <= 0) {
    fail_asset('Purchase cost must be greater than zero.');
}
if ($salvage->minorUnits() < 0 || $salvage->minorUnits() >= $cost->minorUnits()) {
    fail_asset('Salvage value must be between zero and the purchase cost.');
}

$branchId = null;
if (($_POST['branch_id'] ?? '') !== '') {
    $bid = filter_var($_POST['branch_id'], FILTER_VALIDATE_INT);
    if ($bid !== false && $bid > 0) {
        $branch = Database::scoped("SELECT id FROM branches WHERE id = :id AND {tenant_scope}", ['id' => $bid])->fetch();
        if ($branch !== false) {
            $branchId = $bid;
        }
    }
}

// You cannot buy an asset with money the SACCO is not holding. Crediting Cash for
// more than Cash contains drives it negative — a till holding minus 200,000
// shillings, which is not a thing that can exist. In a SACCO that till is largely
// members' savings.
$fundingCode = $paidFrom === 'bank' ? '1020' : '1010';
try {
    $available = JournalService::accountBalanceByCode($tenant->id(), $fundingCode);
} catch (\RuntimeException) {
    $available = 0;
}
if ($available < $cost->minorUnits()) {
    fail_asset(sprintf(
        'Not enough money in %s. It holds %s and this asset costs %s.',
        $paidFrom === 'bank' ? 'the bank account' : 'cash on hand',
        Money::fromMinorUnits($available, $currency, $decimals)->format(),
        $cost->format()
    ));
}

// The key is claimed INSIDE the transaction that moves the money, so a failed
// attempt releases it and a corrected retry works, while a true double-submit is
// refused. beginTransaction is depth-counted, so the service opening its own
// transaction inside this one is safe.
try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'assets.create')) {
        Database::rollBack();
        flash_set('assets_error', 'This asset has already been recorded.');
        redirect_to('/assets/list');
    }

    $result = OperationsService::acquireAsset(
        $tenant->id(),
        $name,
        $category,
        $cost->minorUnits(),
        $paidFrom,
        $purchaseDate,
        $method,
        $usefulLife,
        $salvage->minorUnits(),
        $branchId,
        (int) SessionManager::userId()
    );

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    fail_asset($e->getMessage());
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'assets.create']);
    fail_asset('Failed to record the asset due to a server error.');
}

AuditLogger::log('asset.acquired', 'asset', $result['asset_id'], [
    'name' => $name, 'cost_minor' => $cost->minorUnits(),
]);

flash_set('assets_success', 'Asset acquired and posted to the ledger.');
redirect_to('/assets/view?uuid=' . urlencode($result['uuid']));
