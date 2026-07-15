<?php

declare(strict_types=1);

/**
 * POST /auth/change_password
 *
 * Requires the current password (not just an active session) before
 * accepting a new one — this matters specifically because a session can
 * be long-lived (remember-me) or briefly unattended; requiring the
 * current password here means an attacker who finds an unlocked/unattended
 * session still cannot lock the real user out by changing their password
 * without knowing it.
 *
 * On success: clears must_change_password, revokes every OTHER session
 * for this user (forcing any other logged-in device to re-authenticate —
 * standard practice after a password change, in case the change was
 * prompted by a suspected compromise), and logs the user out of the
 * current session too, requiring a fresh login with the new password.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\PasswordHasher;
use App\Core\PasswordPolicy;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Validator;

require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_change_password(string $message, array $errors = []): never
{
    flash_set('change_password_error', $message);
    if ($errors !== []) {
        flash_set('errors', $errors);
    }
    redirect_to('/auth/change_password');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'change_password');
} catch (\RuntimeException $e) {
    fail_change_password($e->getMessage());
}

$validator = new Validator($_POST);
$validator->required('current_password');
$validator->required('new_password');
$validator->required('confirm_password');

if ($validator->fails()) {
    fail_change_password('Please fill in all fields.', $validator->errors());
}

$data = $validator->validated();
$tenant = TenantContext::current();
$userId = SessionManager::userId();

if ($data['new_password'] !== $data['confirm_password']) {
    fail_change_password('New password and confirmation do not match.', ['confirm_password' => 'Passwords do not match.']);
}

$stmt = Database::raw(
    'SELECT id, email, password_hash FROM users WHERE id = :id AND tenant_id = :tenant_id LIMIT 1',
    ['id' => $userId, 'tenant_id' => $tenant->id()]
);
$user = $stmt->fetch();

if ($user === false) {
    // Session pointed at a user that no longer exists in this tenant —
    // should be unreachable, but fail safely rather than trust the session.
    SessionManager::logout();
    redirect_to('/auth/login');
}

if (!PasswordHasher::verify($data['current_password'], $user['password_hash'])) {
    AuditLogger::log('auth.change_password_failed', 'user', (int) $user['id'], ['reason' => 'bad_current_password']);
    fail_change_password('Your current password is incorrect.', ['current_password' => 'Incorrect password.']);
}

if ($data['new_password'] === $data['current_password']) {
    fail_change_password('Your new password must be different from your current password.', ['new_password' => 'Choose a different password.']);
}

$policyErrors = PasswordPolicy::validate($data['new_password'], $user['email']);
if ($policyErrors !== []) {
    fail_change_password($policyErrors[0], ['new_password' => $policyErrors[0]]);
}

$newHash = PasswordHasher::hash($data['new_password']);

Database::raw(
    'UPDATE users
     SET password_hash = :hash, must_change_password = 0, password_changed_at = NOW()
     WHERE id = :id',
    ['hash' => $newHash, 'id' => $user['id']]
);

// Force every other device/session for this user to re-authenticate —
// standard defensive practice after any password change.
SessionManager::revokeAllSessionsForUser($tenant->id(), (int) $user['id']);

AuditLogger::log('auth.password_changed', 'user', (int) $user['id']);

SessionManager::logout();

flash_set('login_success', 'Your password has been updated. Please sign in again.');
redirect_to('/auth/login');
