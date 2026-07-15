<?php

declare(strict_types=1);

/**
 * includes/layouts/platform_header.php
 *
 * Header for the platform (super-admin) area. Expects $platformAdmin (array
 * with full_name). Visually distinct from the tenant app so it's always
 * clear you're in the platform, not inside a SACCO.
 */

use App\Core\Csrf;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle ?? 'Platform') ?> — SACCO Platform</title>
    <link rel="stylesheet" href="/css/app.css">
    <style>
        .app-header { background: #10241a; border-bottom-color: #1c3b2b; }
        .app-brand { color: #fff; }
        .app-header-user { color: #cfe6d8; }
        .app-brand-mark { background: #0b7a44; }
        .platform-tag { font-size: 11px; letter-spacing: 1px; text-transform: uppercase; color: #7dd6a5; font-weight: 700; }
    </style>
</head>
<body>
    <header class="app-header">
        <div class="app-brand">
            <div class="app-brand-mark">S</div>
            <span>SACCO Platform <span class="platform-tag">Admin</span></span>
        </div>
        <div class="app-header-user">
            <span><?= e($platformAdmin['full_name'] ?? '') ?></span>
            <form method="POST" action="/platform/logout" style="display:inline;">
                <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('platform.logout')) ?>">
                <button type="submit" class="btn-link" style="margin-left:14px;">Sign out</button>
            </form>
        </div>
    </header>
    <div class="app-body">
        <main class="app-content" style="margin-left: 0;">
