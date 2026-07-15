<?php

declare(strict_types=1);

/**
 * POST /auth/verify_2fa
 *
 * Completes login for a 2FA-enrolled account. Requires a valid pending
 * marker from login_action.php (password already verified) plus a
 * correct TOTP code. SessionManager::login() — the call that actually
 * regenerates the session and grants an authenticated session — happens
 * ONLY here, after both factors are satisfied.
 *
 * Failed TOTP attempts count against the SAME account lockout as failed
 * passwords (LoginThrottle), so an attacker who somehow obtained a valid
 * password still can't brute-force the 6-digit code indefinitely.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/post_login.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Encryptor;
use App\Core\LoginThrottle;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\TotpService;
use App\Core\Validator;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_2fa(string $message): never
{
    flash_set('totp_error', $message);
    flash_set('errors', ['totp_code' => $message]);
    redirect_to('/auth/verify_2fa');
}

$pendingUserId = $_SESSION['pending_2fa_user_id'] ?? null;
$expiresAt = $_SESSION['pending_2fa_expires_at'] ?? 0;
$rememberRequested = (bool) ($_SESSION['pending_2fa_remember'] ?? false);

if ($pendingUserId === null || time() > $expiresAt) {
    unset($_SESSION['pending_2fa_user_id'], $_SESSION['pending_2fa_expires_at'], $_SESSION['pending_2fa_remember']);
    redirect_to('/auth/login');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'verify_2fa');
} catch (\RuntimeException $e) {
    fail_2fa($e->getMessage());
}

$validator = new Validator($_POST);
$validator->required('totp_code');
if ($validator->fails()) {
    fail_2fa('Enter the 6-digit code from your authenticator app.');
}

$tenant = TenantContext::current();
$ipAddress = AuditLogger::clientIp();
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;

$stmt = Database::raw(
    'SELECT id, tenant_id, role_id, email, totp_secret_enc, totp_enabled, must_change_password
     FROM users
     WHERE id = :id AND tenant_id = :tenant_id
     LIMIT 1',
    ['id' => $pendingUserId, 'tenant_id' => $tenant->id()]
);
$user = $stmt->fetch();

if ($user === false || !(bool) $user['totp_enabled'] || $user['totp_secret_enc'] === null) {
    // Should be unreachable in normal operation — the pending marker is
    // only ever set for a totp_enabled account. Treat as a hard failure
    // rather than silently falling back to a weaker path.
    unset($_SESSION['pending_2fa_user_id'], $_SESSION['pending_2fa_expires_at'], $_SESSION['pending_2fa_remember']);
    AuditLogger::log('auth.2fa_state_invalid', 'user', (int) $pendingUserId);
    redirect_to('/auth/login');
}

$lockedMinutesRemaining = LoginThrottle::checkLocked((int) $user['id']);
if ($lockedMinutesRemaining !== null) {
    LoginThrottle::logAttempt($tenant->id(), $user['email'], $ipAddress, $userAgent, false, 'account_locked');
    fail_2fa("Too many failed attempts. Try again in {$lockedMinutesRemaining} minute(s).");
}

$secret = Encryptor::decrypt($user['totp_secret_enc']);
$submittedCode = (string) ($validator->validated()['totp_code'] ?? '');

if (!TotpService::verify($secret, $submittedCode)) {
    LoginThrottle::recordFailure((int) $user['id']);
    LoginThrottle::logAttempt($tenant->id(), $user['email'], $ipAddress, $userAgent, false, 'bad_totp');
    AuditLogger::log('auth.2fa_failed', 'user', (int) $user['id']);
    fail_2fa('Incorrect code. Please try again.');
}

// Both factors satisfied — clear the pending state and establish the
// real authenticated session.
unset($_SESSION['pending_2fa_user_id'], $_SESSION['pending_2fa_expires_at'], $_SESSION['pending_2fa_remember']);

LoginThrottle::recordSuccess((int) $user['id']);
LoginThrottle::logAttempt($tenant->id(), $user['email'], $ipAddress, $userAgent, true, null);

SessionManager::login((int) $user['id'], (int) $user['tenant_id'], (int) $user['role_id']);

if ($rememberRequested) {
    SessionManager::issueRememberMeCookie((int) $user['id'], (int) $user['tenant_id']);
}

Database::raw(
    'UPDATE users SET last_login_at = NOW(), last_login_ip = :ip WHERE id = :id',
    ['ip' => $ipAddress, 'id' => $user['id']]
);

AuditLogger::log('auth.login_succeeded', 'user', (int) $user['id'], ['via' => '2fa']);

complete_login_redirect((bool) $user['must_change_password']);
