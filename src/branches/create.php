<?php

declare(strict_types=1);

/**
 * src/branches/create.php (GET /branches/create) — open a new service point.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\TenantContext;

require_login();
require_permission('branches.manage');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$pageTitle = 'Add branch';
$activeNavItem = 'branches';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/branches.css">

<main class="app-content br" id="main-content">

    <a href="/branches/list" class="br-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to branches
    </a>

    <div class="br-head">
        <div>
            <h1>Add branch</h1>
            <p>A new service point. Staff and members can then be based there.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="br-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <form method="POST" action="/branches/create" data-guard-resubmit novalidate>
        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('branches.create')) ?>">

        <div class="br-card">
            <div class="br-body">
                <div class="hfld">
                    <label for="name">Branch name</label>
                    <input type="text" id="name" name="name" value="<?= old('name') ?>"
                           maxlength="150" required autocomplete="off" placeholder="e.g. Butemba">
                    <div class="hint">Must be unique within this SACCO — two branches with the same name means nobody can tell which transactions belong to which.</div>
                    <?php if (validation_error('name') !== ''): ?>
                        <div class="field-error-message"><?= validation_error('name') ?></div>
                    <?php endif; ?>
                </div>

                <div class="hfld">
                    <label for="location">Location <span class="br-muted" style="font-weight:400;">(optional)</span></label>
                    <input type="text" id="location" name="location" value="<?= old('location') ?>"
                           maxlength="255" autocomplete="off" placeholder="e.g. Butemba Town Council, Kyankwanzi">
                    <?php if (validation_error('location') !== ''): ?>
                        <div class="field-error-message"><?= validation_error('location') ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="br-body" style="border-top:1px solid var(--h-line);background:#f8fafb;">
                <div class="br-warn info" style="margin:0;">
                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span>
                        The branch opens active, and can be assigned to staff and members straight away. It can be
                        closed later &mdash; but only once nobody is assigned to it any more.
                    </span>
                </div>
            </div>
        </div>

        <button type="submit" class="hsubmit" style="max-width:220px;" data-loading-text="Creating…">Create branch</button>
    </form>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
