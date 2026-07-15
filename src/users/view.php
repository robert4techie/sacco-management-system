<?php

declare(strict_types=1);

/**
 * src/users/view.php (GET /users/view?uuid=…)
 *
 * One staff account, with the controls that govern their access.
 *
 * The page hides controls that would fail, but every guard is enforced again in the
 * action — hiding a button is a courtesy, not a security measure. Anyone can POST.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\AdminGuard;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('users.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$uuid = (string) ($_GET['uuid'] ?? '');
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$user = Database::scoped(
    "SELECT u.id, u.uuid, u.full_name, u.email, u.phone, u.status, u.must_change_password,
            u.last_login_at, u.created_at, u.role_id, u.branch_id,
            r.name AS role_name, b.name AS branch_name
     FROM users u
     JOIN roles r ON r.id = u.role_id
     LEFT JOIN branches b ON b.id = u.branch_id
     WHERE u.uuid = :uuid AND u.{tenant_scope}",
    ['uuid' => $uuid]
)->fetch();

if ($user === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$roles = Database::scoped("SELECT id, name FROM roles WHERE {tenant_scope} ORDER BY name")->fetchAll();

$branches = Database::scoped(
    "SELECT id, name, is_hq FROM branches WHERE status = 'active' AND {tenant_scope} ORDER BY is_hq DESC, name"
)->fetchAll();

$canManage = RoleChecker::hasPermission((int) SessionManager::roleId(), 'users.manage');
$isSelf = (int) $user['id'] === (int) SessionManager::userId();
$isAdmin = RoleChecker::hasPermission((int) $user['role_id'], 'users.manage');
$adminCount = AdminGuard::count($tenant->id());
$isLastAdmin = $isAdmin && $user['status'] === 'active' && $adminCount <= 1;

$newCredentials = flash_get('users_reset_credentials');

$initial = mb_strtoupper(mb_substr((string) $user['full_name'], 0, 1));

$pageTitle = (string) $user['full_name'];
$activeNavItem = 'users';
$successMessage = flash_get('users_success');
$errorMessage = flash_get('users_error');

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
        <div style="display:flex;align-items:center;gap:14px;">
            <span class="us-avatar" style="width:46px;height:46px;font-size:1rem;"><?= e($initial) ?></span>
            <div>
                <h1 style="margin:0;"><?= e((string) $user['full_name']) ?></h1>
                <p style="margin-top:5px;">
                    <span class="us-badge <?= e((string) $user['status']) ?>"><?= e((string) $user['status']) ?></span>
                    <?php if ($isAdmin): ?><span class="us-badge admin">administrator</span><?php endif; ?>
                    <?php if ($isSelf): ?><span class="us-badge you">this is you</span><?php endif; ?>
                </p>
            </div>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="us-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="us-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <?php if (is_array($newCredentials) && isset($newCredentials['password'])): ?>
        <div class="us-panel">
            <h3>New temporary password</h3>
            <div class="in">
                <p class="d">
                    Shown <strong>once</strong>. Hand it to <?= e((string) $user['full_name']) ?> over a channel you trust —
                    in person, or a phone call. Not email, and not a group chat. They must change it when they sign in,
                    and any session they had open has already been ended.
                </p>
                <div class="us-secret"><?= e((string) $newCredentials['password']) ?></div>
            </div>
        </div>
    <?php endif; ?>

    <div class="us-card" style="margin-bottom:18px;">
        <table class="us-kv">
            <tr><td>Email</td><td><?= e((string) $user['email']) ?></td></tr>
            <tr><td>Phone</td><td><?= $user['phone'] ? e((string) $user['phone']) : '—' ?></td></tr>
            <tr><td>Role</td><td style="text-transform:capitalize;"><?= e(str_replace('_', ' ', (string) $user['role_name'])) ?></td></tr>
            <tr><td>Branch</td><td><?= $user['branch_name'] !== null ? e((string) $user['branch_name']) : '<span class="us-muted">Not assigned</span>' ?></td></tr>
            <tr><td>Last sign-in</td><td><?= $user['last_login_at'] ? e(date('d M Y, H:i', strtotime((string) $user['last_login_at']))) : 'Never' ?></td></tr>
            <tr><td>Created</td><td><?= e(date('d M Y', strtotime((string) $user['created_at']))) ?></td></tr>
        </table>
    </div>

    <?php if ($canManage && $isSelf): ?>
        <div class="us-warn info">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
            <span>
                You cannot change your own role, status, or password from here — that guard is what stops an
                administrator locking themselves out of the SACCO. Change your own password in your account settings.
            </span>
        </div>
    <?php elseif ($canManage): ?>

        <?php if ($isLastAdmin): ?>
            <div class="us-warn stop">
                <svg viewBox="0 0 24 24"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span>
                    <strong>This is the SACCO's only administrator.</strong> They cannot be suspended, or moved to a role
                    that cannot administer users — it would leave nobody able to create users, reset passwords, or restore
                    access, with no way back in short of a developer editing the database. Promote someone else first.
                </span>
            </div>
        <?php endif; ?>

        <div class="us-panel">
            <h3>Branch</h3>
            <div class="in">
                <p class="d">
                    Where this person is based. This also has to be changed <strong>before a branch can be
                    closed</strong> — the SACCO will not deactivate a branch that still has people in it.
                </p>
                <form method="POST" action="/users/update_branch" class="us-inline">
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('users.update_branch')) ?>">
                    <input type="hidden" name="uuid" value="<?= e((string) $user['uuid']) ?>">
                    <select name="branch_id" aria-label="Branch">
                        <?php foreach ($branches as $b): ?>
                            <option value="<?= e((string) $b['id']) ?>" <?= (int) $b['id'] === (int) $user['branch_id'] ? 'selected' : '' ?>>
                                <?= e((string) $b['name']) ?><?= (int) $b['is_hq'] === 1 ? ' (HQ)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="hbtn hbtn-primary">Move</button>
                </form>
            </div>
        </div>

        <div class="us-panel">
            <h3>Role</h3>
            <div class="in">
                <p class="d">
                    A role change takes effect on their <strong>very next click</strong> — they are not signed out, their
                    permissions are simply re-read from here on every request.
                </p>
                <form method="POST" action="/users/update_role" class="us-inline">
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('users.update_role')) ?>">
                    <input type="hidden" name="uuid" value="<?= e((string) $user['uuid']) ?>">
                    <select name="role_id" aria-label="Role">
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= e((string) $r['id']) ?>" <?= (int) $r['id'] === (int) $user['role_id'] ? 'selected' : '' ?>>
                                <?= e(ucwords(str_replace('_', ' ', (string) $r['name']))) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="hbtn hbtn-primary">Update role</button>
                </form>
            </div>
        </div>

        <div class="us-panel">
            <h3>Reset password</h3>
            <div class="in">
                <p class="d">
                    Generates a new temporary password, shown once. It also <strong>ends every session this user
                    currently has open</strong> — so if the account has been compromised, whoever is inside it is thrown
                    out immediately rather than carrying on undisturbed. Any login lockout is cleared too.
                </p>
                <form method="POST" action="/users/reset_password" data-guard-resubmit>
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('users.reset_password')) ?>">
                    <input type="hidden" name="uuid" value="<?= e((string) $user['uuid']) ?>">
                    <button type="submit" class="hbtn hbtn-outline" data-loading-text="Resetting…">Reset password</button>
                </form>
            </div>
        </div>

        <div class="us-panel <?= $user['status'] === 'active' ? 'danger' : '' ?>">
            <h3><?= $user['status'] === 'active' ? 'Suspend access' : 'Reactivate access' ?></h3>
            <div class="in">
                <p class="d">
                    <?php if ($user['status'] === 'active'): ?>
                        Suspension takes effect <strong>immediately</strong>: their open session ends on their next click,
                        and they cannot sign in again. Their records and history are kept — users are never deleted, so
                        the audit trail stays intact.
                    <?php else: ?>
                        Restores their ability to sign in, with the role shown above.
                    <?php endif; ?>
                </p>
                <form method="POST" action="/users/toggle_status" data-guard-resubmit>
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('users.toggle_status')) ?>">
                    <input type="hidden" name="uuid" value="<?= e((string) $user['uuid']) ?>">
                    <input type="hidden" name="action" value="<?= $user['status'] === 'active' ? 'suspend' : 'reactivate' ?>">
                    <?php if ($user['status'] === 'active'): ?>
                        <button type="submit" class="us-btn-danger" <?= $isLastAdmin ? 'disabled' : '' ?>>Suspend user</button>
                    <?php else: ?>
                        <button type="submit" class="hbtn hbtn-primary">Reactivate user</button>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
