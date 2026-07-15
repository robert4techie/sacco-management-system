<?php

declare(strict_types=1);

/**
 * config.php
 *
 * Application bootstrap. Loaded once at the top of public/index.php.
 * Responsible for:
 *   1. Loading environment variables from .env
 *   2. Setting error handling / display rules based on APP_ENV
 *   3. Resolving the current tenant (SACCO) from the request
 *   4. Starting the tenant-aware session
 *
 * Order matters: tenant resolution must happen before the session starts,
 * because the session cookie is scoped per tenant (see SessionManager).
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Core\TenantContext;
use App\Core\SessionManager;
use App\Core\SecurityHeaders;
use App\Core\Logger;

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
        // Validate the host BEFORE using it to build a redirect URL — an
        // unvalidated Host header reflected into a Location header is a
        // classic Host Header Injection / open-redirect combination.
        SecurityHeaders::assertValidHost($_SERVER['HTTP_HOST'] ?? '', $_ENV['TENANT_BASE_DOMAIN'] ?? '');
        $redirectUrl = 'https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
        header("Location: {$redirectUrl}", true, 301);
        exit;
    }
}

SecurityHeaders::assertValidHost($_SERVER['HTTP_HOST'] ?? '', $_ENV['TENANT_BASE_DOMAIN'] ?? '');

// Resolve tenant BEFORE the session starts — the session cookie name/scope
// is derived from the tenant, so a user logged into one SACCO's subdomain
// can never accidentally read another SACCO's session.
try {
    $tenant = TenantContext::resolve(Database::connection());
} catch (RuntimeException $e) {
    Logger::warning('Tenant resolution failed', ['error' => $e->getMessage()]);
    http_response_code(404);
    require __DIR__ . '/../errors/tenant_not_found.php';
    exit;
}

SessionManager::start($tenant);
SecurityHeaders::apply();
