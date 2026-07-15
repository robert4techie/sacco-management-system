<?php

declare(strict_types=1);

/**
 * src/branches/list.php (GET /branches/list)
 *
 * A SACCO usually operates from more than one service point. Staff and members each
 * belong to a branch, and expenses and assets can be attributed to one.
 *
 * The staff and member counts here are what make a branch closable or not: the SACCO
 * refuses to deactivate a branch that still has people in it, because they would be
 * left pointing at an office that no longer operates.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Database;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();
require_permission('branches.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$branches = Database::scoped(
    "SELECT b.uuid, b.name, b.location, b.is_hq, b.status,
            (SELECT COUNT(*) FROM users u WHERE u.branch_id = b.id AND u.status = 'active') AS staff_count,
            (SELECT COUNT(*) FROM members m WHERE m.branch_id = b.id AND m.status = 'active') AS member_count
     FROM branches b
     WHERE b.{tenant_scope}
     ORDER BY b.is_hq DESC, b.name"
)->fetchAll();

$canManage = RoleChecker::hasPermission((int) SessionManager::roleId(), 'branches.manage');

$activeCount = 0;
foreach ($branches as $b) {
    if ($b['status'] === 'active') {
        $activeCount++;
    }
}

$pageTitle = 'Branches';
$activeNavItem = 'branches';
$successMessage = flash_get('branches_success');
$errorMessage = flash_get('branches_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/branches.css">

<main class="app-content br" id="main-content">

    <div class="br-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/></svg>
                Branches
            </h1>
            <p>The SACCO's service points. Staff and members each belong to one.</p>
        </div>
        <div class="br-pills">
            <div class="br-pill"><span class="n"><?= e((string) $activeCount) ?></span><span class="l">Active</span></div>
            <?php if ($canManage): ?>
                <a class="br-cta" href="/branches/create">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Add branch
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="br-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="br-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="br-card">
        <?php if ($branches === []): ?>
            <div class="br-empty">
                <p>No branches</p>
                <span>Every SACCO has at least a head office.</span>
            </div>
        <?php else: ?>
            <div class="br-wrap">
                <table class="br-table">
                    <thead>
                        <tr>
                            <th>Branch</th>
                            <th style="width:180px">Location</th>
                            <th style="width:80px;text-align:center;">Staff</th>
                            <th style="width:90px;text-align:center;">Members</th>
                            <th style="width:110px">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($branches as $b): ?>
                            <tr class="<?= $b['status'] !== 'active' ? 'br-row-dead' : '' ?>">
                                <td>
                                    <?php if ($canManage): ?>
                                        <a class="br-link" href="/branches/view?uuid=<?= e((string) $b['uuid']) ?>"><?= e((string) $b['name']) ?></a>
                                    <?php else: ?>
                                        <span style="font-weight:700;"><?= e((string) $b['name']) ?></span>
                                    <?php endif; ?>
                                    <?php if ((int) $b['is_hq'] === 1): ?><span class="br-badge hq">HQ</span><?php endif; ?>
                                </td>
                                <td class="br-muted"><?= e((string) ($b['location'] ?: '—')) ?></td>
                                <td class="br-num"><?= e((string) $b['staff_count']) ?></td>
                                <td class="br-num"><?= e((string) $b['member_count']) ?></td>
                                <td>
                                    <span class="br-badge <?= $b['status'] === 'active' ? 'active' : 'inactive' ?>">
                                        <?= e((string) $b['status']) ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
