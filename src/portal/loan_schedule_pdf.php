<?php

declare(strict_types=1);

/**
 * src/portal/loan_schedule_pdf.php (GET /portal/loan_schedule_pdf?uuid={loan_uuid})
 * A member downloads the schedule for one of THEIR OWN loans. The loan is
 * re-verified to belong to the signed-in member, so a tampered uuid can't
 * reach another member's loan.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\Database;
use App\Core\MemberAuth;
use App\Core\TenantContext;
use App\Core\Uuid;

require_member_login();

$uuid = $_GET['uuid'] ?? '';
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    exit('Not found.');
}

$tenant = TenantContext::current();
$row = Database::scoped(
    "SELECT id FROM loans WHERE uuid = :uuid AND member_id = :mid AND {tenant_scope}",
    ['uuid' => $uuid, 'mid' => MemberAuth::memberId()]
)->fetch();
if ($row === false) {
    http_response_code(404);
    exit('Loan not found.');
}

$scheduleLoanId = (int) $row['id'];
require __DIR__ . '/../../includes/pdf/loan_schedule.php';
