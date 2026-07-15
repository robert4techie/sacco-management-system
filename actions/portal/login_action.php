<?php

declare(strict_types=1);

/**
 * POST /portal/login — authenticate a member into the self-service portal.
 * Mirrors the staff login's security posture: CSRF, generic error (no member
 * enumeration), lockout handled inside MemberAuth (checked before the hash is
 * verified). On success, establishes a MEMBER session (never a staff one).
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/functions.php';

use App\Core\Database;
use App\Core\MemberAuth;
use App\Core\TenantContext;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

const PORTAL_GENERIC_ERROR = 'Invalid member number/email or password.';

function fail_portal_login(string $message): never
{
    flash_set('portal_login_error', $message);
    flash_set('old_input', ['identifier' => $_POST['identifier'] ?? '']);
    redirect_to('/portal/login');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'portal.login');
} catch (\RuntimeException $e) {
    fail_portal_login($e->getMessage());
}

$identifier = trim((string) ($_POST['identifier'] ?? ''));
$password = (string) ($_POST['password'] ?? '');

if ($identifier === '' || $password === '') {
    fail_portal_login(PORTAL_GENERIC_ERROR);
}

$tenant = TenantContext::current();

$memberId = MemberAuth::attemptLogin($tenant->id(), $identifier, $password);
if ($memberId === null) {
    fail_portal_login(PORTAL_GENERIC_ERROR);
}

// Read the forced-change flag to route the first sign-in appropriately.
$row = Database::scoped(
    "SELECT portal_must_change_password FROM members WHERE id = :id AND {tenant_scope}",
    ['id' => $memberId]
)->fetch();
$mustChange = $row !== false && (int) $row['portal_must_change_password'] === 1;

MemberAuth::establishSession($memberId, $tenant->id(), $mustChange);

redirect_to($mustChange ? '/portal/change_password' : '/portal/dashboard');
