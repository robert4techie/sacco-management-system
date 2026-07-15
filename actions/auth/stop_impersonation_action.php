<?php

declare(strict_types=1);

/**
 * POST /auth/stop_impersonation
 *
 * Explicit "exit impersonation" — ends the impersonation cleanly, closing
 * the audit row and stripping the tenant session, then returns the admin to
 * the platform area. CSRF-protected like every state-changing POST.
 *
 * (The platform login underneath still exists on the platform host; this
 * just tears down the tenant-session layer that was established via the
 * handoff.)
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/functions.php';

use App\Core\ImpersonationService;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'auth.stop_impersonation');
} catch (\RuntimeException $e) {
    redirect_to('/dashboard');
}

if (!ImpersonationService::isImpersonating()) {
    redirect_to('/dashboard');
}

ImpersonationService::stop('explicit');

// Send the admin back to the platform area. Built from the configured base
// domain, not the request host.
$baseDomain = $_ENV['TENANT_BASE_DOMAIN'] ?? '';
$scheme = (($_ENV['FORCE_HTTPS'] ?? 'true') === 'true') ? 'https' : 'http';
$port = $_SERVER['SERVER_PORT'] ?? '';
$portSuffix = ($scheme === 'http' && $port && $port !== '80' && $port !== '') ? ':' . $port : '';

if ($baseDomain !== '') {
    header('Location: ' . sprintf('%s://admin.%s%s/platform/dashboard', $scheme, $baseDomain, $portSuffix), true, 302);
} else {
    header('Location: /auth/login', true, 302);
}
exit;
