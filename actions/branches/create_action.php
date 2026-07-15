<?php

declare(strict_types=1);

/** POST /branches/create — create a branch (name unique within tenant). */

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

function fail_branch(string $message, array $errors = []): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', array_merge(['general' => $message], $errors));
    redirect_to('/branches/create');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'branches.create');
} catch (\RuntimeException $e) {
    fail_branch($e->getMessage());
}

$validator = new Validator($_POST);
$validator->required('name')->maxLength('name', 150);
$validator->optional('location')->maxLength('location', 255);
if ($validator->fails()) {
    fail_branch('Please correct the errors below.', $validator->errors());
}
$data = $validator->validated();
$name = trim($data['name']);

$existing = Database::scoped(
    "SELECT id FROM branches WHERE name = :name AND {tenant_scope}",
    ['name' => $name]
)->fetch();
if ($existing !== false) {
    fail_branch('A branch with that name already exists.', ['name' => 'This name is already in use.']);
}

$uuid = Uuid::v4();

// The SELECT above is a courtesy that gives a friendly message. It is NOT the
// guarantee — between that SELECT and this INSERT another request can insert the same
// name, and both would succeed. A uniqueness rule enforced in PHP is not a uniqueness
// rule. The database holds a UNIQUE index on (tenant_id, name); this catches it losing
// the race and reports it the same way.
try {
    Database::insertScoped('branches', [
        'uuid' => $uuid,
        'name' => $name,
        'location' => ($data['location'] ?? '') !== '' ? trim($data['location']) : null,
        'is_hq' => 0,
        'status' => 'active',
    ]);
} catch (\PDOException $e) {
    if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
        fail_branch('A branch with that name already exists.', ['name' => 'This name is already in use.']);
    }
    throw $e;
}

AuditLogger::log('branch.created', 'branch', null, ['uuid' => $uuid, 'name' => $name]);
flash_set('branches_success', 'Branch created.');
redirect_to('/branches/list');
