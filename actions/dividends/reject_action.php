<?php

declare(strict_types=1);

/**
 * POST /dividends/reject
 *
 * Rejects a declared dividend with a required reason. Guards mirror
 * approval: the rejecter must differ from the declarer, and the state must
 * still be 'declared'. No ledger posting — a rejected declaration never
 * recognized a liability.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();
require_permission('dividends.approve');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = $_POST['uuid'] ?? '';

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'dividends.reject');
} catch (\RuntimeException $e) {
    flash_set('dividends_error', $e->getMessage());
    redirect_to('/dividends/view?uuid=' . urlencode($uuid));
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/dividends/list');
}

$validator = new Validator($_POST);
$validator->required('reason')->maxLength('reason', 255);
if ($validator->fails()) {
    flash_set('dividends_error', 'A rejection reason is required.');
    redirect_to('/dividends/view?uuid=' . urlencode($uuid));
}
$reason = $validator->validated()['reason'];

$tenant = TenantContext::current();
$userId = (int) SessionManager::userId();

$run = Database::scoped(
    "SELECT id, status, created_by FROM dividend_runs WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($run === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}
if ($run['status'] !== 'declared') {
    flash_set('dividends_error', 'This dividend is not awaiting approval.');
    redirect_to('/dividends/view?uuid=' . urlencode($uuid));
}
if ((int) $run['created_by'] === $userId) {
    AuditLogger::log('dividend.reject_denied_self', 'dividend_run', (int) $run['id'], ['reason' => 'maker_equals_checker']);
    flash_set('dividends_error', 'You cannot reject a dividend you declared.');
    redirect_to('/dividends/view?uuid=' . urlencode($uuid));
}

$stmt = Database::scoped(
    "UPDATE dividend_runs SET status = 'rejected', rejected_by = :by, rejected_at = NOW(), rejection_reason = :reason
     WHERE uuid = :uuid AND status = 'declared' AND {tenant_scope}",
    ['by' => $userId, 'reason' => $reason, 'uuid' => $uuid]
);
if ($stmt->rowCount() === 0) {
    flash_set('dividends_error', 'This dividend was already actioned.');
    redirect_to('/dividends/view?uuid=' . urlencode($uuid));
}

AuditLogger::log('dividend.rejected', 'dividend_run', (int) $run['id'], ['reason' => $reason]);
flash_set('dividends_success', 'Dividend declaration rejected.');
redirect_to('/dividends/view?uuid=' . urlencode($uuid));
