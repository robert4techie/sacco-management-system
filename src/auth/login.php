<?php

declare(strict_types=1);

/**
 * src/auth/login.php
 *
 * GET view for the login form. All dynamic output goes through e() —
 * see includes/functions.php — including values that "should" always be
 * safe (like the tenant name from the database), since defense in depth
 * means never assuming a value can't contain something unexpected.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';

use App\Core\TenantContext;
use App\Core\SessionManager;

if (SessionManager::isAuthenticated()) {
    redirect_to('/dashboard');
}

$tenant = TenantContext::current();
$errorMessage = flash_get('login_error');
$successMessage = flash_get('login_success');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign in — <?= e($tenant->name()) ?></title>
    <link rel="stylesheet" href="/css/auth.css">
</head>
<body>
    <div class="auth-card">
        <div class="auth-brand">
            <div class="auth-brand-mark">S</div>
            <div class="auth-brand-name"><?= e($tenant->name()) ?></div>
        </div>

        <h1 class="auth-title">Welcome back</h1>
        <p class="auth-subtitle">Sign in to manage members, savings, and loans.</p>

        <?php if ($successMessage !== null): ?>
            <div class="alert alert-info"><?= e($successMessage) ?></div>
        <?php endif; ?>
        <?php if ($errorMessage !== null): ?>
            <div class="alert alert-error"><?= e($errorMessage) ?></div>
        <?php endif; ?>
                <?php
                // Why the person was thrown out. Without this they are dumped at a login
                // screen with no explanation, retype a password that now works fine, and
                // conclude the system is broken.
                $reasonMessages = [
                    'suspended' => 'Your account has been suspended. Contact your administrator.',
                    'session_revoked' => 'Your password was reset. Please sign in with your new password.',
                    'session_invalid' => 'Your session is no longer valid. Please sign in again.',
                ];
                $reason = (string) ($_GET['reason'] ?? '');
                ?>
                <?php if (isset($reasonMessages[$reason])): ?>
                    <div class="alert alert-error" role="alert"><?= e($reasonMessages[$reason]) ?></div>
                <?php endif; ?>


        <form method="POST" action="/auth/login" data-guard-resubmit novalidate>
            <?= csrf_field('login') ?>

            <div class="form-group">
                <label for="email">Email address</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    value="<?= old('email') ?>"
                    class="<?= validation_error('email') !== '' ? 'field-error' : '' ?>"
                    autocomplete="username"
                    required
                    autofocus
                >
                <?php if (validation_error('email') !== ''): ?>
                    <div class="field-error-message"><?= validation_error('email') ?></div>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="password">Password</label>
                <input
                    type="password"
                    id="password"
                    name="password"
                    class="<?= validation_error('password') !== '' ? 'field-error' : '' ?>"
                    autocomplete="current-password"
                    required
                >
                <?php if (validation_error('password') !== ''): ?>
                    <div class="field-error-message"><?= validation_error('password') ?></div>
                <?php endif; ?>
            </div>

            <div class="checkbox-row">
                <input type="checkbox" id="remember_me" name="remember_me" value="1">
                <label for="remember_me">Remember this device for 30 days</label>
            </div>

            <button type="submit" class="btn-primary" data-loading-text="Signing in…">Sign in</button>
        </form>

        <div class="auth-footer-link">
            <a href="/auth/forgot_password">Forgot your password?</a>
        </div>
    </div>

    <script src="/js/auth.js"></script>
</body>
</html>
