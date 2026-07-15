<?php

declare(strict_types=1);

/**
 * includes/layouts/portal_header.php
 *
 * Standalone member-portal chrome — deliberately distinct from the staff app
 * shell. Expects $pageTitle, $tenant, and (on authenticated pages) $member and
 * $activePortalNav. The top nav is member-facing (their own accounts only).
 */

use App\Core\MemberAuth;

$saccoName = $tenant->name();
$showNav = isset($member) && MemberAuth::memberId() !== null;

$navItems = [
    'dashboard' => ['label' => 'Overview', 'href' => '/portal/dashboard'],
    'savings' => ['label' => 'Savings', 'href' => '/portal/savings'],
    'loans' => ['label' => 'Loans', 'href' => '/portal/loans'],
    'shares' => ['label' => 'Shares', 'href' => '/portal/shares'],
    'documents' => ['label' => 'Documents', 'href' => '/portal/documents'],
    'profile' => ['label' => 'Profile', 'href' => '/portal/profile'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle ?? 'Member portal') ?> · <?= e($saccoName) ?></title>
    <style>
        :root { --brand: #1f7a4d; --brand-dark: #155c39; --brand-light: #e6f2ec; --border: #e2e6e0; --muted: #6b7280; --bg: #f4f7f4; --surface: #ffffff; --text: #16201a; --danger: #b51d1d; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); line-height: 1.5; }
        a { color: var(--brand); }
        .topbar { background: var(--surface); border-bottom: 1px solid var(--border); }
        .topbar-inner { max-width: 940px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; justify-content: space-between; height: 62px; }
        .brand { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 16px; }
        .brand .dot { width: 30px; height: 30px; border-radius: 8px; background: var(--brand); }
        .topnav { display: flex; gap: 4px; }
        .topnav a { text-decoration: none; color: var(--muted); font-size: 14px; font-weight: 500; padding: 8px 13px; border-radius: 8px; }
        .topnav a.active, .topnav a:hover { background: var(--brand-light); color: var(--brand-dark); }
        .userbox { display: flex; align-items: center; gap: 12px; font-size: 13.5px; color: var(--muted); }
        .userbox form { margin: 0; }
        .logout-btn { background: none; border: none; color: var(--muted); cursor: pointer; font-size: 13.5px; text-decoration: underline; padding: 0; }
        .content { max-width: 940px; margin: 0 auto; padding: 28px 20px 64px; }
        .page-title { font-size: 24px; margin: 0 0 4px; }
        .page-sub { color: var(--muted); margin: 0 0 24px; font-size: 14.5px; }
        .card { background: var(--surface); border: 1px solid var(--border); border-radius: 12px; padding: 22px; }
        .grid { display: grid; gap: 16px; }
        .alert { padding: 12px 15px; border-radius: 9px; font-size: 14px; margin-bottom: 18px; }
        .alert-info { background: var(--brand-light); color: var(--brand-dark); }
        .alert-error { background: #fdeaea; color: #8a1c1c; border: 1px solid #f3c2c2; }
        table.data { width: 100%; border-collapse: collapse; }
        table.data th { text-align: left; font-size: 12px; color: var(--muted); text-transform: uppercase; letter-spacing: 0.04em; padding: 10px 14px; border-bottom: 1px solid var(--border); }
        table.data td { padding: 12px 14px; border-bottom: 1px solid var(--border); font-size: 14px; }
        .num { font-variant-numeric: tabular-nums; text-align: right; }
        .pill { display: inline-block; padding: 3px 10px; border-radius: 20px; font-size: 12px; font-weight: 600; text-transform: capitalize; }
        .mobile-nav { display: none; }
        @media (max-width: 720px) {
            .topnav { display: none; }
            .mobile-nav { display: flex; overflow-x: auto; gap: 4px; background: var(--surface); border-bottom: 1px solid var(--border); padding: 8px 12px; }
            .mobile-nav a { white-space: nowrap; text-decoration: none; color: var(--muted); font-size: 13.5px; padding: 7px 12px; border-radius: 8px; }
            .mobile-nav a.active { background: var(--brand-light); color: var(--brand-dark); }
        }
    </style>
</head>
<body>
    <div class="topbar">
        <div class="topbar-inner">
            <div class="brand"><span class="dot"></span><?= e($saccoName) ?></div>
            <?php if ($showNav): ?>
                <nav class="topnav">
                    <?php foreach ($navItems as $key => $item): ?>
                        <a href="<?= e($item['href']) ?>" class="<?= ($activePortalNav ?? '') === $key ? 'active' : '' ?>"><?= e($item['label']) ?></a>
                    <?php endforeach; ?>
                </nav>
                <div class="userbox">
                    <span><?= e($member['first_name'] . ' ' . $member['last_name']) ?></span>
                    <form method="POST" action="/portal/logout">
                        <input type="hidden" name="_csrf_token" value="<?= e(\App\Core\Csrf::token('portal.logout')) ?>">
                        <button type="submit" class="logout-btn">Sign out</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($showNav): ?>
        <nav class="mobile-nav">
            <?php foreach ($navItems as $key => $item): ?>
                <a href="<?= e($item['href']) ?>" class="<?= ($activePortalNav ?? '') === $key ? 'active' : '' ?>"><?= e($item['label']) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <div class="content">
