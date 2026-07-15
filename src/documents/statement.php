<?php

declare(strict_types=1);

/**
 * src/documents/statement.php (GET /documents/statement?member={uuid})
 *
 * Staff download of a member's savings statement PDF. Requires members.view.
 * Resolves the member by uuid, then hands off to the shared statement builder.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('members.view');

$uuid = $_GET['member'] ?? '';
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    exit('Not found.');
}

$tenant = TenantContext::current();
$row = Database::scoped(
    "SELECT id FROM members WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($row === false) {
    http_response_code(404);
    exit('Member not found.');
}

$statementMemberId = (int) $row['id'];
$statementIsPortal = false;

require __DIR__ . '/../../includes/pdf/statement.php';
