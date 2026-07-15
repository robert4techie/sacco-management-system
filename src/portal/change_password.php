<?php

declare(strict_types=1);

/**
 * src/portal/change_password.php (GET /portal/change_password)
 *
 * Lets a member change their portal password. Also serves as the forced
 * first-login change screen (when portal_must_change_password is set the
 * router keeps them here). Reachable only with a member session.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\Csrf;
use App\Core\MemberAuth;
use App\Core\PasswordPolicy;
use App\Core\TenantContext;

require_member_login();

$tenant = TenantContext::current();
$member = load_current_member();
$mustChange = MemberAuth::mustChangePassword();

$pageTitle = 'Change password';
$activePortalNav = 'profile';
$error = flash_get('portal_pw_error');
$success = flash_get('portal_pw_success');

require __DIR__ . '/../../includes/layouts/portal_header.php';
?>
    <h1 class="page-title">Change password</h1>
    <p class="page-sub"><?= $mustChange ? 'Please set a new password to continue.' : 'Update your portal password.' ?></p>

    <?php if ($mustChange): ?>
        <div class="alert alert-info" style="max-width: 460px;">For your security, you must change the temporary password before using the portal.</div>
    <?php endif; ?>
    <?php if ($error !== null): ?><div class="alert alert-error" style="max-width: 460px;"><?= e($error) ?></div><?php endif; ?>
    <?php if ($success !== null): ?><div class="alert alert-info" style="max-width: 460px;"><?= e($success) ?></div><?php endif; ?>

    <div class="card" style="max-width: 460px;">
        <form method="POST" action="/portal/change_password" novalidate>
            <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('portal.change_password')) ?>">
            <div style="margin-bottom: 16px;">
                <label style="display:block; font-size:13.5px; font-weight:600; margin-bottom:5px;" for="current_password">Current password</label>
                <input type="password" id="current_password" name="current_password" autocomplete="current-password" style="width:100%; padding:11px 12px; border:1.5px solid var(--border); border-radius:8px; font-size:15px;">
            </div>
            <div style="margin-bottom: 16px;">
                <label style="display:block; font-size:13.5px; font-weight:600; margin-bottom:5px;" for="new_password">New password</label>
                <input type="password" id="new_password" name="new_password" autocomplete="new-password" style="width:100%; padding:11px 12px; border:1.5px solid var(--border); border-radius:8px; font-size:15px;">
                <div style="font-size:12.5px; color:var(--muted); margin-top:5px;">At least <?= e((string) PasswordPolicy::minLength()) ?> characters.</div>
            </div>
            <div style="margin-bottom: 20px;">
                <label style="display:block; font-size:13.5px; font-weight:600; margin-bottom:5px;" for="confirm_password">Confirm new password</label>
                <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" style="width:100%; padding:11px 12px; border:1.5px solid var(--border); border-radius:8px; font-size:15px;">
            </div>
            <button type="submit" style="padding:12px 22px; background:var(--brand); color:#fff; border:none; border-radius:9px; font-size:15px; font-weight:600; cursor:pointer;">Update password</button>
        </form>
    </div>
<?php require __DIR__ . '/../../includes/layouts/portal_footer.php'; ?>
