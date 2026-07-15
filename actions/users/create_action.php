<?php

declare(strict_types=1);

/**
 * POST /users/create
 *
 * Creates a staff user with a generated temporary password (shown once) and
 * must_change_password set. The email must be unique within the tenant, and
 * the chosen role must belong to this tenant — both checked before the
 * insert. The plaintext temporary password is never stored or logged; only
 * its Argon2id hash is persisted, and the plaintext is flashed once to the
 * confirmation screen.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\PasswordHasher;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();
require_permission('users.create');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_create(string $message, array $errors = []): never
{
    flash_set('old_input', $_POST);
    flash_set('errors', array_merge(['general' => $message], $errors));
    redirect_to('/users/create');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'users.create');
} catch (\RuntimeException $e) {
    fail_create($e->getMessage());
}

$validator = new Validator($_POST);
$validator->required('full_name')->maxLength('full_name', 150);
$validator->required('email')->email('email')->maxLength('email', 150);
$validator->optional('phone')->phone('phone');
$validator->required('role_id')->numeric('role_id');
$validator->required('branch_id')->numeric('branch_id');

if ($validator->fails()) {
    fail_create('Please correct the errors below.', $validator->errors());
}

$data = $validator->validated();
$tenant = TenantContext::current();
$email = strtolower(trim($data['email']));

// Email must be unique within the tenant.
$existing = Database::scoped(
    "SELECT id FROM users WHERE email = :email AND {tenant_scope}",
    ['email' => $email]
)->fetch();
if ($existing !== false) {
    fail_create('A user with that email already exists.', ['email' => 'This email is already in use.']);
}

// The role must belong to this tenant.
$role = Database::scoped(
    "SELECT id FROM roles WHERE id = :id AND {tenant_scope}",
    ['id' => (int) $data['role_id']]
)->fetch();
if ($role === false) {
    fail_create('Choose a valid role.', ['role_id' => 'That role does not exist.']);
}

// The branch must belong to this tenant AND still be open. Without this check an
// admin could post a new cashier to another SACCO's branch by editing the form, or to
// a branch that has been closed.
$branch = Database::scoped(
    "SELECT id FROM branches WHERE id = :id AND status = 'active' AND {tenant_scope}",
    ['id' => (int) $data['branch_id']]
)->fetch();
if ($branch === false) {
    fail_create('Choose a valid branch.', ['branch_id' => 'That branch does not exist, or is no longer active.']);
}

// Generate a temporary password: shown once, hashed at rest, cleared on
// first login. Same construction as platform provisioning so it always
// clears the password policy.
$tempPassword = rtrim(strtr(base64_encode(random_bytes(9)), '+/', 'AB'), '=') . '9!';

$uuid = Uuid::v4();

try {
    Database::insertScoped('users', [
        'uuid' => $uuid,
        'role_id' => (int) $data['role_id'],
        'branch_id' => (int) $data['branch_id'],
        'full_name' => trim($data['full_name']),
        'email' => $email,
        'phone' => ($data['phone'] ?? '') !== '' ? trim($data['phone']) : null,
        'password_hash' => PasswordHasher::hash($tempPassword),
        'status' => 'active',
        'must_change_password' => 1,
    ]);
} catch (\Throwable $e) {
    \App\Core\Logger::exception($e, ['context' => 'users.create']);
    fail_create('Failed to create the user due to a server error.');
}

AuditLogger::log('user.created', 'user', null, [
    'new_user_uuid' => $uuid,
    'email' => $email,
    'role_id' => (int) $data['role_id'],
    'branch_id' => (int) $data['branch_id'],
]);

// Show the temporary password exactly once on the confirmation screen.
flash_set('users_new_credentials', ['email' => $email, 'password' => $tempPassword]);
redirect_to('/users/created');
