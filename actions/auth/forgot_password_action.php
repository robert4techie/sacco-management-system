<?php

declare(strict_types=1);

/**
 * POST /auth/forgot_password
 *
 * Always responds with the same generic message regardless of whether
 * the submitted email matches an account, belongs to a suspended
 * account, or is rate-limited — any difference in response (timing,
 * wording, HTTP status) between "we sent it" and "no such account" is a
 * user-enumeration oracle that lets an attacker map out valid emails for
 * this SACCO one request at a time.
 *
 * Rate limiting is applied per-account (not per-IP, for the same reason
 * login lockout isn't purely IP-based — see LoginThrottle) by capping how
 * many unexpired reset tokens can exist for a user at once. This is
 * silent to the caller: a rate-limited request still returns the generic
 * "check your email" message, so it can't be distinguished from a
 * successful send either.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Mailer;
use App\Core\TenantContext;
use App\Core\Validator;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

const MAX_ACTIVE_RESET_TOKENS_PER_USER = 3;
const RESET_TOKEN_TTL_MINUTES = 30;

function forgot_password_generic_response(): never
{
    flash_set(
        'forgot_password_info',
        "If an account with that email exists, we've sent a password reset link. It expires in " . RESET_TOKEN_TTL_MINUTES . ' minutes.'
    );
    redirect_to('/auth/forgot_password');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'forgot_password');
} catch (\RuntimeException) {
    // Even a CSRF failure gets the generic response — no distinguishing
    // signal for an attacker probing this endpoint.
    forgot_password_generic_response();
}

$validator = new Validator($_POST);
$validator->required('email')->email();

if ($validator->fails()) {
    // Malformed email: still generic, but flash old input so a genuine
    // user who fat-fingered their address can see and fix it.
    flash_set('old_input', ['email' => $_POST['email'] ?? '']);
    forgot_password_generic_response();
}

$data = $validator->validated();
$tenant = TenantContext::current();

$stmt = Database::raw(
    'SELECT id, full_name, email, status FROM users WHERE tenant_id = :tenant_id AND email = :email LIMIT 1',
    ['tenant_id' => $tenant->id(), 'email' => $data['email']]
);
$user = $stmt->fetch();

if ($user === false || $user['status'] !== 'active') {
    forgot_password_generic_response();
}

$activeTokenCount = Database::raw(
    'SELECT COUNT(*) AS count FROM password_resets
     WHERE tenant_id = :tenant_id AND user_id = :user_id
       AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()',
    ['tenant_id' => $tenant->id(), 'user_id' => $user['id']]
)->fetch()['count'];

if ((int) $activeTokenCount >= MAX_ACTIVE_RESET_TOKENS_PER_USER) {
    AuditLogger::log('auth.password_reset_rate_limited', 'user', (int) $user['id']);
    forgot_password_generic_response();
}

$rawToken = bin2hex(random_bytes(32));
$tokenHash = hash('sha256', $rawToken);
$expiresAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
    ->modify('+' . RESET_TOKEN_TTL_MINUTES . ' minutes')
    ->format('Y-m-d H:i:s');

Database::raw(
    'INSERT INTO password_resets (tenant_id, user_id, token_hash, expires_at) VALUES (:tenant_id, :user_id, :token_hash, :expires_at)',
    ['tenant_id' => $tenant->id(), 'user_id' => $user['id'], 'token_hash' => $tokenHash, 'expires_at' => $expiresAt]
);

$resetUrl = ($_ENV['APP_URL'] ?? '') . '/auth/reset_password?token=' . $rawToken;

Mailer::send(
    $user['email'],
    $user['full_name'],
    'Reset your password — ' . $tenant->name(),
    '<p>We received a request to reset your password.</p>'
    . '<p><a href="' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '">Reset your password</a></p>'
    . '<p>This link expires in ' . RESET_TOKEN_TTL_MINUTES . ' minutes. If you did not request this, you can safely ignore this email.</p>'
);

AuditLogger::log('auth.password_reset_requested', 'user', (int) $user['id']);

forgot_password_generic_response();
