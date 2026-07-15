<?php

declare(strict_types=1);

/** POST /portal/logout — end the member portal session. */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/functions.php';

use App\Core\MemberAuth;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

// Best-effort CSRF check; even if the token has expired we still log out.
try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'portal.logout');
} catch (\RuntimeException) {
    // fall through — logging out is always safe
}

MemberAuth::logout();
redirect_to('/portal/login');
