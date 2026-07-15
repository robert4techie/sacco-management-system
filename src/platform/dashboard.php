<?php

declare(strict_types=1);

/**
 * src/platform/dashboard.php
 *
 * Platform home: every SACCO on the system, with member/loan counts, plus a
 * form to create a new SACCO and a link into each tenant to impersonate a
 * user. This is cross-tenant by design — the one place queries are NOT
 * tenant-scoped, because the platform admin operates above all tenants.
 */

require_once __DIR__ . '/../../includes/platform_config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';

use App\Core\Csrf;
use App\Core\Database;
use App\Core\PlatformAuth;

$platformAdmin = PlatformAuth::current();
if ($platformAdmin === null) {
    PlatformAuth::logout();
    redirect_to('/platform/login');
}

// Cross-tenant: platform admins see all tenants. These use raw() (no tenant
// scope) deliberately — this is the intended cross-cutting view.
$tenants = Database::raw(
    "SELECT t.id, t.uuid, t.slug, t.name, t.status, t.created_at,
            (SELECT COUNT(*) FROM members m WHERE m.tenant_id = t.id) AS member_count,
            (SELECT COUNT(*) FROM loans l WHERE l.tenant_id = t.id) AS loan_count,
            (SELECT COUNT(*) FROM users u WHERE u.tenant_id = t.id) AS user_count
     FROM tenants t ORDER BY t.created_at DESC"
)->fetchAll();

$pageTitle = 'SACCOs';
$successMessage = flash_get('platform_success');
$errorMessage = flash_get('platform_error');

require __DIR__ . '/../../includes/layouts/platform_header.php';
?>
        <h1 class="page-title">SACCOs</h1>
        <p class="page-subtitle"><?= e((string) count($tenants)) ?> on the platform</p>

        <?php if ($successMessage !== null): ?><div class="alert alert-info" style="max-width: 760px;"><?= e($successMessage) ?></div><?php endif; ?>
        <?php if ($errorMessage !== null): ?><div class="alert alert-error" style="max-width: 760px;"><?= e($errorMessage) ?></div><?php endif; ?>

        <details style="margin-bottom: 24px; max-width: 760px;">
            <summary style="cursor: pointer; font-weight: 600; color: var(--color-primary-dark);">+ Create a new SACCO</summary>
            <div style="background: var(--color-surface); border: 1px solid var(--color-border); border-radius: 10px; padding: 20px; margin-top: 12px;">
                <form method="POST" action="/platform/create_tenant" data-guard-resubmit novalidate>
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('platform.create_tenant')) ?>">
                    <div class="form-group">
                        <label for="name">SACCO name</label>
                        <input type="text" id="name" name="name" value="<?= old('name') ?>" required
                               style="width:100%; padding:10px 12px; border:1.5px solid var(--color-border); border-radius:8px; font-family:var(--font-sans);">
                        <?php if (validation_error('name') !== ''): ?><div class="field-error-message"><?= validation_error('name') ?></div><?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label for="slug">Subdomain slug (lowercase, e.g. "kpas")</label>
                        <input type="text" id="slug" name="slug" value="<?= old('slug') ?>" required
                               style="width:100%; padding:10px 12px; border:1.5px solid var(--color-border); border-radius:8px; font-family:var(--font-sans);">
                        <?php if (validation_error('slug') !== ''): ?><div class="field-error-message"><?= validation_error('slug') ?></div><?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label for="admin_email">First admin email</label>
                        <input type="email" id="admin_email" name="admin_email" value="<?= old('admin_email') ?>" required
                               style="width:100%; padding:10px 12px; border:1.5px solid var(--color-border); border-radius:8px; font-family:var(--font-sans);">
                        <?php if (validation_error('admin_email') !== ''): ?><div class="field-error-message"><?= validation_error('admin_email') ?></div><?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label for="admin_name">First admin full name</label>
                        <input type="text" id="admin_name" name="admin_name" value="<?= old('admin_name') ?>" required
                               style="width:100%; padding:10px 12px; border:1.5px solid var(--color-border); border-radius:8px; font-family:var(--font-sans);">
                        <?php if (validation_error('admin_name') !== ''): ?><div class="field-error-message"><?= validation_error('admin_name') ?></div><?php endif; ?>
                    </div>
                    <p style="font-size:12.5px; color:var(--color-text-muted); margin:0 0 12px;">A temporary password will be generated and shown once after creation.</p>
                    <button type="submit" class="btn-primary" style="width:auto; padding:10px 22px;" data-loading-text="Creating…">Create SACCO</button>
                </form>
            </div>
        </details>

        <?php if ($tenants === []): ?>
            <div class="empty-state">No SACCOs yet. Create the first one above.</div>
        <?php else: ?>
            <table style="width:100%; border-collapse:collapse; background:var(--color-surface); border:1px solid var(--color-border); border-radius:10px; overflow:hidden; max-width:900px;">
                <thead>
                    <tr style="text-align:left; border-bottom:1px solid var(--color-border);">
                        <th style="padding:12px 16px; font-size:12.5px; color:var(--color-text-muted);">SACCO</th>
                        <th style="padding:12px 16px; font-size:12.5px; color:var(--color-text-muted);">Slug</th>
                        <th style="padding:12px 16px; font-size:12.5px; color:var(--color-text-muted); text-align:right;">Members</th>
                        <th style="padding:12px 16px; font-size:12.5px; color:var(--color-text-muted); text-align:right;">Loans</th>
                        <th style="padding:12px 16px; font-size:12.5px; color:var(--color-text-muted);">Status</th>
                        <th style="padding:12px 16px; font-size:12.5px; color:var(--color-text-muted);"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tenants as $t): ?>
                        <tr style="border-bottom:1px solid var(--color-border);">
                            <td style="padding:12px 16px; font-weight:600;"><?= e($t['name']) ?></td>
                            <td style="padding:12px 16px; color:var(--color-text-muted);"><?= e($t['slug']) ?></td>
                            <td style="padding:12px 16px; text-align:right; font-variant-numeric:tabular-nums;"><?= e((string) $t['member_count']) ?></td>
                            <td style="padding:12px 16px; text-align:right; font-variant-numeric:tabular-nums;"><?= e((string) $t['loan_count']) ?></td>
                            <td style="padding:12px 16px; text-transform:capitalize;"><?= e($t['status']) ?></td>
                            <td style="padding:12px 16px; text-align:right;">
                                <a href="/platform/impersonate?tenant=<?= e($t['uuid']) ?>" style="color:var(--color-primary); text-decoration:none; font-weight:600; font-size:13.5px;">Impersonate &rarr;</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
<?php require __DIR__ . '/../../includes/layouts/platform_footer.php'; ?>
