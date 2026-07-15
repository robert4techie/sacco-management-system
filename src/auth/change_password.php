<?php

declare(strict_types=1);

/**
 * src/auth/change_password.php
 *
 * Reached either voluntarily (a "change my password" link from account
 * settings — not yet built) or by force, when the front controller's
 * must_change_password gate redirects here. Both cases render the same
 * form; the messaging above it differs slightly to explain why the user
 * landed here.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';

use App\Core\TenantContext;

require_login();

$tenant = TenantContext::current();
$isForced = (bool) ($_SESSION['must_change_password'] ?? false);
$errorMessage = flash_get('change_password_error');
$successMessage = flash_get('change_password_success');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change password — <?= e($tenant->name()) ?></title>
    <link rel="stylesheet" href="/css/auth.css">
</head>
<body>
    <div class="auth-card">
        <div class="auth-brand">
            <div class="auth-brand-mark">S</div>
            <div class="auth-brand-name"><?= e($tenant->name()) ?></div>
        </div>

        <h1 class="auth-title">Change your password</h1>
        <p class="auth-subtitle">
            <?= $isForced
                ? 'For your security, you need to set a new password before continuing.'
                : 'Choose a strong, unique password you don\'t use anywhere else.' ?>
        </p>

        <?php if ($errorMessage !== null): ?>
            <div class="alert alert-error"><?= e($errorMessage) ?></div>
        <?php endif; ?>
        <?php if ($successMessage !== null): ?>
            <div class="alert alert-info"><?= e($successMessage) ?></div>
        <?php endif; ?>

        <form method="POST" action="/auth/change_password" data-guard-resubmit novalidate>
            <?= csrf_field('change_password') ?>

            <div class="form-group">
                <label for="current_password">Current password</label>
                <input
                    type="password"
                    id="current_password"
                    name="current_password"
                    class="<?= validation_error('current_password') !== '' ? 'field-error' : '' ?>"
                    autocomplete="current-password"
                    required
                    autofocus
                >
                <?php if (validation_error('current_password') !== ''): ?>
                    <div class="field-error-message"><?= validation_error('current_password') ?></div>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="new_password">New password</label>
                <input
                    type="password"
                    id="new_password"
                    name="new_password"
                    class="<?= validation_error('new_password') !== '' ? 'field-error' : '' ?>"
                    autocomplete="new-password"
                    minlength="12"
                    required
                >
                <?php if (validation_error('new_password') !== ''): ?>
                    <div class="field-error-message"><?= validation_error('new_password') ?></div>
                <?php else: ?>
                    <div class="field-error-message" style="color: var(--color-text-muted);">At least 12 characters.</div>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="confirm_password">Confirm new password</label>
                <input
                    type="password"
                    id="confirm_password"
                    name="confirm_password"
                    class="<?= validation_error('confirm_password') !== '' ? 'field-error' : '' ?>"
                    autocomplete="new-password"
                    required
                >
                <?php if (validation_error('confirm_password') !== ''): ?>
                    <div class="field-error-message"><?= validation_error('confirm_password') ?></div>
                <?php endif; ?>
            </div>

            <button type="submit" class="btn-primary" data-loading-text="Updating…">Update password</button>
        </form>
    </div>

    <script src="/js/auth.js"></script>
</body>
</html>
