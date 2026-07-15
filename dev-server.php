<?php

declare(strict_types=1);

/**
 * dev-server.php — LOCAL DEVELOPMENT router for PHP's built-in web server.
 *
 * This is a convenience for running the system on your own machine. It is NOT
 * for production — deploy behind a real web server (nginx/Apache) with the
 * document root set to `public/`.
 *
 * ---------------------------------------------------------------------------
 * HOW TO RUN LOCALLY
 * ---------------------------------------------------------------------------
 * 1. Point a few hostnames at your machine. Add to /etc/hosts (macOS/Linux)
 *    or C:\Windows\System32\drivers\etc\hosts (Windows):
 *
 *        127.0.0.1   kpas.sacco.local
 *        127.0.0.1   admin.sacco.local
 *
 *    ("kpas" is the seeded SACCO's slug; "admin" is the platform super-admin.)
 *
 * 2. Make sure your .env points at your database (DB_HOST/DB_NAME/DB_USER/...)
 *    and that TENANT_BASE_DOMAIN=sacco.local. Import database/schema.sql then
 *    database/seed_data.sql.
 *
 * 3. Start the server from the project root:
 *
 *        php -S 0.0.0.0:8080 dev-server.php
 *
 * 4. Open in your browser:
 *        Staff app:       http://kpas.sacco.local:8080/auth/login
 *        Member portal:   http://kpas.sacco.local:8080/portal/login
 *        Public join:     http://kpas.sacco.local:8080/join
 *        Platform admin:  http://admin.sacco.local:8080/platform/login
 * ---------------------------------------------------------------------------
 */

$publicRoot = __DIR__ . '/public';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Serve existing static files (css/js/images) directly.
if ($path !== '/' && is_file($publicRoot . $path)) {
    return false;
}

$_SERVER['PATH_INFO'] = $path;

// Route by host: the "admin." subdomain is the platform super-admin app;
// everything else is the tenant app (which resolves the tenant from the
// subdomain, e.g. kpas.sacco.local -> the "kpas" SACCO).
$host = $_SERVER['HTTP_HOST'] ?? '';
if (str_starts_with($host, 'admin.')) {
    require $publicRoot . '/platform.php';
} else {
    require $publicRoot . '/index.php';
}
