<?php

declare(strict_types=1);

/**
 * src/users/create.php (GET /users/create)
 *
 * Add a staff account. The administrator never chooses or sees the user's lasting
 * password: the system generates a temporary one, shows it exactly once, and forces
 * a change at first sign-in. So nobody — not even the admin who created the account —
 * knows the password the user ends up with. That matters when the audit trail says a
 * particular cashier posted a particular transaction.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\Database;
use App\Core\TenantContext;

require_login();
require_permission('users.create');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$roles = Database::scoped("SELECT id, name FROM roles WHERE {tenant_scope} ORDER BY name")->fetchAll();

// Only ACTIVE branches. Posting someone to a branch that has been closed would
// recreate the exact orphan the branches module now refuses to create.
$branches = Database::scoped(
    "SELECT id, name, is_hq FROM branches WHERE status = 'active' AND {tenant_scope} ORDER BY is_hq DESC, name"
)->fetchAll();

$pageTitle = 'Add user';
$activeNavItem = 'users';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/users.css">

<main class="app-content us" id="main-content">

    <a href="/users/list" class="us-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to users
    </a>

    <div class="us-head">
        <div>
            <h1>Add user</h1>
            <p>A temporary password is generated and shown once. They must change it when they first sign in.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="us-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <form method="POST" action="/users/create" data-guard-resubmit novalidate>
        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('users.create')) ?>">

        <div class="us-card">
            <div class="us-body">
                <div class="hfld">
                    <label for="full_name">Full name</label>
                    <input type="text" id="full_name" name="full_name" value="<?= old('full_name') ?>"
                           maxlength="150" required autocomplete="off"
                           class="<?= validation_error('full_name') !== '' ? 'field-error' : '' ?>">
                    <?php if (validation_error('full_name') !== ''): ?>
                        <div class="field-error-message"><?= validation_error('full_name') ?></div>
                    <?php endif; ?>
                </div>

                <div class="us-grid-2">
                    <div class="hfld">
                        <label for="email">Email</label>
                        <input type="email" id="email" name="email" value="<?= old('email') ?>"
                               maxlength="150" required autocomplete="off"
                               class="<?= validation_error('email') !== '' ? 'field-error' : '' ?>">
                        <div class="hint">This is how they sign in.</div>
                        <?php if (validation_error('email') !== ''): ?>
                            <div class="field-error-message"><?= validation_error('email') ?></div>
                        <?php endif; ?>
                    </div>

                    <div class="hfld">
                        <label for="phone">Phone <span class="us-muted" style="font-weight:400;">(optional)</span></label>
                        <input type="text" id="phone" name="phone" value="<?= old('phone') ?>" maxlength="30" autocomplete="off"
                               class="<?= validation_error('phone') !== '' ? 'field-error' : '' ?>">
                        <?php if (validation_error('phone') !== ''): ?>
                            <div class="field-error-message"><?= validation_error('phone') ?></div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="hfld">
                    <label for="branch_id">Branch</label>
                    <select id="branch_id" name="branch_id" required>
                        <option value="">Choose a branch…</option>
                        <?php foreach ($branches as $b): ?>
                            <option value="<?= e((string) $b['id']) ?>" <?= old('branch_id') === (string) $b['id'] ? 'selected' : '' ?>>
                                <?= e((string) $b['name']) ?><?= (int) $b['is_hq'] === 1 ? ' (HQ)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hint">Where this person is based. Until now there was nowhere to record this at all — staff were created with no branch, and the branch staff counts read zero forever.</div>
                    <?php if (validation_error('branch_id') !== ''): ?>
                        <div class="field-error-message"><?= validation_error('branch_id') ?></div>
                    <?php endif; ?>
                </div>

                <div class="hfld">
                    <label for="role_id">Role</label>
                    <select id="role_id" name="role_id" required>
                        <option value="">Choose a role…</option>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= e((string) $r['id']) ?>" <?= old('role_id') === (string) $r['id'] ? 'selected' : '' ?>>
                                <?= e(ucwords(str_replace('_', ' ', (string) $r['name']))) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hint">Give the narrowest role that lets them do their job. It can be changed later, and takes effect instantly.</div>
                    <?php if (validation_error('role_id') !== ''): ?>
                        <div class="field-error-message"><?= validation_error('role_id') ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <button type="submit" class="hsubmit" style="max-width:220px;" data-loading-text="Creating…">Create user</button>
    </form>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
