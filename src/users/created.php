<?php

declare(strict_types=1);

/**
 * src/users/created.php (GET /users/created)
 *
 * Shows the new user's temporary password EXACTLY ONCE.
 *
 * The plaintext lives only in a one-shot flash — it is never stored, never logged, and
 * reloading this page will not show it again. Only the Argon2id hash is persisted. If
 * the admin loses it before handing it over, the answer is to reset the password, not
 * to recover it: a system that can show you a password again is a system that stores
 * passwords it can read.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\TenantContext;

require_login();
require_permission('users.create');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$credentials = flash_get('users_new_credentials');
if (!is_array($credentials) || !isset($credentials['email'], $credentials['password'])) {
    // Direct visit, or already consumed. There is nothing to show, and nothing to
    // recover — by design.
    redirect_to('/users/list');
}

$pageTitle = 'User created';
$activeNavItem = 'users';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/users.css">

<main class="app-content us" id="main-content">

    <div class="us-head">
        <div>
            <h1>User created</h1>
            <p>Hand these to the user over a channel you trust. The password will not be shown again.</p>
        </div>
    </div>

    <div class="us-panel">
        <h3>Sign-in details</h3>
        <div class="in">
            <div style="margin-bottom:16px;">
                <div class="us-sub" style="margin-bottom:5px;">Email</div>
                <div style="font-size:.95rem;font-weight:700;"><?= e((string) $credentials['email']) ?></div>
            </div>
            <div>
                <div class="us-sub" style="margin-bottom:5px;">Temporary password</div>
                <div class="us-secret"><?= e((string) $credentials['password']) ?></div>
            </div>
        </div>
    </div>

    <div class="us-warn">
        <svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
        <span>
            Give this in person or by phone — <strong>not by email, and not in a group chat</strong>. It is only
            shown here, once: nothing in this system can retrieve it again, because only its hash is stored. If you lose
            it, reset the password and a new one is generated. The user must choose their own password when they first
            sign in, so from that moment nobody — including you — knows it.
        </span>
    </div>

    <div style="display:flex;gap:12px;align-items:center;">
        <a href="/users/list" class="hbtn hbtn-primary">Done</a>
        <a href="/users/create" class="hbtn hbtn-outline">Add another</a>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
