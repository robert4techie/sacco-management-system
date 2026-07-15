<?php

declare(strict_types=1);

/**
 * Front controller. Every request (except static assets, served directly
 * by the web server) enters here. Boots config (env + tenant resolution +
 * session), then dispatches based on HTTP method:
 *
 *   GET/HEAD  -> src/{route}.php                 (page views)
 *   POST      -> actions/{dir}/{leaf}_action.php  (state-changing handlers)
 *
 * Keeping these as two separate, method-gated directory trees means a
 * view file can never accidentally process a state-changing POST body
 * just because it happened to share a URL path with its action — the
 * router decides which tree to enter before either file is touched.
 */

require_once __DIR__ . '/../includes/config.php';

use App\Core\SessionManager;
use App\Core\ImpersonationService;

$route = trim($_SERVER['PATH_INFO'] ?? ($_GET['route'] ?? 'dashboard'), '/');
$route = $route === '' ? 'dashboard' : $route;

// Basic allowlist routing: only lowercase letters, digits, underscore,
// hyphen, and a single '/' separator. Rejects anything else (including
// '..', which is the classic path-traversal payload) before it ever
// reaches a filesystem path.
if (!preg_match('#^[a-z0-9_\-]+(/[a-z0-9_\-]+)?$#i', $route)) {
    http_response_code(400);
    exit('Invalid route.');
}

$method = $_SERVER['REQUEST_METHOD'];

$publicRoutes = [
    'auth/login',
    'auth/verify_2fa',
    'auth/verify_2fa_backup_code',
    'auth/forgot_password',
    'auth/reset_password',
    'auth/impersonate', // establishes an impersonation session from a one-time handoff token
    'auth/logout', // safe to allow even if the session already expired
    'join', // public "become a member" self-registration form + handler
    'join_submitted', // post-application confirmation page
];

// The member self-service portal is a SEPARATE authentication context (see
// MemberAuth). Its routes live under the "portal/" prefix and must NOT be
// subjected to the staff-session gate below — a member is not a staff user.
// portal/login is reachable unauthenticated (it's the login screen); every
// other portal route requires an authenticated MEMBER session, enforced here
// at the router and again in each page via require_member_login().
$isPortalRoute = str_starts_with($route, 'portal/');
$portalPublicRoutes = ['portal/login', 'portal/logout'];

if ($isPortalRoute) {
    if (!in_array($route, $portalPublicRoutes, true)
        && !App\Core\MemberAuth::check(App\Core\TenantContext::current()->id())) {
        if ($method === 'GET' || $method === 'HEAD') {
            header('Location: /portal/login');
        } else {
            http_response_code(401);
            echo 'Authentication required.';
        }
        exit;
    }
    // Skip the staff auth/impersonation/password gates entirely for portal
    // routes and go straight to dispatch.
} elseif (!in_array($route, $publicRoutes, true) && !SessionManager::isAuthenticated()) {
    if ($method === 'GET' || $method === 'HEAD') {
        header('Location: /auth/login');
    } else {
        http_response_code(401);
        echo 'Authentication required.';
    }
    exit;
}

if (!$isPortalRoute) {

// If this is an impersonated session, enforce the hard 30-minute cap on
// every request. An expired impersonation is torn down server-side (the
// tenant session is stripped) rather than merely hidden — a walked-away
// admin can't leave an open impersonation indefinitely. The exit route is
// always allowed so "stop impersonating" can still be reached.
if (SessionManager::isAuthenticated()
    && ImpersonationService::isImpersonating()
    && $route !== 'auth/stop_impersonation'
    && $route !== 'auth/logout'
) {
    if (!ImpersonationService::enforceTimeCap()) {
        if ($method === 'GET' || $method === 'HEAD') {
            header('Location: /auth/login');
        } else {
            http_response_code(401);
            echo 'Impersonation session expired.';
        }
        exit;
    }
}

// Forced password-change gate: an authenticated session with
// must_change_password still set may only reach the change-password
// page (and logout) — this is what actually enforces the flag set on
// seeded/reset accounts rather than leaving it purely decorative.
$passwordChangeExemptRoutes = ['auth/change_password', 'auth/logout'];

if (SessionManager::isAuthenticated()
    && ($_SESSION['must_change_password'] ?? false)
    && !in_array($route, $passwordChangeExemptRoutes, true)
) {
    if ($method === 'GET' || $method === 'HEAD') {
        header('Location: /auth/change_password');
    } else {
        http_response_code(403);
        echo 'Please change your password before continuing.';
    }
    exit;
}

} // end if (!$isPortalRoute) — portal routes skip the staff-only gates above

if ($method === 'POST') {
    $segments = explode('/', $route);
    $leaf = array_pop($segments);
    $directory = implode('/', $segments);
    $relativePath = ($directory !== '' ? $directory . '/' : '') . $leaf . '_action.php';
    $root = realpath(__DIR__ . '/../actions');
    $targetFile = __DIR__ . '/../actions/' . $relativePath;
} else {
    $relativePath = $route . '.php';
    $root = realpath(__DIR__ . '/../src');
    $targetFile = __DIR__ . '/../src/' . $relativePath;
}

$resolvedPath = realpath($targetFile);

// Ensure the resolved path is actually inside the expected root — blocks
// path traversal even though the regex above already restricts characters,
// and blocks any symlink that might otherwise point outside the tree.
if ($resolvedPath === false || $root === false || !str_starts_with($resolvedPath, $root)) {
    http_response_code(404);
    require __DIR__ . '/../src/errors/404.php';
    exit;
}

require $resolvedPath;
