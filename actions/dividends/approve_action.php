<?php

declare(strict_types=1);

/**
 * POST /dividends/approve
 *
 * Approves a declared dividend (checker step; DividendService enforces that
 * the approver differs from the declarer and that the state is still
 * 'declared', and posts the Dr Retained Earnings / Cr Dividends Payable
 * journal within the same transaction).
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
require_permission('dividends.approve');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = $_POST['uuid'] ?? '';

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'dividends.approve');
} catch (\RuntimeException $e) {
    flash_set('dividends_error', $e->getMessage());
    redirect_to('/dividends/view?uuid=' . urlencode($uuid));
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/dividends/list');
}

$tenant = TenantContext::current();
$run = Database::scoped("SELECT id FROM dividend_runs WHERE uuid = :uuid AND {tenant_scope}", ['uuid' => $uuid])->fetch();
if ($run === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

// Approval posts Dr Retained Earnings / Cr Dividends Payable — it recognises a real
// liability. The key is claimed INSIDE that transaction, so a failed approval releases
// it and a retry works, while a double-click cannot appropriate the surplus twice.
$idempotencyKey = (string) ($_POST['idempotency_key'] ?? '');
if (!Uuid::isValid($idempotencyKey)) {
    flash_set('dividends_error', 'Invalid request. Please reload and try again.');
    redirect_to('/dividends/view?uuid=' . urlencode($uuid));
}

try {
    Database::beginTransaction();

    if (!IdempotencyGuard::begin($tenant->id(), $idempotencyKey, 'dividends.approve')) {
        Database::rollBack();
        flash_set('dividends_error', 'That dividend has already been approved.');
        redirect_to('/dividends/view?uuid=' . urlencode($uuid));
    }

    DividendService::approve($tenant->id(), (int) $run['id'], (int) SessionManager::userId());

    Database::commit();
} catch (\RuntimeException $e) {
    Database::rollBack();
    flash_set('dividends_error', $e->getMessage());
    redirect_to('/dividends/view?uuid=' . urlencode($uuid));
} catch (\Throwable $e) {
    Database::rollBack();
    \App\Core\Logger::exception($e, ['context' => 'dividends.approve']);
    flash_set('dividends_error', 'Approval failed due to a server error.');
    redirect_to('/dividends/view?uuid=' . urlencode($uuid));
}

AuditLogger::log('dividend.approved', 'dividend_run', (int) $run['id']);
flash_set('dividends_success', 'Dividend approved. It can now be distributed.');
redirect_to('/dividends/view?uuid=' . urlencode($uuid));
