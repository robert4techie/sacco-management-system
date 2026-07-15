<?php

declare(strict_types=1);

/**
 * POST /platform/login
 *
 * Authenticates a platform super-admin. Generic failure message (no
 * account enumeration), lockout handled in PlatformAuth, and every
 * successful sign-in is recorded in the platform audit log.
 */

require_once __DIR__ . '/../../includes/platform_config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/functions.php';

use App\Core\PlatformAuditLogger;
use App\Core\PlatformAuth;
use App\Core\Validator;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'platform.login');
} catch (\RuntimeException $e) {
    flash_set('platform_login_error', $e->getMessage());
    redirect_to('/platform/login');
}

$validator = new Validator($_POST);
$validator->required('email')->email('email');
$validator->required('password');

if ($validator->fails()) {
    flash_set('platform_login_error', 'Enter your email and password.');
    flash_set('old_input', ['email' => $_POST['email'] ?? '']);
    redirect_to('/platform/login');
}

$data = $validator->validated();
$admin = PlatformAuth::attemptLogin($data['email'], $data['password']);

if ($admin === null) {
    // Uniform message — never reveal whether the email exists or the
    // account is locked/suspended.
    flash_set('platform_login_error', 'Invalid credentials, or the account is unavailable.');
    flash_set('old_input', ['email' => $data['email']]);
    redirect_to('/platform/login');
}

PlatformAuth::login((int) $admin['id']);
PlatformAuditLogger::log('platform.login', 'platform_admin', (int) $admin['id']);

redirect_to('/platform/dashboard');
