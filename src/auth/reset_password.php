<?php

declare(strict_types=1);

/**
 * src/auth/reset_password.php
 *
 * Reached via the link emailed by forgot_password_action.php. The raw
 * token lives only in the URL and the user's inbox — the database only
 * ever stores its SHA-256 hash (see password_resets.token_hash), so a
 * database dump alone can't be used to forge a valid reset link.
 *
 * We deliberately do NOT tell the visitor whether an invalid/expired
 * token belongs to a real request or not — same enumeration-avoidance
 * principle as the forgot-password step.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';

use App\Core\Database;
use App\Core\TenantContext;

$tenant = TenantContext::current();
$token = $_GET['token'] ?? '';
$errorMessage = flash_get('reset_password_error');

$tokenValid = false;
if ($token !== '' && preg_match('/^[a-f0-9]{64}$/', $token)) {
    $tokenHash = hash('sha256', $token);
    $row = Database::raw(
        'SELECT id FROM password_resets
         WHERE tenant_id = :tenant_id AND token_hash = :hash
           AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()
         LIMIT 1',
        ['tenant_id' => $tenant->id(), 'hash' => $tokenHash]
    )->fetch();
    $tokenValid = $row !== false;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Set a new password — <?= e($tenant->name()) ?></title>
    <link rel="stylesheet" href="/css/auth.css">
</head>
<body>
    <div class="auth-card">
        <div class="auth-brand">
            <div class="auth-brand-mark">S</div>
            <div class="auth-brand-name"><?= e($tenant->name()) ?></div>
        </div>

        <h1 class="auth-title">Set a new password</h1>

        <?php if (!$tokenValid): ?>
            <p class="auth-subtitle">This password reset link is invalid or has expired.</p>
            <div class="auth-footer-link">
                <a href="/auth/forgot_password">Request a new link</a>
            </div>
        <?php else: ?>
            <p class="auth-subtitle">Choose a strong, unique password you don't use anywhere else.</p>

            <?php if ($errorMessage !== null): ?>
                <div class="alert alert-error"><?= e($errorMessage) ?></div>
            <?php endif; ?>

            <form method="POST" action="/auth/reset_password" data-guard-resubmit novalidate>
                <?= csrf_field('reset_password') ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">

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
                        autofocus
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

                <button type="submit" class="btn-primary" data-loading-text="Updating…">Set new password</button>
            </form>
        <?php endif; ?>
    </div>

    <script src="/js/auth.js"></script>
</body>
</html>
