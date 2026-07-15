<?php

declare(strict_types=1);

/**
 * includes/portal_auth_check.php
 *
 * Include at the top of any member-portal page (after config.php) to require
 * an authenticated MEMBER session. Redirects to the portal login if absent.
 * This is the member-side equivalent of auth_check.php; it checks the portal
 * session keys only, so a staff session does NOT satisfy it and vice versa.
 *
 * Also enforces the forced-password-change gate: a member with a pending
 * change may only reach the change-password page (and logout).
 */

use App\Core\MemberAuth;
use App\Core\TenantContext;

function require_member_login(): void
{
    $tenant = TenantContext::current();

    if (!MemberAuth::check($tenant->id())) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            header('Location: /portal/login');
        } else {
            http_response_code(401);
            echo 'Authentication required.';
        }
        exit;
    }

    // Forced-change gate: a member with a pending password change may only
    // reach the change-password page (and logout). This mirrors the staff
    // gate and ensures a temporary password can't be used to browse the
    // portal without first being replaced.
    if (MemberAuth::mustChangePassword()) {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
        $exempt = ['/portal/change_password', '/portal/logout'];
        if (!in_array($path, $exempt, true)) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
                header('Location: /portal/change_password');
            } else {
                http_response_code(403);
                echo 'Please change your password before continuing.';
            }
            exit;
        }
    }
}

/**
 * Loads the current portal member's record (tenant-scoped). Exits with 401 if
 * somehow called without a valid member session.
 */
function load_current_member(): array
{
    $memberId = MemberAuth::memberId();
    if ($memberId === null) {
        http_response_code(401);
        exit('Authentication required.');
    }

    $member = \App\Core\Database::scoped(
        "SELECT * FROM members WHERE id = :id AND {tenant_scope}",
        ['id' => $memberId]
    )->fetch();

    if ($member === false) {
        // Member vanished (deleted mid-session) — tear the session down.
        MemberAuth::logout();
        header('Location: /portal/login');
        exit;
    }

    return $member;
}
