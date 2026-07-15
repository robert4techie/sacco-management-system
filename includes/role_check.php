<?php

declare(strict_types=1);

/**
 * role_check.php
 *
 * Procedural RBAC guards for action/view files. require_role() and
 * require_permission() both call http_response_code(403) and exit rather
 * than returning a boolean — an access-control check that the caller
 * could accidentally ignore is worse than no check at all, so failure
 * here always halts the request immediately (Broken Access Control
 * mitigation: there is no code path where a missing permission is
 * silently treated as "allowed").
 */

use App\Core\RoleChecker;
use App\Core\AuditLogger;
use App\Core\SessionManager;

function require_role(array $allowedRoleNames): void
{
    $roleId = SessionManager::roleId();

    if ($roleId === null || !RoleChecker::hasAnyRole($roleId, $allowedRoleNames)) {
        AuditLogger::log('auth.access_denied', 'role', $roleId, ['required_roles' => $allowedRoleNames]);
        http_response_code(403);
        require __DIR__ . '/../errors/403.php';
        exit;
    }
}

function require_permission(string $permission): void
{
    $roleId = SessionManager::roleId();

    if ($roleId === null || !RoleChecker::hasPermission($roleId, $permission)) {
        AuditLogger::log('auth.access_denied', 'permission', $roleId, ['required_permission' => $permission]);
        http_response_code(403);
        require __DIR__ . '/../errors/403.php';
        exit;
    }
}
