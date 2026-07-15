<?php

declare(strict_types=1);

/**
 * src/auth/impersonate.php  (GET /auth/impersonate?token=...)
 *
 * The TENANT-side receiver for an impersonation handoff started on the
 * platform host. Runs under the normal tenant bootstrap, so a tenant and a
 * tenant session already exist; it exchanges the one-time token for an
 * impersonation-marked tenant session and drops the admin on the dashboard.
 *
 * This is a GET (it's a redirect target from the platform host), so it must
 * be safe against replay — which it is: the token is single-use and expires
 * in seconds, enforced in ImpersonationService::activateFromHandoff under a
 * row lock. A stolen or re-visited link is useless once consumed or expired.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';

use App\Core\ImpersonationService;
use App\Core\TenantContext;

$token = $_GET['token'] ?? '';
$tenant = TenantContext::current();

try {
    ImpersonationService::activateFromHandoff($token, $tenant->id());
} catch (\RuntimeException $e) {
    // Show a plain, non-leaky message on the login page.
    flash_set('login_error', $e->getMessage());
    redirect_to('/auth/login');
}

redirect_to('/dashboard');
