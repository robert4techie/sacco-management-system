<?php

declare(strict_types=1);

/**
 * includes/layouts/sidebar.php  (HOSPITAL-STYLE UI, CSP-COMPLIANT)
 *
 * Drop-in replacement. Contract unchanged: expects $activeNavItem (string key)
 * plus $tenant / $currentUser from header.php. Each item declares the
 * permission it needs; it renders only if the current role grants it (admins
 * with "*" see everything). A group renders only if it has at least one visible
 * item. Null-permission items are visible to everyone signed in.
 *
 * Single-item groups render as a flat link; multi-item groups render as a
 * COLLAPSIBLE accordion. Icons are inline SVG (no CDN / no Font Awesome) so the
 * strict CSP never blocks them. Behaviour comes from /js/app-shell.js (loaded
 * at the end), not an inline script.
 */

use App\Core\RoleChecker;
use App\Core\SessionManager;

/**
 * Inline SVG icon set (stroke-style, 24x24). Keyed by a short name. returns
 * an <svg> string. Kept here so the sidebar has no external icon dependency.
 */
$sc_icon = static function (string $name): string {
    $paths = [
        'gauge'      => '<path d="M12 15l3.5-3.5"/><path d="M3 12a9 9 0 1 1 18 0"/><circle cx="12" cy="12" r="1"/>',
        'users'      => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'handshake'  => '<path d="M20.42 4.58a5.4 5.4 0 0 0-7.65 0l-.77.78-.77-.78a5.4 5.4 0 0 0-7.65 0C1.46 6.7 1.33 10.28 4 13l8 8 8-8c2.67-2.72 2.54-6.3.42-8.42z"/>',
        'piggy'      => '<path d="M19 5c-1.5 0-2.8 1.4-3 2-3.5-1.5-11-.3-11 5 0 1.8 0 3 2 4.5V20h4v-2h3v2h4v-4c1-.5 1.7-1 2-2h2v-4h-2c0-1-.5-1.5-1-2V5z"/><path d="M2 9v1c0 1.1.9 2 2 2h1"/><circle cx="16" cy="10" r="0.5"/>',
        'pie'        => '<path d="M21.21 15.89A10 10 0 1 1 8 2.83"/><path d="M22 12A10 10 0 0 0 12 2v10z"/>',
        'loan'       => '<path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
        'transfer'   => '<polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/>',
        'book'       => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        'receipt'    => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1z"/><path d="M8 7h8M8 11h8M8 15h5"/>',
        'income'     => '<line x1="12" y1="20" x2="12" y2="10"/><polyline points="6 14 12 20 18 14"/><line x1="5" y1="4" x2="19" y2="4"/>',
        'building'   => '<path d="M3 21h18M5 21V7l8-4v18M19 21V11l-6-4"/><path d="M9 9v.01M9 12v.01M9 15v.01M9 18v.01"/>',
        'coins'      => '<circle cx="8" cy="8" r="6"/><path d="M18.09 10.37A6 6 0 1 1 10.34 18M7 6h1v4M16.71 13.88l.7.71-2.82 2.82"/>',
        'chart'      => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        'folder'     => '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
        'bell'       => '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
        'branch'     => '<line x1="6" y1="3" x2="6" y2="15"/><circle cx="18" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M18 9a9 9 0 0 1-9 9"/>',
        'usergear'   => '<path d="M9 21v-2a4 4 0 0 0-4-4H4M8.5 7a3.5 3.5 0 1 0 0 .01"/><circle cx="18" cy="15" r="3"/><path d="M18 11v1M18 18v1M21.5 13l-.9.5M15.4 16.5l-.9.5M21.5 17l-.9-.5M15.4 13.5l-.9-.5"/>',
        'gear'       => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'briefcase'  => '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>',
        'sack'       => '<path d="M7 2h10l-2 4H9L7 2z"/><path d="M9 6c-3 2-5 5-5 9a5 5 0 0 0 5 5h6a5 5 0 0 0 5-5c0-4-2-7-5-9"/>',
        'usersgear'  => '<path d="M9 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8" cy="7" r="4"/><circle cx="18" cy="15" r="3"/><path d="M18 11v1M18 18v1"/>',
        'circle'     => '<circle cx="12" cy="12" r="9"/>',
    ];
    $inner = $paths[$name] ?? $paths['circle'];
    return '<svg class="sc-ic" viewBox="0 0 24 24" aria-hidden="true">' . $inner . '</svg>';
};

$navGroups = [
    'Overview' => [
        'dashboard' => ['label' => 'Dashboard', 'href' => '/dashboard', 'perm' => null, 'icon' => 'gauge'],
    ],
    'Membership' => [
        'members' => ['label' => 'Members', 'href' => '/members/list', 'perm' => 'members.view', 'icon' => 'users'],
        'guarantors' => ['label' => 'Guarantors', 'href' => '/guarantors/list', 'perm' => 'guarantors.view', 'icon' => 'handshake'],
    ],
    'Operations' => [
        'savings' => ['label' => 'Savings', 'href' => '/savings/accounts', 'perm' => 'savings.view', 'icon' => 'piggy'],
        'shares' => ['label' => 'Shares', 'href' => '/shares/list', 'perm' => 'shares.view', 'icon' => 'pie'],
        'loans' => ['label' => 'Loans', 'href' => '/loans/list', 'perm' => 'loans.view', 'icon' => 'loan'],
        'repayments' => ['label' => 'Repayments', 'href' => '/repayments/list', 'perm' => 'repayments.view', 'icon' => 'transfer'],
        // Collecting a payment is the cashier's most frequent job, so it gets its
        // own entry rather than living behind a button on another page. Gated on
        // repayments.record, so staff who can only VIEW repayments never see it.
        'repayments_record' => ['label' => 'Record Repayment', 'href' => '/repayments/record', 'perm' => 'repayments.record', 'icon' => 'coins'],
    ],
    'Finance' => [
        'accounting' => ['label' => 'Accounting', 'href' => '/accounting/trial_balance', 'perm' => 'reports.financial', 'icon' => 'book'],
        'expenses' => ['label' => 'Expenses', 'href' => '/expenses/list', 'perm' => 'expenses.view', 'icon' => 'receipt'],
        'income' => ['label' => 'Income', 'href' => '/income/list', 'perm' => 'income.view', 'icon' => 'income'],
        'assets' => ['label' => 'Fixed Assets', 'href' => '/assets/list', 'perm' => 'assets.view', 'icon' => 'building'],
        'dividends' => ['label' => 'Dividends', 'href' => '/dividends/list', 'perm' => 'dividends.view', 'icon' => 'coins'],
    ],
    'Insights' => [
        'reports' => ['label' => 'Reports', 'href' => '/reports/overview', 'perm' => 'reports.view', 'icon' => 'chart'],
        'documents' => ['label' => 'Documents', 'href' => '/documents/list', 'perm' => 'documents.view', 'icon' => 'folder'],
        'notifications' => ['label' => 'Notifications', 'href' => '/notifications/queue', 'perm' => 'notifications.view', 'icon' => 'bell'],
    ],
    'Administration' => [
        'branches' => ['label' => 'Branches', 'href' => '/branches/list', 'perm' => 'branches.view', 'icon' => 'branch'],
        'users' => ['label' => 'Users', 'href' => '/users/list', 'perm' => 'users.view', 'icon' => 'usergear'],
        'tenants' => ['label' => 'SACCO Profile', 'href' => '/tenants/profile', 'perm' => 'settings.manage', 'icon' => 'building'],
        'settings' => ['label' => 'Settings', 'href' => '/settings/general', 'perm' => 'settings.manage', 'icon' => 'gear'],
    ],
];

$groupIcons = [
    'Overview' => 'gauge', 'Membership' => 'users', 'Operations' => 'briefcase',
    'Finance' => 'sack', 'Insights' => 'chart', 'Administration' => 'usersgear',
];

$navRoleId = (int) SessionManager::roleId();
$active = $activeNavItem ?? '';
$sbUserName = (string) ($currentUser['full_name'] ?? 'User');
$sbRoleLabel = ucwords(str_replace('_', ' ', (string) ($currentUser['role_name'] ?? '')));
$sbInitial = strtoupper(substr(trim($sbUserName) !== '' ? $sbUserName : 'U', 0, 1));
$sbTenantInitial = strtoupper(substr(trim($tenant->name()) !== '' ? $tenant->name() : 'S', 0, 1));

$canSee = static function (?string $perm) use ($navRoleId): bool {
    return $perm === null || RoleChecker::hasPermission($navRoleId, $perm);
};

$caretSvg = '<svg class="sc-ic" viewBox="0 0 24 24" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>';
?>
<nav class="sc-sidebar" id="sc-sidebar" role="navigation" aria-label="Main navigation">

    <div class="sc-sb-header">
        <span class="sc-sb-logo"><?= e($sbTenantInitial) ?></span>
        <span class="sc-sb-title"><?= e($tenant->name()) ?></span>
    </div>

    <div class="sc-nav-body">
        <?php foreach ($navGroups as $groupName => $items): ?>
            <?php
            $visibleItems = array_filter($items, static fn ($it) => $canSee($it['perm']));
            if ($visibleItems === []) {
                continue;
            }
            $isSingle = count($visibleItems) === 1;
            $groupSlug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $groupName));
            $groupActive = array_key_exists($active, $visibleItems);
            ?>
            <ul>
                <li class="sc-nav-glabel"><?= e($groupName) ?></li>

                <?php if ($isSingle): ?>
                    <?php $key = array_key_first($visibleItems); $item = $visibleItems[$key]; ?>
                    <li>
                        <a href="<?= e($item['href']) ?>"
                           class="sc-nav-link<?= $active === $key ? ' active' : '' ?>"
                           <?= $active === $key ? 'aria-current="page"' : '' ?>>
                            <?= $sc_icon($item['icon']) ?>
                            <span><?= e($item['label']) ?></span>
                        </a>
                    </li>
                <?php else: ?>
                    <li class="sc-has-submenu<?= $groupActive ? ' open' : '' ?>">
                        <a href="#<?= e($groupSlug) ?>"
                           class="sc-nav-link<?= $groupActive ? ' active' : '' ?>"
                           aria-expanded="<?= $groupActive ? 'true' : 'false' ?>"
                           aria-controls="sc-sub-<?= e($groupSlug) ?>">
                            <?= $sc_icon($groupIcons[$groupName] ?? 'circle') ?>
                            <span><?= e($groupName) ?></span>
                            <span class="sc-nav-caret"><?= $caretSvg ?></span>
                        </a>
                        <ul class="sc-submenu" id="sc-sub-<?= e($groupSlug) ?>">
                            <?php foreach ($visibleItems as $key => $item): ?>
                                <li>
                                    <a href="<?= e($item['href']) ?>"
                                       class="sc-nav-link<?= $active === $key ? ' active' : '' ?>"
                                       <?= $active === $key ? 'aria-current="page"' : '' ?>>
                                        <?= $sc_icon($item['icon']) ?>
                                        <span><?= e($item['label']) ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </li>
                <?php endif; ?>
            </ul>
        <?php endforeach; ?>
    </div>

    <div class="sc-sb-footer">
        <span class="sc-sb-ver">SACCO System</span>
        <form method="POST" action="/auth/logout" style="margin:0;">
            <input type="hidden" name="_csrf_token" value="<?= e(\App\Core\Csrf::token('logout')) ?>">
            <button type="submit" class="sc-sb-logout sc-logout-trigger" title="Sign out">
                <svg class="sc-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>
                <span>Sign out</span>
            </button>
        </form>
    </div>
</nav>

<!-- Sign-out confirmation modal -->
<div class="sc-logout-modal" id="sc-logout-modal" role="dialog" aria-modal="true" aria-labelledby="sc-modal-title">
    <div class="sc-modal-box">
        <div class="sc-modal-body">
            <div class="sc-modal-icon" aria-hidden="true">
                <svg class="sc-ic" viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            </div>
            <div class="sc-modal-text">
                <h3 id="sc-modal-title">Confirm sign out</h3>
                <p>Are you sure you want to sign out?</p>
                <p class="sc-modal-sub">Your session will be ended and you'll need to sign in again to get back into <?= e($tenant->name()) ?>.</p>
            </div>
        </div>
        <div class="sc-modal-footer">
            <button class="sc-btn sc-btn-cancel" id="sc-modal-cancel" type="button">Cancel</button>
            <button class="sc-btn sc-btn-danger" id="sc-modal-confirm" type="button">Yes, sign out</button>
        </div>
    </div>
</div>

<!-- Shell behaviour, served from our own origin (CSP script-src 'self'). -->
<script src="/js/app-shell.js"></script>