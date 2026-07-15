<?php

declare(strict_types=1);

/**
 * POST /auth/reset_password
 *
 * Completes a password reset started by forgot_password_action.php.
 * The token is looked up by its hash (never stored or compared in
 * plaintext), must be unused and unexpired, and is atomically marked
 * used inside the same transaction that updates the password — two
 * concurrent submissions of the same reset link (e.g. the user clicked
 * it twice, or an attacker raced a legitimate request) must not both
 * succeed.
 *
 * On success: password updated, token consumed, account unlocked (a
 * successful reset is strong proof of identity via the emailed link, so
 * any prior lockout is cleared), every existing session revoked, and the
 * user is sent to log in fresh.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\PasswordHasher;
use App\Core\PasswordPolicy;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Validator;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_reset_password(string $token, string $message, array $errors = []): never
{
    flash_set('reset_password_error', $message);
    if ($errors !== []) {
        flash_set('errors', $errors);
    }
    redirect_to('/auth/reset_password?token=' . urlencode($token));
}

$token = $_POST['token'] ?? '';

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'reset_password');
} catch (\RuntimeException $e) {
    fail_reset_password($token, $e->getMessage());
}

if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
    redirect_to('/auth/forgot_password');
}

$validator = new Validator($_POST);
$validator->required('new_password');
$validator->required('confirm_password');

if ($validator->fails()) {
    fail_reset_password($token, 'Please fill in both password fields.', $validator->errors());
}

$data = $validator->validated();
$tenant = TenantContext::current();

if ($data['new_password'] !== $data['confirm_password']) {
    fail_reset_password($token, 'Passwords do not match.', ['confirm_password' => 'Passwords do not match.']);
}

$tokenHash = hash('sha256', $token);

Database::beginTransaction();
try {
    // Row-lock the token so a second concurrent submission of the same
    // link can't also pass the "not yet used" check before this one
    // commits (Race Condition mitigation, same pattern as LoginThrottle).
    $resetRow = Database::raw(
        'SELECT id, user_id FROM password_resets
         WHERE tenant_id = :tenant_id AND token_hash = :hash
           AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()
         FOR UPDATE',
        ['tenant_id' => $tenant->id(), 'hash' => $tokenHash]
    )->fetch();

    if ($resetRow === false) {
        Database::rollBack();
        // No flash needed — the view independently re-checks token
        // validity and will show "invalid or expired" on its own.
        redirect_to('/auth/reset_password?token=' . urlencode($token));
    }

    $user = Database::raw(
        'SELECT id, email FROM users WHERE id = :id AND tenant_id = :tenant_id LIMIT 1',
        ['id' => $resetRow['user_id'], 'tenant_id' => $tenant->id()]
    )->fetch();

    if ($user === false) {
        Database::rollBack();
        redirect_to('/auth/forgot_password');
    }

    $policyErrors = PasswordPolicy::validate($data['new_password'], $user['email']);
    if ($policyErrors !== []) {
        Database::rollBack();
        fail_reset_password($token, $policyErrors[0], ['new_password' => $policyErrors[0]]);
    }

    $newHash = PasswordHasher::hash($data['new_password']);

    Database::raw(
        'UPDATE users
         SET password_hash = :hash, must_change_password = 0, password_changed_at = NOW(),
             failed_login_count = 0, locked_until = NULL
         WHERE id = :id',
        ['hash' => $newHash, 'id' => $user['id']]
    );

    Database::raw(
        'UPDATE password_resets SET used_at = NOW() WHERE id = :id',
        ['id' => $resetRow['id']]
    );

    Database::commit();
} catch (\Throwable $e) {
    Database::rollBack();
    throw $e;
}

SessionManager::revokeAllSessionsForUser($tenant->id(), (int) $user['id']);
AuditLogger::log('auth.password_reset_completed', 'user', (int) $user['id']);

flash_set('login_success', 'Your password has been reset. Please sign in with your new password.');
redirect_to('/auth/login');
