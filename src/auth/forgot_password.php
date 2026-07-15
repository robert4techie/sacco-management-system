<?php

declare(strict_types=1);

/**
 * src/auth/forgot_password.php
 *
 * Deliberately asks only for an email and never reveals whether that
 * email matched an account — see forgot_password_action.php for why.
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
$infoMessage = flash_get('forgot_password_info');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset your password — <?= e($tenant->name()) ?></title>
    <link rel="stylesheet" href="/css/auth.css">
</head>
<body>
    <div class="auth-card">
        <div class="auth-brand">
            <div class="auth-brand-mark">S</div>
            <div class="auth-brand-name"><?= e($tenant->name()) ?></div>
        </div>

        <h1 class="auth-title">Reset your password</h1>
        <p class="auth-subtitle">Enter your email and we'll send you a link to reset your password.</p>

        <?php if ($infoMessage !== null): ?>
            <div class="alert alert-info"><?= e($infoMessage) ?></div>
        <?php else: ?>
            <form method="POST" action="/auth/forgot_password" data-guard-resubmit novalidate>
                <?= csrf_field('forgot_password') ?>

                <div class="form-group">
                    <label for="email">Email address</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        value="<?= old('email') ?>"
                        autocomplete="username"
                        required
                        autofocus
                    >
                </div>

                <button type="submit" class="btn-primary" data-loading-text="Sending…">Send reset link</button>
            </form>
        <?php endif; ?>

        <div class="auth-footer-link">
            <a href="/auth/login">Back to sign in</a>
        </div>
    </div>

    <script src="/js/auth.js"></script>
</body>
</html>
