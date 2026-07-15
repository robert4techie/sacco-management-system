<?php

declare(strict_types=1);

/**
 * includes/layouts/header.php  (HOSPITAL-STYLE UI, CSP-COMPLIANT)
 *
 * Drop-in replacement. Contract unchanged: expects $tenant (TenantContext) and
 * $currentUser (array with full_name, role_name) already set by the including
 * page. Renders the fixed top bar + collapsible sidebar shell and opens
 * .app-body; footer.php closes it.
 *
 * Respects the app's strict Content-Security-Policy (script-src 'self',
 * style-src 'self' 'unsafe-inline', font-src 'self'):
 *   - No external CDN. Icons are inline SVG; the hamburger is CSS.
 *   - The "Sen" font is SELF-HOSTED from /fonts/ (font-src 'self' allows it).
 *   - Behaviour is loaded from /js/app-shell.js (script-src 'self'), not inline.
 *
 * The sidebar is a COLLAPSIBLE DRAWER: hidden by default, opened by the
 * hamburger, closed by the overlay/Escape/outside-click. Page content uses the
 * full width until the menu is opened.
 */

use App\Core\Csrf;
use App\Core\ImpersonationService;
use App\Core\RoleChecker;
use App\Core\SessionManager;

$impersonation = ImpersonationService::current();

$userName = (string) ($currentUser['full_name'] ?? 'User');
$roleLabel = ucwords(str_replace('_', ' ', (string) ($currentUser['role_name'] ?? '')));
$userInitial = strtoupper(substr(trim($userName) !== '' ? $userName : 'U', 0, 1));

try {
    $canManageSettings = RoleChecker::hasPermission((int) SessionManager::roleId(), 'settings.manage');
} catch (\Throwable) {
    $canManageSettings = false;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($pageTitle ?? 'Dashboard') ?> — <?= e($tenant->name()) ?></title>
    <meta name="theme-color" content="#16a34a">
    <link rel="stylesheet" href="/css/app.css">

<style>
/* Self-hosted Sen (variable weight 400-800, OFL). Served from our own origin
   so the strict font-src 'self' CSP allows it — Google Fonts would be blocked. */
@font-face {
    font-family:'Sen';
    src:url('/fonts/Sen-Variable.woff2') format('woff2-variations'),
        url('/fonts/Sen-Variable.woff2') format('woff2');
    font-weight:400 800;
    font-style:normal;
    font-display:swap;
}
:root {
    --sc-primary:#16a34a; --sc-primary-dk:#15803d; --sc-primary-lt:rgba(22,163,74,.10);
    --sc-danger:#dc2626; --sc-warn:#f59e0b; --sc-text:#1a1a2e; --sc-muted:#6b7280;
    --sc-bg:#ffffff; --sc-page:#f0fdf4; --sc-border:rgba(0,0,0,.08); --sc-shadow:0 2px 12px rgba(0,0,0,.09);
    --sc-sidebar-w:270px; --sc-topbar-h:60px; --sc-trans:all .3s ease;
    --font-stack:'Sen',"Segoe UI",system-ui,-apple-system,Roboto,Helvetica,Arial,sans-serif;
}
*, *::before, *::after { box-sizing:border-box; }
body { font-family:var(--font-stack); background:var(--sc-page); color:var(--sc-text); margin:0; }
.skip-link { position:absolute; top:-48px; left:8px; background:var(--sc-primary); color:#fff; padding:7px 14px; border-radius:4px; text-decoration:none; z-index:99999; transition:top .2s; }
.skip-link:focus { top:8px; }

/* SVG icon sizing */
.sc-ic { width:18px; height:18px; flex-shrink:0; display:inline-block; vertical-align:middle; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }

/* Overlay */
.sc-overlay { position:fixed; inset:0; background:rgba(0,0,0,.48); opacity:0; visibility:hidden; transition:var(--sc-trans); z-index:998; }
.sc-overlay.active { opacity:1; visibility:visible; }

/* Topbar (full width — the drawer overlays content, doesn't push it) */
.sc-topbar { position:fixed; top:0; left:0; width:100%; height:var(--sc-topbar-h); background:var(--sc-bg); display:flex; align-items:center; justify-content:space-between; padding:0 18px; box-shadow:var(--sc-shadow); z-index:100; }
.sc-topbar-left  { display:flex; align-items:center; gap:12px; }
.sc-topbar-right { display:flex; align-items:center; gap:10px; }

/* Hamburger — always visible, drawn in CSS (no icon font) */
.sc-hamburger { background:none; border:none; cursor:pointer; width:40px; height:40px; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:4px; border-radius:9px; transition:var(--sc-trans); padding:0; flex-shrink:0; }
.sc-hamburger span { display:block; width:20px; height:2px; background:var(--sc-primary); border-radius:2px; transition:var(--sc-trans); }
.sc-hamburger:hover { background:var(--sc-primary-lt); }
.sc-hamburger:focus-visible { outline:2px solid var(--sc-primary); outline-offset:2px; }
/* Animate to an X when the drawer is open */
body.sc-nav-open .sc-hamburger span:nth-child(1) { transform:translateY(6px) rotate(45deg); }
body.sc-nav-open .sc-hamburger span:nth-child(2) { opacity:0; }
body.sc-nav-open .sc-hamburger span:nth-child(3) { transform:translateY(-6px) rotate(-45deg); }

.sc-brand { display:flex; align-items:center; gap:9px; text-decoration:none; font-size:17px; font-weight:700; color:var(--sc-primary); }
.sc-brand:hover { color:var(--sc-primary-dk); }

/* Avatar */
.sc-avatar { width:34px; height:34px; border-radius:50%; background:var(--sc-primary); color:#fff; display:inline-flex; align-items:center; justify-content:center; font-weight:700; font-size:.88rem; flex-shrink:0; line-height:1; }
.sc-avatar-lg { width:42px; height:42px; font-size:1.05rem; }

/* User menu (header) */
.sc-user-menu { position:relative; }
.sc-user-trigger { display:flex; align-items:center; gap:9px; background:none; border:none; cursor:pointer; padding:5px 8px; border-radius:8px; transition:var(--sc-trans); font-family:inherit; }
.sc-user-trigger:hover { background:rgba(0,0,0,.05); }
.sc-user-info { display:none; text-align:left; }
@media (min-width:600px) { .sc-user-info { display:block; } }
.sc-user-name { display:block; font-size:.84rem; font-weight:600; color:var(--sc-text); line-height:1.2; }
.sc-user-role { display:block; font-size:.71rem; color:var(--sc-muted); text-transform:capitalize; }
.sc-chevron { transition:transform .25s; color:var(--sc-muted); display:inline-flex; }
.sc-chevron.open { transform:rotate(180deg); }
.sc-user-dropdown { display:none; position:absolute; top:calc(100% + 8px); right:0; min-width:236px; background:#fff; border:1px solid var(--sc-border); border-radius:9px; box-shadow:0 6px 28px rgba(0,0,0,.15); padding:6px 0; z-index:200; }
.sc-user-dropdown.open { display:block; }
.sc-dd-header { display:flex; align-items:center; gap:10px; padding:.75rem 1rem .65rem; border-bottom:1px solid var(--sc-border); margin-bottom:4px; }
.sc-dd-name { font-size:.875rem; font-weight:700; color:var(--sc-text); line-height:1.3; }
.sc-dd-role { font-size:.72rem; color:var(--sc-muted); text-transform:capitalize; }
.sc-user-dropdown a, .sc-user-dropdown button.sc-dd-item { display:flex; align-items:center; gap:10px; width:100%; padding:9px 16px; font-size:.84rem; color:#374151; text-decoration:none; transition:background .15s; background:none; border:none; cursor:pointer; font-family:inherit; text-align:left; }
.sc-user-dropdown a:hover, .sc-user-dropdown button.sc-dd-item:hover { background:#f5f7fa; color:#111; }
.sc-dd-divider { height:1px; background:var(--sc-border); margin:6px 0; }
.sc-logout-link { color:var(--sc-danger) !important; }
.sc-logout-link:hover { background:#fef2f2 !important; }

/* Sidebar drawer — hidden by default, slides in on toggle */
.sc-sidebar { width:var(--sc-sidebar-w); height:100vh; background:var(--sc-bg); box-shadow:2px 0 22px rgba(0,0,0,.12); position:fixed; top:0; left:calc(-1 * var(--sc-sidebar-w) - 8px); transition:left .3s cubic-bezier(.4,0,.2,1); z-index:999; overflow-y:auto; display:flex; flex-direction:column; }
.sc-sidebar.active { left:0; }
.sc-sb-header { display:flex; align-items:center; gap:10px; padding:0 20px; height:var(--sc-topbar-h); border-bottom:1px solid var(--sc-border); flex-shrink:0; }
.sc-sb-logo { width:32px; height:32px; border-radius:8px; background:var(--sc-primary); color:#fff; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:15px; flex-shrink:0; }
.sc-sb-title { font-size:16px; font-weight:700; color:var(--sc-primary); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.sc-nav-body { flex:1; overflow-y:auto; padding:10px 0; }
.sc-nav-body::-webkit-scrollbar { width:4px; }
.sc-nav-body::-webkit-scrollbar-thumb { background:rgba(0,0,0,.12); border-radius:3px; }
.sc-nav-body ul { list-style:none; margin:0; padding:0; }
.sc-nav-glabel { font-size:10.5px; text-transform:uppercase; letter-spacing:.6px; color:var(--sc-muted); font-weight:700; padding:14px 20px 3px; user-select:none; }
.sc-nav-link { display:flex; align-items:center; gap:11px; padding:10px 20px; color:var(--sc-text); text-decoration:none; font-size:13.5px; transition:var(--sc-trans); border-radius:0 30px 30px 0; margin-right:14px; cursor:pointer; }
.sc-nav-link:hover, .sc-nav-link.active { background:var(--sc-primary-lt); color:var(--sc-primary); }
.sc-nav-link:hover .sc-ic, .sc-nav-link.active .sc-ic { color:var(--sc-primary); }
.sc-nav-caret { margin-left:auto; transition:transform .3s; display:inline-flex; }
.sc-nav-caret .sc-ic { width:14px; height:14px; }

/* Collapsible submenu */
.sc-has-submenu .sc-submenu { max-height:0; overflow:hidden; transition:max-height .35s ease; list-style:none; margin:0; padding:0; }
.sc-has-submenu.open .sc-submenu { max-height:900px; }
.sc-has-submenu.open .sc-nav-caret { transform:rotate(180deg); }
.sc-submenu .sc-nav-link { padding:9px 20px 9px 50px; font-size:13px; color:var(--sc-muted); }
.sc-submenu .sc-nav-link:hover, .sc-submenu .sc-nav-link.active { color:var(--sc-primary); background:rgba(22,163,74,.08); }

/* Sidebar footer */
.sc-sb-footer { padding:14px 20px; border-top:1px solid var(--sc-border); flex-shrink:0; display:flex; align-items:center; justify-content:space-between; gap:10px; }
.sc-sb-ver { font-size:.7rem; color:var(--sc-muted); }
.sc-sb-logout { display:flex; align-items:center; gap:8px; padding:8px 14px; background:rgba(220,38,38,.08); color:var(--sc-danger) !important; border:none; border-radius:6px; text-decoration:none; font-size:13px; cursor:pointer; font-family:inherit; transition:var(--sc-trans); }
.sc-sb-logout:hover { background:var(--sc-danger); color:#fff !important; }

/* Content area — full width; the drawer overlays content, never pushes it.
   NOTE: app.css still carries `.app-content { margin-left: var(--sidebar-width) }`
   from the old always-docked sidebar. That would leave a permanent empty gutter
   now that the sidebar is a collapsible drawer, so it is explicitly reset here. */
.app-body { padding-top:var(--sc-topbar-h); display:block; }
.app-content, .sc-main {
    margin-left:0 !important;
    width:100%;
    max-width:100%;
    padding:24px 26px;
    min-height:calc(100vh - var(--sc-topbar-h));
}
.sc-imp-banner { position:fixed; top:var(--sc-topbar-h); left:0; width:100%; background:#8a1d1d; color:#fff; padding:9px 20px; display:flex; align-items:center; justify-content:space-between; gap:12px; font-size:13px; z-index:99; }

/* Logout modal */
.sc-logout-modal { display:none; position:fixed; z-index:10001; inset:0; align-items:center; justify-content:center; }
.sc-logout-modal.open { display:flex; }
.sc-modal-box { background:#fff; border-radius:11px; width:92%; max-width:460px; box-shadow:0 10px 40px rgba(0,0,0,.24); overflow:hidden; }
.sc-modal-body { padding:28px 28px 20px; display:flex; align-items:flex-start; gap:18px; }
.sc-modal-icon { width:46px; height:46px; background:#fff3cd; border-radius:50%; display:flex; align-items:center; justify-content:center; flex-shrink:0; color:var(--sc-warn); }
.sc-modal-icon .sc-ic { width:22px; height:22px; }
.sc-modal-text h3 { font-size:18px; font-weight:700; color:#111; margin:0 0 6px; }
.sc-modal-text p { margin:0; font-size:13.5px; color:#555; line-height:1.6; }
.sc-modal-sub { font-size:12.5px !important; color:#999 !important; margin-top:5px !important; }
.sc-modal-footer { padding:14px 28px 18px; display:flex; justify-content:flex-end; gap:10px; background:#f8f9fa; border-top:1px solid #e9ecef; }
.sc-btn { font-family:inherit; padding:9px 24px; border-radius:6px; font-size:13.5px; font-weight:600; cursor:pointer; border:none; transition:all .25s; }
.sc-btn-cancel { background:#fff; border:1px solid #ddd !important; color:#555; }
.sc-btn-cancel:hover { background:#f1f5f9; border-color:#bbb !important; }
.sc-btn-danger { background:var(--sc-danger); color:#fff; }
.sc-btn-danger:hover { background:#b91c1c; box-shadow:0 2px 8px rgba(220,38,38,.35); }

@media (max-width:540px) { .sc-sidebar { width:86%; left:-100%; } .sc-sidebar.active { left:0; } }
</style>
</head>
<body>
<a href="#main-content" class="skip-link">Skip to main content</a>
<div class="sc-overlay" id="sc-overlay" aria-hidden="true"></div>

<header class="sc-topbar" role="banner">
    <div class="sc-topbar-left">
        <button class="sc-hamburger" id="sc-hamburger" aria-label="Toggle navigation" aria-expanded="false" aria-controls="sc-sidebar">
            <span></span><span></span><span></span>
        </button>
        <a href="/dashboard" class="sc-brand"><?= e($tenant->name()) ?></a>
    </div>
    <div class="sc-topbar-right">
        <div class="sc-user-menu" id="sc-user-menu">
            <button class="sc-user-trigger" id="sc-user-btn" aria-haspopup="true" aria-expanded="false">
                <span class="sc-avatar" aria-hidden="true"><?= e($userInitial) ?></span>
                <div class="sc-user-info">
                    <span class="sc-user-name"><?= e($userName) ?></span>
                    <span class="sc-user-role"><?= e($roleLabel) ?></span>
                </div>
                <span class="sc-chevron" id="sc-user-chevron" aria-hidden="true">
                    <svg class="sc-ic" viewBox="0 0 24 24"><polyline points="6 9 12 15 18 9"></polyline></svg>
                </span>
            </button>
            <div class="sc-user-dropdown" id="sc-user-dropdown" role="menu" aria-label="User menu">
                <div class="sc-dd-header">
                    <span class="sc-avatar sc-avatar-lg" aria-hidden="true"><?= e($userInitial) ?></span>
                    <div>
                        <div class="sc-dd-name"><?= e($userName) ?></div>
                        <div class="sc-dd-role"><?= e($roleLabel) ?></div>
                    </div>
                </div>
                <a role="menuitem" href="/auth/change_password">
                    <svg class="sc-ic" viewBox="0 0 24 24"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"></path></svg>
                    Change Password
                </a>
                <?php if ($canManageSettings): ?>
                    <a role="menuitem" href="/tenants/profile">
                        <svg class="sc-ic" viewBox="0 0 24 24"><path d="M3 21h18M5 21V7l8-4v18M19 21V11l-6-4"></path></svg>
                        SACCO Profile
                    </a>
                    <a role="menuitem" href="/settings/general">
                        <svg class="sc-ic" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                        Settings
                    </a>
                <?php endif; ?>
                <div class="sc-dd-divider" role="separator"></div>
                <form method="POST" action="/auth/logout" style="margin:0;">
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('logout')) ?>">
                    <button type="submit" role="menuitem" class="sc-dd-item sc-logout-link sc-logout-trigger">
                        <svg class="sc-ic" viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"></path></svg>
                        Sign out
                    </button>
                </form>
            </div>
        </div>
    </div>
</header>

<?php if ($impersonation !== null): ?>
    <div class="sc-imp-banner">
        <span>
            <strong>Impersonating</strong> <?= e($impersonation['impersonated_user_name'] ?? '') ?>
            in <?= e($impersonation['tenant_name'] ?? $tenant->name()) ?>. Everything you do is recorded against you and auto-expires after 30 minutes.
        </span>
        <form method="POST" action="/auth/stop_impersonation" style="margin:0;">
            <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('auth.stop_impersonation')) ?>">
            <button type="submit" style="background:#fff; color:#8a1d1d; border:none; border-radius:6px; padding:6px 14px; font-weight:700; cursor:pointer; font-family:inherit;">Exit impersonation</button>
        </form>
    </div>
<?php endif; ?>

<div class="app-body"<?= $impersonation !== null ? ' style="padding-top:calc(var(--sc-topbar-h) + 40px);"' : '' ?>>