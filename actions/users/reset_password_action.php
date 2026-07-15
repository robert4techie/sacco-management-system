<?php

declare(strict_types=1);

/**
 * POST /users/reset_password
 *
 * Admin-initiated password reset: generates a new temporary password (shown
 * once), stores only its Argon2id hash, and sets must_change_password so the
 * user is forced to choose a new one at next sign-in. Any failed-login
 * lockout is cleared so a fresh start really is fresh. An admin cannot reset
 * their OWN password here — they change it through their account settings.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\PasswordHasher;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('users.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = $_POST['uuid'] ?? '';

function back_after_reset(string $uuid, string $key, string $message): never
{
    flash_set($key, $message);
    redirect_to('/users/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'users.reset_password');
} catch (\RuntimeException $e) {
    back_after_reset($uuid, 'users_error', $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/users/list');
}

$tenant = TenantContext::current();

$user = Database::scoped(
    "SELECT id FROM users WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($user === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

// Self-protection: use account settings to change your own password.
if ((int) $user['id'] === (int) SessionManager::userId()) {
    back_after_reset($uuid, 'users_error', 'To change your own password, use your account settings.');
}

$tempPassword = rtrim(strtr(base64_encode(random_bytes(9)), '+/', 'AB'), '=') . '9!';

// RESETTING THE PASSWORD NOW ENDS EVERY LIVE SESSION FOR THIS USER.
//
// It used to change the hash and nothing else. So if the account had been compromised
// — which is the main reason anyone resets a password — the ATTACKER WAS ALREADY
// INSIDE, and their session carried on working exactly as before. The reset protected
// nothing at all.
//
// sessions_invalidated_at is the kill switch: require_login() re-validates against it
// on every request, so anyone holding a session for this account is thrown out on
// their very next click, and can only get back in with the new password.
Database::scoped(
    "UPDATE users
        SET password_hash = :hash, must_change_password = 1,
            failed_login_count = 0, locked_until = NULL, password_changed_at = NULL,
            sessions_invalidated_at = NOW()
      WHERE uuid = :uuid AND {tenant_scope}",
    ['hash' => PasswordHasher::hash($tempPassword), 'uuid' => $uuid]
);

// And revoke any "remember me" tokens, or the attacker's browser would log itself
// straight back in.
SessionManager::revokeAllSessionsForUser($tenant->id(), (int) $user['id']);

AuditLogger::log('user.password_reset', 'user', (int) $user['id']);

flash_set('users_reset_credentials', ['password' => $tempPassword]);
back_after_reset($uuid, 'users_success', 'Password reset. Share the new temporary password shown above.');
