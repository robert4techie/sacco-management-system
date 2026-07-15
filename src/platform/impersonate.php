<?php

declare(strict_types=1);

/**
 * src/platform/impersonate.php
 *
 * Picks which user (within a chosen SACCO) to impersonate. Reached from the
 * dashboard's per-tenant "Impersonate" link. Lists the tenant's users; a
 * captured reason is optional but encouraged for accountability.
 */

require_once __DIR__ . '/../../includes/platform_config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';

use App\Core\Csrf;
use App\Core\Database;
use App\Core\PlatformAuth;
use App\Core\Uuid;

$platformAdmin = PlatformAuth::current();
if ($platformAdmin === null) {
    PlatformAuth::logout();
    redirect_to('/platform/login');
}

$tenantUuid = $_GET['tenant'] ?? '';
if (!Uuid::isValid($tenantUuid)) {
    redirect_to('/platform/dashboard');
}

$tenant = Database::raw(
    'SELECT id, uuid, slug, name FROM tenants WHERE uuid = :uuid LIMIT 1',
    ['uuid' => $tenantUuid]
)->fetch();

if ($tenant === false) {
    flash_set('platform_error', 'SACCO not found.');
    redirect_to('/platform/dashboard');
}

$users = Database::raw(
    "SELECT u.uuid, u.full_name, u.email, u.status, r.name AS role_name
     FROM users u JOIN roles r ON r.id = u.role_id
     WHERE u.tenant_id = :tid ORDER BY r.name, u.full_name",
    ['tid' => $tenant['id']]
)->fetchAll();

$pageTitle = 'Impersonate — ' . $tenant['name'];
$errorMessage = flash_get('platform_error');

// Generate ONE token for this intent and reuse it across every row's form.
// Csrf::token() overwrites the stored token per intent on each call, so
// calling it once per row would leave only the last row's token valid.
// A single shared token is correct here: the page is one logical action
// surface, and the token is still one-time (consumed on first submit).
$impersonateToken = Csrf::token('platform.start_impersonation');

require __DIR__ . '/../../includes/layouts/platform_header.php';
?>
        <a href="/platform/dashboard" style="color: var(--color-text-muted); text-decoration: none; font-size: 13.5px;">&larr; Back to SACCOs</a>
        <h1 class="page-title" style="margin-top: 12px;">Impersonate a user</h1>
        <p class="page-subtitle"><?= e($tenant['name']) ?> (<?= e($tenant['slug']) ?>)</p>

        <div class="alert alert-error" style="max-width: 720px; background: #fdf3e6; color: #8a5a1d; border-color: #f0d9b8;">
            <strong>Heads up:</strong> impersonation gives you full access as the chosen user. Everything you do is recorded against you and the session, and auto-expires after 30 minutes.
        </div>

        <?php if ($errorMessage !== null): ?><div class="alert alert-error" style="max-width: 720px;"><?= e($errorMessage) ?></div><?php endif; ?>

        <?php if ($users === []): ?>
            <div class="empty-state">This SACCO has no users to impersonate.</div>
        <?php else: ?>
            <table style="width:100%; border-collapse:collapse; background:var(--color-surface); border:1px solid var(--color-border); border-radius:10px; overflow:hidden; max-width:820px;">
                <thead>
                    <tr style="text-align:left; border-bottom:1px solid var(--color-border);">
                        <th style="padding:12px 16px; font-size:12.5px; color:var(--color-text-muted);">Name</th>
                        <th style="padding:12px 16px; font-size:12.5px; color:var(--color-text-muted);">Role</th>
                        <th style="padding:12px 16px; font-size:12.5px; color:var(--color-text-muted);">Status</th>
                        <th style="padding:12px 16px; font-size:12.5px; color:var(--color-text-muted);"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <tr style="border-bottom:1px solid var(--color-border);">
                            <td style="padding:12px 16px;"><?= e($u['full_name']) ?><div style="font-size:12.5px; color:var(--color-text-muted);"><?= e($u['email']) ?></div></td>
                            <td style="padding:12px 16px; text-transform:capitalize;"><?= e(str_replace('_', ' ', $u['role_name'])) ?></td>
                            <td style="padding:12px 16px; text-transform:capitalize;"><?= e($u['status']) ?></td>
                            <td style="padding:12px 16px; text-align:right;">
                                <?php if ($u['status'] === 'active'): ?>
                                    <form method="POST" action="/platform/start_impersonation" style="display:flex; gap:8px; justify-content:flex-end; align-items:center;">
                                        <input type="hidden" name="_csrf_token" value="<?= e($impersonateToken) ?>">
                                        <input type="hidden" name="tenant_uuid" value="<?= e($tenant['uuid']) ?>">
                                        <input type="hidden" name="user_uuid" value="<?= e($u['uuid']) ?>">
                                        <input type="text" name="reason" placeholder="Reason (optional)" maxlength="255"
                                               style="padding:8px 10px; border:1.5px solid var(--color-border); border-radius:8px; font-family:var(--font-sans); font-size:13px;">
                                        <button type="submit" class="btn-primary" style="width:auto; padding:8px 16px;">Impersonate</button>
                                    </form>
                                <?php else: ?>
                                    <span style="color:var(--color-text-muted); font-size:13px;">Inactive</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
<?php require __DIR__ . '/../../includes/layouts/platform_footer.php'; ?>
