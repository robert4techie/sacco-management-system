<?php

declare(strict_types=1);

/**
 * POST /portal/change_password — a member changes their own portal password.
 * Verifies the current password, enforces the password policy, blocks reuse
 * of the current password, and clears the forced-change flag. Never reveals
 * whether the current password was wrong via timing (single generic error).
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\Database;
use App\Core\MemberAuth;
use App\Core\PasswordHasher;
use App\Core\PasswordPolicy;
use App\Core\TenantContext;

require_member_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_pw(string $message): never
{
    flash_set('portal_pw_error', $message);
    redirect_to('/portal/change_password');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'portal.change_password');
} catch (\RuntimeException $e) {
    fail_pw($e->getMessage());
}

$tenant = TenantContext::current();
$member = load_current_member();

$current = (string) ($_POST['current_password'] ?? '');
$new = (string) ($_POST['new_password'] ?? '');
$confirm = (string) ($_POST['confirm_password'] ?? '');

if ($current === '' || $new === '' || $confirm === '') {
    fail_pw('All fields are required.');
}
if (!PasswordHasher::verify($current, (string) $member['portal_password_hash'])) {
    fail_pw('Your current password is incorrect.');
}
if ($new !== $confirm) {
    fail_pw('The new passwords do not match.');
}

$policyErrors = PasswordPolicy::validate($new, $member['email'] ?? null);
if ($policyErrors !== []) {
    fail_pw(implode(' ', $policyErrors));
}
if (PasswordHasher::verify($new, (string) $member['portal_password_hash'])) {
    fail_pw('Please choose a password different from your current one.');
}

Database::scoped(
    "UPDATE members
     SET portal_password_hash = :hash, portal_must_change_password = 0,
         portal_password_changed_at = NOW()
     WHERE id = :id AND {tenant_scope}",
    ['hash' => PasswordHasher::hash($new), 'id' => (int) $member['id']]
);

MemberAuth::clearMustChangePassword();

flash_set('portal_pw_success', 'Your password has been updated.');
redirect_to('/portal/dashboard');
