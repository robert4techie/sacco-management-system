<?php

declare(strict_types=1);

/**
 * src/users/list.php (GET /users/list)
 *
 * The staff directory. This module governs who can get into the system at all, so it
 * sits behind users.* permissions.
 *
 * The administrator count is shown deliberately. A SACCO running on exactly ONE
 * administrator is one forgotten password away from being locked out of its own
 * system, and nobody notices that until the day it happens.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\AdminGuard;
use App\Core\Database;
use App\Core\Paginator;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();
require_permission('users.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$validStatuses = ['active', 'suspended'];
$statusFilter = $_GET['status'] ?? '';
$statusFilter = in_array($statusFilter, $validStatuses, true) ? $statusFilter : null;

$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$conditions = ['u.{tenant_scope}'];
$params = [];
if ($statusFilter !== null) {
    $conditions[] = 'u.status = :status';
    $params['status'] = $statusFilter;
}
if ($search !== '') {
    $conditions[] = '(u.full_name LIKE :q_name OR u.email LIKE :q_mail)';
    $params['q_name'] = '%' . $search . '%';
    $params['q_mail'] = '%' . $search . '%';
}
$where = implode(' AND ', $conditions);

$totalCount = (int) Database::scoped("SELECT COUNT(*) AS c FROM users u WHERE {$where}", $params)->fetch()['c'];
$paginator = Paginator::fromRequest($totalCount, 20);

$users = Database::scoped(
    "SELECT u.uuid, u.full_name, u.email, u.status, u.last_login_at,
            u.must_change_password, u.role_id, r.name AS role_name
     FROM users u
     JOIN roles r ON r.id = u.role_id
     WHERE {$where}
     ORDER BY u.full_name
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

$canCreate = RoleChecker::hasPermission((int) SessionManager::roleId(), 'users.create');
$currentUserId = (int) SessionManager::userId();
$adminCount = AdminGuard::count($tenant->id());

$initials = static function (string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $first = mb_substr($parts[0] ?? '', 0, 1);
    $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

    return mb_strtoupper($first . $last);
};

$pageTitle = 'Users';
$activeNavItem = 'users';
$successMessage = flash_get('users_success');
$errorMessage = flash_get('users_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/users.css">

<main class="app-content us" id="main-content">

    <div class="us-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                Users
            </h1>
            <p>Who can sign in, and what they are allowed to do.</p>
        </div>
        <div class="us-pills">
            <div class="us-pill"><span class="n"><?= e((string) $totalCount) ?></span><span class="l">Accounts</span></div>
            <div class="us-pill"><span class="n"><?= e((string) $adminCount) ?></span><span class="l">Admins</span></div>
            <?php if ($canCreate): ?>
                <a class="us-cta" href="/users/create">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                    Add user
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="us-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="us-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <?php if ($adminCount <= 1): ?>
        <div class="us-warn">
            <svg viewBox="0 0 24 24"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            <span>
                <strong>This SACCO has only one administrator.</strong> If that person forgets their password or leaves,
                nobody can create users, reset passwords, or restore access — recovering would need a developer working
                directly on the database. Promote a second trusted person to an administrator role.
            </span>
        </div>
    <?php endif; ?>

    <div class="us-card">
        <form class="us-tools" method="GET" action="/users/list">
            <div class="us-tl">
                <div class="us-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search name or email…" autocomplete="off">
                </div>
                <select class="us-select" name="status" aria-label="Status">
                    <option value="">All statuses</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="suspended" <?= $statusFilter === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                </select>
                <button type="submit" class="hbtn hbtn-outline">Filter</button>
            </div>
            <div class="us-tr">
                <span class="us-count"><?= e((string) $totalCount) ?> account<?= $totalCount === 1 ? '' : 's' ?></span>
            </div>
        </form>

        <?php if ($users === []): ?>
            <div class="us-empty">
                <p>No users</p>
                <span>Nothing matches that filter.</span>
            </div>
        <?php else: ?>
            <div class="us-wrap">
                <table class="us-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th style="width:150px">Role</th>
                            <th style="width:150px">Status</th>
                            <th style="width:160px">Last sign-in</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $u): ?>
                            <?php $isAdmin = RoleChecker::hasPermission((int) $u['role_id'], 'users.manage'); ?>
                            <tr>
                                <td>
                                    <div class="us-person">
                                        <span class="us-avatar"><?= e($initials((string) $u['full_name'])) ?></span>
                                        <div>
                                            <a class="us-link" href="/users/view?uuid=<?= e((string) $u['uuid']) ?>"><?= e((string) $u['full_name']) ?></a>
                                            <div class="us-sub"><?= e((string) $u['email']) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="us-sub" style="color:var(--h-ink);font-weight:600;text-transform:capitalize;">
                                        <?= e(str_replace('_', ' ', (string) $u['role_name'])) ?>
                                    </div>
                                    <?php if ($isAdmin): ?><span class="us-badge admin">administrator</span><?php endif; ?>
                                </td>
                                <td>
                                    <span class="us-badge <?= e((string) $u['status']) ?>"><?= e((string) $u['status']) ?></span>
                                    <?php if ((int) $u['must_change_password'] === 1): ?>
                                        <span class="us-badge mustreset">must reset</span>
                                    <?php endif; ?>
                                </td>
                                <td class="us-muted" style="white-space:nowrap;">
                                    <?= $u['last_login_at'] !== null ? e(date('d M Y, H:i', strtotime((string) $u['last_login_at']))) : 'Never' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="us-pager">
                <span class="us-pager-info">Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?></span>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
