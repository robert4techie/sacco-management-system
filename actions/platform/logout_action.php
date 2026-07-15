<?php

declare(strict_types=1);

/**
 * POST /platform/logout
 *
 * Signs the platform admin out. CSRF-protected. (Any impersonation runs on
 * a separate tenant host/session and is torn down on its own side; this
 * ends the platform session.)
 */

require_once __DIR__ . '/../../includes/platform_config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/functions.php';

use App\Core\PlatformAuditLogger;
use App\Core\PlatformAuth;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'platform.logout');
} catch (\RuntimeException $e) {
    redirect_to('/platform/dashboard');
}

if (PlatformAuth::isAuthenticated()) {
    PlatformAuditLogger::log('platform.logout', 'platform_admin', (int) PlatformAuth::platformAdminId());
    PlatformAuth::logout();
}

redirect_to('/platform/login');
