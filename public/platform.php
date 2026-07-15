<?php

declare(strict_types=1);

/**
 * public/platform.php — front controller for the PLATFORM (super-admin) area.
 *
 * Separate from public/index.php because the platform area has a different
 * trust model: no tenant context, its own PlatformAuth session, and its own
 * route trees (src/platform, actions/platform). Keeping it in its own entry
 * point means tenant routing bugs can't leak into platform routing and vice
 * versa.
 *
 * The deployment maps the platform host (e.g. admin.<base-domain>) to this
 * file. Routes look like "platform/dashboard" — the leading "platform/" is
 * stripped here so the on-disk trees are simply src/platform/{route}.php and
 * actions/platform/{route}_action.php.
 */

require_once __DIR__ . '/../includes/platform_config.php';

use App\Core\ImpersonationService;
use App\Core\PlatformAuth;

$route = trim($_SERVER['PATH_INFO'] ?? ($_GET['route'] ?? 'platform/dashboard'), '/');
$route = $route === '' ? 'platform/dashboard' : $route;

// Normalize: everything here is under the platform/ tree.
if (!str_starts_with($route, 'platform/')) {
    $route = 'platform/' . $route;
}

if (!preg_match('#^platform/[a-z0-9_\-]+$#i', $route)) {
    http_response_code(400);
    exit('Invalid route.');
}

$method = $_SERVER['REQUEST_METHOD'];

$publicRoutes = ['platform/login', 'platform/logout'];

if (!in_array($route, $publicRoutes, true) && !PlatformAuth::isAuthenticated()) {
    if ($method === 'GET' || $method === 'HEAD') {
        header('Location: /platform/login');
    } else {
        http_response_code(401);
        echo 'Authentication required.';
    }
    exit;
}

// If a platform admin happens to have an impersonation layered on, the
// platform area itself is not the place to be — enforce the time cap on
// every request so an abandoned impersonation is torn down promptly.
if (PlatformAuth::isAuthenticated() && ImpersonationService::isImpersonating()) {
    ImpersonationService::enforceTimeCap();
}

$leaf = substr($route, strlen('platform/'));

if ($method === 'POST') {
    $root = realpath(__DIR__ . '/../actions/platform');
    $targetFile = __DIR__ . '/../actions/platform/' . $leaf . '_action.php';
} else {
    $root = realpath(__DIR__ . '/../src/platform');
    $targetFile = __DIR__ . '/../src/platform/' . $leaf . '.php';
}

$resolvedPath = realpath($targetFile);

if ($resolvedPath === false || $root === false || !str_starts_with($resolvedPath, $root)) {
    http_response_code(404);
    require __DIR__ . '/../src/errors/404.php';
    exit;
}

require $resolvedPath;
