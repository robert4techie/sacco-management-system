<?php

declare(strict_types=1);

/**
 * current_user.php
 *
 * Every authenticated page needs the current user's display name and
 * role for the header/sidebar shell. Centralized here rather than
 * repeated per page so the "session points at a deleted/deactivated
 * user" handling (log out rather than trust a stale session) lives in
 * exactly one place.
 */

use App\Core\Database;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

function load_current_user(): array
{
    $tenant = TenantContext::current();

    $user = Database::raw(
        'SELECT id, full_name, role_id FROM users WHERE id = :id AND tenant_id = :tenant_id LIMIT 1',
        ['id' => SessionManager::userId(), 'tenant_id' => $tenant->id()]
    )->fetch();

    if ($user === false) {
        SessionManager::logout();
        redirect_to('/auth/login');
    }

    $user['role_name'] = RoleChecker::roleName((int) $user['role_id']);

    return $user;
}
