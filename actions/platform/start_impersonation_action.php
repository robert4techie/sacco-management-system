<?php

declare(strict_types=1);

/**
 * POST /platform/start_impersonation
 *
 * Starts impersonation from the platform host: records the audit row + a
 * one-time handoff token, then redirects the admin to the target SACCO's
 * subdomain, where a tenant-side endpoint exchanges the token for a real
 * (impersonation-marked) tenant session.
 *
 * The redirect host is built from the tenant's own slug + the configured
 * base domain — never from user input or the incoming Host header — so this
 * can't be turned into an open redirect.
 */

require_once __DIR__ . '/../../includes/platform_config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/functions.php';

use App\Core\Database;
use App\Core\ImpersonationService;
use App\Core\PlatformAuth;
use App\Core\Uuid;
use App\Core\Validator;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

if (!PlatformAuth::isAuthenticated()) {
    http_response_code(401);
    exit('Authentication required.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'platform.start_impersonation');
} catch (\RuntimeException $e) {
    flash_set('platform_error', $e->getMessage());
    redirect_to('/platform/dashboard');
}

$tenantUuid = $_POST['tenant_uuid'] ?? '';
$userUuid = $_POST['user_uuid'] ?? '';

if (!Uuid::isValid($tenantUuid) || !Uuid::isValid($userUuid)) {
    flash_set('platform_error', 'Invalid impersonation request.');
    redirect_to('/platform/dashboard');
}

$validator = new Validator($_POST);
$validator->optional('reason')->maxLength('reason', 255);
$reason = $validator->validated()['reason'] ?? null;

$tenant = Database::raw('SELECT id, slug FROM tenants WHERE uuid = :uuid LIMIT 1', ['uuid' => $tenantUuid])->fetch();
if ($tenant === false) {
    flash_set('platform_error', 'SACCO not found.');
    redirect_to('/platform/dashboard');
}

$user = Database::raw(
    'SELECT id FROM users WHERE uuid = :uuid AND tenant_id = :tid LIMIT 1',
    ['uuid' => $userUuid, 'tid' => $tenant['id']]
)->fetch();
if ($user === false) {
    flash_set('platform_error', 'User not found in that SACCO.');
    redirect_to('/platform/impersonate?tenant=' . urlencode($tenantUuid));
}

try {
    $handoff = ImpersonationService::start(
        (int) PlatformAuth::platformAdminId(),
        (int) $tenant['id'],
        (int) $user['id'],
        $reason !== '' ? $reason : null
    );
} catch (\RuntimeException $e) {
    flash_set('platform_error', $e->getMessage());
    redirect_to('/platform/impersonate?tenant=' . urlencode($tenantUuid));
}

// Build the tenant subdomain URL from the slug + configured base domain.
// Never from the request Host header — that would be a host-injection /
// open-redirect vector.
$baseDomain = $_ENV['TENANT_BASE_DOMAIN'] ?? '';
$scheme = (($_ENV['FORCE_HTTPS'] ?? 'true') === 'true') ? 'https' : 'http';
$port = $_SERVER['SERVER_PORT'] ?? '';
$portSuffix = ($scheme === 'http' && $port && $port !== '80') ? ':' . $port : '';

$targetUrl = sprintf(
    '%s://%s.%s%s/auth/impersonate?token=%s',
    $scheme,
    $handoff['tenant_slug'],
    $baseDomain,
    $portSuffix,
    urlencode($handoff['raw_token'])
);

header('Location: ' . $targetUrl, true, 302);
exit;
