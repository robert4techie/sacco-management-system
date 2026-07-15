<?php

declare(strict_types=1);

/**
 * src/portal/statement.php (GET /portal/statement)
 *
 * Downloads the signed-in member's own savings statement as a PDF. Uses the
 * portal session's member id — never anything from the request — so a member
 * can only ever download their own statement.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\MemberAuth;

require_member_login();

$statementMemberId = MemberAuth::memberId();
$statementIsPortal = true;

require __DIR__ . '/../../includes/pdf/statement.php';
