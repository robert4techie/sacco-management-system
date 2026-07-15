<?php

declare(strict_types=1);

/**
 * src/loans/schedule_pdf.php (GET /loans/schedule_pdf?uuid={loan_uuid})
 * Staff download of a loan's repayment schedule PDF. Requires loans.view.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('loans.view');

$uuid = $_GET['uuid'] ?? '';
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    exit('Not found.');
}

$tenant = TenantContext::current();
$row = Database::scoped(
    "SELECT id FROM loans WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($row === false) {
    http_response_code(404);
    exit('Loan not found.');
}

$scheduleLoanId = (int) $row['id'];
require __DIR__ . '/../../includes/pdf/loan_schedule.php';
