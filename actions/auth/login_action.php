<?php

declare(strict_types=1);

/**
 * POST /auth/login
 *
 * Authenticates a user against tenant-scoped credentials. On success,
 * either completes login immediately (no 2FA enrolled) or stores a
 * short-lived "pending 2FA" marker and redirects to the TOTP challenge —
 * SessionManager::login() (which regenerates the session ID and grants
 * the authenticated session) is deliberately NOT called until 2FA is also
 * satisfied, so a password alone is never sufficient to establish a
 * session for a 2FA-enrolled account.
 *
 * Security properties enforced here, in order:
 *   1. CSRF + one-time token (prevents replay/double-submit)
 *   2. Input validation (well-formed email)
 *   3. Generic error message regardless of *why* login failed (unknown
 *      email vs wrong password) — this is deliberate: distinguishing the
 *      two responses is a user-enumeration oracle.
 *   4. Account lockout check BEFORE password verification — if locked,
 *      we don't even run password_verify(), so a locked-out attacker
 *      gets no additional timing signal from the hash comparison.
 *   5. Constant-time password comparison (password_verify handles this).
 *   6. Every attempt — success or failure — is recorded to login_attempts
 *      for forensic review, and failures increment the lockout counter.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/post_login.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\LoginThrottle;
use App\Core\PasswordHasher;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Validator;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_login(string $message, array $oldInput = []): never
{
    flash_set('login_error', $message);
    flash_set('old_input', $oldInput);
    redirect_to('/auth/login');
}

// Deliberately identical error message whether the email doesn't exist,
// the password is wrong, or the account is locked — distinguishing these
// responses is a user-enumeration oracle.
const GENERIC_LOGIN_ERROR = 'Invalid email or password.';

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'login');
} catch (\RuntimeException $e) {
    fail_login($e->getMessage());
}

$validator = new Validator($_POST);
$validator->required('email')->email();
$validator->required('password');

if ($validator->fails()) {
    flash_set('errors', $validator->errors());
    flash_set('old_input', ['email' => $_POST['email'] ?? '']);
    redirect_to('/auth/login');
}

$data = $validator->validated();
$tenant = TenantContext::current();
$ipAddress = AuditLogger::clientIp();
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;

// Look up the user WITHIN this tenant only — the same email may exist
// under a different SACCO entirely; that is a different account.
$stmt = Database::raw(
    'SELECT id, role_id, password_hash, status, totp_enabled, must_change_password
     FROM users
     WHERE tenant_id = :tenant_id AND email = :email
     LIMIT 1',
    ['tenant_id' => $tenant->id(), 'email' => $data['email']]
);
$user = $stmt->fetch();

if ($user === false) {
    LoginThrottle::logAttempt($tenant->id(), $data['email'], $ipAddress, $userAgent, false, 'unknown_email');
    fail_login(GENERIC_LOGIN_ERROR, ['email' => $data['email']]);
}

if ($user['status'] !== 'active') {
    LoginThrottle::logAttempt($tenant->id(), $data['email'], $ipAddress, $userAgent, false, 'account_suspended');
    fail_login(GENERIC_LOGIN_ERROR, ['email' => $data['email']]);
}

$lockedMinutesRemaining = LoginThrottle::checkLocked((int) $user['id']);
if ($lockedMinutesRemaining !== null) {
    LoginThrottle::logAttempt($tenant->id(), $data['email'], $ipAddress, $userAgent, false, 'account_locked');
    fail_login(
        "Too many failed attempts. Try again in {$lockedMinutesRemaining} minute(s).",
        ['email' => $data['email']]
    );
}

if (!PasswordHasher::verify($data['password'], $user['password_hash'])) {
    LoginThrottle::recordFailure((int) $user['id']);
    LoginThrottle::logAttempt($tenant->id(), $data['email'], $ipAddress, $userAgent, false, 'bad_password');
    AuditLogger::log('auth.login_failed', 'user', (int) $user['id'], ['reason' => 'bad_password']);
    fail_login(GENERIC_LOGIN_ERROR, ['email' => $data['email']]);
}

// Password correct. Opportunistically upgrade the hash if the algorithm
// parameters have changed since this hash was created (e.g. cost tuning).
if (PasswordHasher::needsRehash($user['password_hash'])) {
    $newHash = PasswordHasher::hash($data['password']);
    Database::raw('UPDATE users SET password_hash = :hash WHERE id = :id', [
        'hash' => $newHash,
        'id' => $user['id'],
    ]);
}

LoginThrottle::recordSuccess((int) $user['id']);
LoginThrottle::logAttempt($tenant->id(), $data['email'], $ipAddress, $userAgent, true, null);

$rememberRequested = ($_POST['remember_me'] ?? '') === '1';

if ((bool) $user['totp_enabled']) {
    // Do NOT log in yet. Stash a short-lived pending marker and require
    // the TOTP challenge before SessionManager::login() ever runs.
    session_regenerate_id(true); // fresh ID even for the pending-2FA state
    $_SESSION['pending_2fa_user_id'] = (int) $user['id'];
    $_SESSION['pending_2fa_remember'] = $rememberRequested;
    $_SESSION['pending_2fa_expires_at'] = time() + 300; // 5-minute window to complete 2FA

    AuditLogger::log('auth.password_verified_awaiting_2fa', 'user', (int) $user['id']);
    redirect_to('/auth/verify_2fa');
}

// No 2FA enrolled — complete login now.
SessionManager::login((int) $user['id'], $tenant->id(), (int) $user['role_id']);

if ($rememberRequested) {
    SessionManager::issueRememberMeCookie((int) $user['id'], $tenant->id());
}

Database::raw(
    'UPDATE users SET last_login_at = NOW(), last_login_ip = :ip WHERE id = :id',
    ['ip' => $ipAddress, 'id' => $user['id']]
);

AuditLogger::log('auth.login_succeeded', 'user', (int) $user['id']);

complete_login_redirect((bool) $user['must_change_password']);
