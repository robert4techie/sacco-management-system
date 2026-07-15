<?php

declare(strict_types=1);

/**
 * src/branches/view.php (GET /branches/view?uuid=…)
 *
 * A branch, with rename, relocate, and open/close.
 *
 * A branch cannot be closed while people are still assigned to it. That guard is
 * enforced in the action; this page just shows you who is in the way, so "move them
 * first" is an instruction you can actually follow rather than an error you have to
 * decode.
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
use App\Core\Uuid;

require_login();
require_permission('branches.manage');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$uuid = (string) ($_GET['uuid'] ?? '');
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$branch = Database::scoped(
    "SELECT id, uuid, name, location, is_hq, status FROM branches WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($branch === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$branchId = (int) $branch['id'];

// Database::raw, not scoped(): scoped() binds :__tenant_id into a {tenant_scope}
// placeholder, and this query has none — PDO then refuses to bind an undefined
// parameter and the page dies with HY093. Tenant scoped explicitly instead.
$counts = Database::raw(
    "SELECT
        (SELECT COUNT(*) FROM users u
          WHERE u.branch_id = :b1 AND u.tenant_id = :t1 AND u.status = 'active') AS staff,
        (SELECT COUNT(*) FROM members m
          WHERE m.branch_id = :b2 AND m.tenant_id = :t2 AND m.status = 'active') AS members",
    ['b1' => $branchId, 't1' => $tenant->id(), 'b2' => $branchId, 't2' => $tenant->id()]
)->fetch();

$staffCount = (int) $counts['staff'];
$memberCount = (int) $counts['members'];
$isHq = (int) $branch['is_hq'] === 1;
$isActive = $branch['status'] === 'active';
$hasPeople = $staffCount > 0 || $memberCount > 0;

$pageTitle = (string) $branch['name'];
$activeNavItem = 'branches';
$successMessage = flash_get('branches_success');
$errorMessage = flash_get('branches_error');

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
            <h1 style="margin:0;"><?= e((string) $branch['name']) ?></h1>
            <p style="margin-top:6px;">
                <?php if ($isHq): ?><span class="br-badge hq">HQ</span><?php endif; ?>
                <span class="br-badge <?= $isActive ? 'active' : 'inactive' ?>"><?= e((string) $branch['status']) ?></span>
            </p>
        </div>
        <div class="br-pills">
            <div class="br-pill"><span class="n"><?= e((string) $staffCount) ?></span><span class="l">Staff</span></div>
            <div class="br-pill"><span class="n"><?= e((string) $memberCount) ?></span><span class="l">Members</span></div>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="br-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="br-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="br-panel">
        <h3>Details</h3>
        <div class="in">
            <form method="POST" action="/branches/update">
                <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('branches.update')) ?>">
                <input type="hidden" name="uuid" value="<?= e((string) $branch['uuid']) ?>">

                <div class="hfld">
                    <label for="name">Name</label>
                    <input type="text" id="name" name="name" value="<?= e((string) $branch['name']) ?>" required maxlength="150" autocomplete="off">
                    <div class="hint">Must be unique within this SACCO — the database enforces it, not just this form.</div>
                </div>

                <div class="hfld">
                    <label for="location">Location</label>
                    <input type="text" id="location" name="location" value="<?= e((string) ($branch['location'] ?? '')) ?>" maxlength="255" autocomplete="off">
                </div>

                <button type="submit" class="hbtn hbtn-primary" style="margin-top:6px;">Save changes</button>
            </form>
        </div>
    </div>

    <?php if ($isHq): ?>
        <div class="br-warn info">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
            <span>This is the head office and cannot be closed. A SACCO must always have one.</span>
        </div>
    <?php else: ?>
        <div class="br-panel <?= $isActive ? 'danger' : '' ?>">
            <h3><?= $isActive ? 'Close this branch' : 'Reopen this branch' ?></h3>
            <div class="in">
                <?php if ($isActive && $hasPeople): ?>
                    <div class="br-warn stop">
                        <svg viewBox="0 0 24 24"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        <span>
                            <strong>This branch still has
                                <?php if ($staffCount > 0): ?><?= e((string) $staffCount) ?> staff<?php endif; ?>
                                <?php if ($staffCount > 0 && $memberCount > 0): ?> and <?php endif; ?>
                                <?php if ($memberCount > 0): ?><?= e((string) $memberCount) ?> members<?php endif; ?>
                                assigned to it.</strong>
                            Move them to another branch first. Closing it now would leave them pointing at an office that
                            no longer operates — nothing would break loudly, but every branch report from then on would
                            quietly omit them.
                        </span>
                    </div>
                <?php else: ?>
                    <p class="d">
                        <?php if ($isActive): ?>
                            A closed branch stays on record — nothing is deleted — but it can no longer be assigned to
                            staff or members. It has nobody attached, so it is safe to close.
                        <?php else: ?>
                            Makes this branch available for assignment again.
                        <?php endif; ?>
                    </p>
                <?php endif; ?>

                <form method="POST" action="/branches/toggle_status" data-guard-resubmit>
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('branches.toggle_status')) ?>">
                    <input type="hidden" name="uuid" value="<?= e((string) $branch['uuid']) ?>">
                    <input type="hidden" name="action" value="<?= $isActive ? 'deactivate' : 'activate' ?>">
                    <?php if ($isActive): ?>
                        <button type="submit" class="br-btn-danger" <?= $hasPeople ? 'disabled' : '' ?>>Close branch</button>
                    <?php else: ?>
                        <button type="submit" class="hbtn hbtn-primary">Reopen branch</button>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
