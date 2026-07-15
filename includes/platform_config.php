<?php

declare(strict_types=1);

/**
 * platform_config.php
 *
 * Bootstrap for the PLATFORM area (super-admin), which lives above all
 * tenants. Deliberately does NOT resolve a tenant or start a tenant
 * session — the platform admin is not a member of any SACCO. This is the
 * mirror image of includes/config.php, minus the tenant coupling.
 *
 * The platform area is expected to be served from a dedicated host (e.g.
 * admin.<base-domain>) rather than a tenant subdomain, so it never carries
 * a tenant context at all.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Logger;
use App\Core\PlatformAuth;
use App\Core\SecurityHeaders;

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();
$dotenv->required(['DB_HOST', 'DB_NAME', 'DB_USER', 'APP_KEY']);

date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'UTC');

$isProduction = ($_ENV['APP_ENV'] ?? 'production') === 'production';

error_reporting(E_ALL);
ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../logs/error.log');

Logger::init(__DIR__ . '/../logs');

if ($isProduction && ($_ENV['FORCE_HTTPS'] ?? 'true') === 'true') {
    if (($_SERVER['HTTPS'] ?? 'off') === 'off') {
        SecurityHeaders::assertValidHost($_SERVER['HTTP_HOST'] ?? '', $_ENV['TENANT_BASE_DOMAIN'] ?? '');
        header('Location: https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'], true, 301);
        exit;
    }
}

SecurityHeaders::assertValidHost($_SERVER['HTTP_HOST'] ?? '', $_ENV['TENANT_BASE_DOMAIN'] ?? '');

PlatformAuth::startSession();
SecurityHeaders::apply();
