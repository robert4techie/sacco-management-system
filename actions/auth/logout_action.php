<?php

declare(strict_types=1);

/**
 * POST /auth/logout
 *
 * Logout is a POST (not a GET link) specifically so it can be CSRF-
 * protected — a GET-based logout can be triggered cross-site (e.g. an
 * <img src="/auth/logout"> on another page), which is a minor but real
 * annoyance/DoS vector and, more importantly, establishes a bad pattern
 * for state-changing requests in this codebase.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/csrf.php';

use App\Core\AuditLogger;
use App\Core\SessionManager;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'logout');
} catch (\RuntimeException) {
    // Even on a CSRF failure, logging out is the safe direction to fail
    // in — proceed to log out rather than leaving a stale session active.
}

$userId = SessionManager::userId();
if ($userId !== null) {
    AuditLogger::log('auth.logout', 'user', $userId);
}

SessionManager::logout();

redirect_to('/auth/login');
