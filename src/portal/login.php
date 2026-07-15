<?php

declare(strict_types=1);

/**
 * src/portal/login.php  (public route: GET /portal/login)
 *
 * Member sign-in for the self-service portal. Separate from staff login: a
 * member signs in with their member number or email. If already signed in,
 * bounce to the dashboard.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';

use App\Core\Csrf;
use App\Core\MemberAuth;
use App\Core\TenantContext;

$tenant = TenantContext::current();
if (MemberAuth::check($tenant->id())) {
    redirect_to('/portal/dashboard');
}

$saccoName = $tenant->name();
$error = flash_get('portal_login_error');
$old = flash_get('old_input') ?? [];
$csrfToken = Csrf::token('portal.login');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Member sign in · <?= e($saccoName) ?></title>
    <style>
        :root { --brand: #1f7a4d; --brand-dark: #155c39; --border: #d9ddd7; --muted: #6b7280; --bg: #f4f7f4; --text: #16201a; --danger: #b51d1d; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .box { width: 100%; max-width: 400px; }
        .brand { display: flex; align-items: center; gap: 10px; justify-content: center; margin-bottom: 22px; font-weight: 700; font-size: 18px; }
        .brand .dot { width: 34px; height: 34px; border-radius: 9px; background: var(--brand); }
        .card { background: #fff; border: 1px solid var(--border); border-radius: 14px; padding: 30px; }
        h1 { font-size: 20px; margin: 0 0 4px; }
        .sub { color: var(--muted); font-size: 14px; margin: 0 0 22px; }
        label { display: block; font-size: 13.5px; font-weight: 600; margin-bottom: 5px; }
        input { width: 100%; padding: 11px 12px; border: 1.5px solid var(--border); border-radius: 8px; font-size: 15px; font-family: inherit; margin-bottom: 16px; }
        input:focus { outline: none; border-color: var(--brand); }
        button { width: 100%; padding: 12px; background: var(--brand); color: #fff; border: none; border-radius: 9px; font-size: 15.5px; font-weight: 600; cursor: pointer; }
        button:hover { background: var(--brand-dark); }
        .alert { background: #fdeaea; border: 1px solid #f3c2c2; color: #8a1c1c; padding: 11px 13px; border-radius: 9px; font-size: 13.5px; margin-bottom: 18px; }
        .foot { text-align: center; color: var(--muted); font-size: 12.5px; margin-top: 18px; }
    </style>
</head>
<body>
    <div class="box">
        <div class="brand"><span class="dot"></span><?= e($saccoName) ?></div>
        <div class="card">
            <h1>Member sign in</h1>
            <p class="sub">Access your savings, loans, and shares.</p>
            <?php if ($error !== null): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
            <form method="POST" action="/portal/login" novalidate>
                <input type="hidden" name="_csrf_token" value="<?= e($csrfToken) ?>">
                <label for="identifier">Member number or email</label>
                <input type="text" id="identifier" name="identifier" value="<?= e((string) ($old['identifier'] ?? '')) ?>" autofocus autocomplete="username">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" autocomplete="current-password">
                <button type="submit">Sign in</button>
            </form>
        </div>
        <p class="foot">Don't have access yet? Contact <?= e($saccoName) ?> to enable your member portal.</p>
    </div>
</body>
</html>
