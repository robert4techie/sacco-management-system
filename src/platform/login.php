<?php

declare(strict_types=1);

/**
 * src/platform/login.php
 *
 * Platform super-admin login. Separate visual identity (darker, "platform")
 * from the tenant login so it's always obvious which system you're signing
 * into. Uses PlatformAuth, not the tenant SessionManager.
 */

require_once __DIR__ . '/../../includes/platform_config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';

use App\Core\PlatformAuth;

// Already signed in? Go to the dashboard.
if (PlatformAuth::isAuthenticated()) {
    redirect_to('/platform/dashboard');
}

$errorMessage = flash_get('platform_login_error');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Platform Administration — Sign in</title>
    <link rel="stylesheet" href="/css/auth.css">
    <style>
        body { background: #10241a; }
        .auth-brand-mark { background: #0b7a44; }
        .platform-badge {
            display: inline-block; font-size: 11px; letter-spacing: 1px; text-transform: uppercase;
            color: #0b7a44; font-weight: 700; margin-bottom: 6px;
        }
    </style>
</head>
<body>
    <div class="auth-card">
        <div class="auth-brand">
            <div class="auth-brand-mark">S</div>
            <div class="auth-brand-name">SACCO Platform</div>
        </div>

        <div class="platform-badge">Platform Administration</div>
        <h1 class="auth-title">Sign in</h1>
        <p class="auth-subtitle">Super-admin access to all SACCOs.</p>

        <?php if ($errorMessage !== null): ?>
            <div class="alert alert-error"><?= e($errorMessage) ?></div>
        <?php endif; ?>

        <form method="POST" action="/platform/login" data-guard-resubmit novalidate>
            <?= csrf_field('platform.login') ?>
            <div class="form-group">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" value="<?= old('email') ?>" autocomplete="username" required autofocus>
            </div>
            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" autocomplete="current-password" required>
            </div>
            <button type="submit" class="btn-primary" data-loading-text="Signing in…">Sign in</button>
        </form>
    </div>
    <script src="/js/auth.js"></script>
</body>
</html>
