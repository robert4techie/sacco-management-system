<?php

declare(strict_types=1);

/** POST /branches/update — rename / relocate a branch. */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();
require_permission('branches.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = $_POST['uuid'] ?? '';

function back_branch(string $uuid, string $key, string $message): never
{
    flash_set($key, $message);
    redirect_to('/branches/view?uuid=' . urlencode($uuid));
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'branches.update');
} catch (\RuntimeException $e) {
    back_branch($uuid, 'branches_error', $e->getMessage());
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/branches/list');
}

$validator = new Validator($_POST);
$validator->required('name')->maxLength('name', 150);
$validator->optional('location')->maxLength('location', 255);
if ($validator->fails()) {
    back_branch($uuid, 'branches_error', 'Enter a valid name.');
}
$data = $validator->validated();
$name = trim($data['name']);

$branch = Database::scoped("SELECT id FROM branches WHERE uuid = :uuid AND {tenant_scope}", ['uuid' => $uuid])->fetch();
if ($branch === false) {
    http_response_code(404);
    require __DIR__ . '/../../src/errors/404.php';
    exit;
}

// Name must stay unique within the tenant (excluding this branch).
$clash = Database::scoped(
    "SELECT id FROM branches WHERE name = :name AND id <> :id AND {tenant_scope}",
    ['name' => $name, 'id' => (int) $branch['id']]
)->fetch();
if ($clash !== false) {
    back_branch($uuid, 'branches_error', 'Another branch already uses that name.');
}

// As in create: the clash check above is a courtesy, the UNIQUE index is the guarantee.
try {
    Database::scoped(
        "UPDATE branches SET name = :name, location = :location WHERE uuid = :uuid AND {tenant_scope}",
        ['name' => $name, 'location' => ($data['location'] ?? '') !== '' ? trim($data['location']) : null, 'uuid' => $uuid]
    );
} catch (\PDOException $e) {
    if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
        back_branch($uuid, 'branches_error', 'Another branch already uses that name.');
    }
    throw $e;
}

AuditLogger::log('branch.updated', 'branch', (int) $branch['id'], ['name' => $name]);
back_branch($uuid, 'branches_success', 'Branch updated.');
