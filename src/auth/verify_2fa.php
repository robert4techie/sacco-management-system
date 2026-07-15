<?php

declare(strict_types=1);

/**
 * src/auth/verify_2fa.php
 *
 * Second step of login for accounts with TOTP enabled. Only reachable
 * with a valid, unexpired `pending_2fa_user_id` in the session — that
 * marker is set exclusively by login_action.php after a correct
 * password, and expires after 5 minutes so an abandoned half-login can't
 * be completed by someone else who later gets hold of the browser.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';

use App\Core\TenantContext;

$pendingUserId = $_SESSION['pending_2fa_user_id'] ?? null;
$expiresAt = $_SESSION['pending_2fa_expires_at'] ?? 0;

if ($pendingUserId === null || time() > $expiresAt) {
    unset($_SESSION['pending_2fa_user_id'], $_SESSION['pending_2fa_expires_at'], $_SESSION['pending_2fa_remember']);
    redirect_to('/auth/login');
}

$tenant = TenantContext::current();
$errorMessage = flash_get('totp_error');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify your identity — <?= e($tenant->name()) ?></title>
    <link rel="stylesheet" href="/css/auth.css">
</head>
<body>
    <div class="auth-card">
        <div class="auth-brand">
            <div class="auth-brand-mark">S</div>
            <div class="auth-brand-name"><?= e($tenant->name()) ?></div>
        </div>

        <h1 class="auth-title">Two-factor verification</h1>
        <p class="auth-subtitle">Enter the 6-digit code from your authenticator app.</p>

        <?php if ($errorMessage !== null): ?>
            <div class="alert alert-error"><?= e($errorMessage) ?></div>
        <?php endif; ?>

        <form method="POST" action="/auth/verify_2fa" data-guard-resubmit novalidate>
            <?= csrf_field('verify_2fa') ?>

            <div class="form-group">
                <label for="totp_code">Authentication code</label>
                <input
                    type="text"
                    id="totp_code"
                    name="totp_code"
                    class="totp-input <?= validation_error('totp_code') !== '' ? 'field-error' : '' ?>"
                    inputmode="numeric"
                    pattern="[0-9]*"
                    maxlength="6"
                    autocomplete="one-time-code"
                    required
                    autofocus
                >
                <?php if (validation_error('totp_code') !== ''): ?>
                    <div class="field-error-message"><?= validation_error('totp_code') ?></div>
                <?php endif; ?>
            </div>

            <button type="submit" class="btn-primary" data-loading-text="Verifying…">Verify</button>
        </form>

        <div class="auth-footer-link">
            <a href="/auth/verify_2fa_backup_code">Use a backup code instead</a>
        </div>
    </div>

    <script src="/js/auth.js"></script>
</body>
</html>
