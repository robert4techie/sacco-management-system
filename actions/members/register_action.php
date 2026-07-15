<?php

declare(strict_types=1);

/**
 * POST /members/register
 *
 * Creates a member with status = pending_approval. A separate user with
 * members.approve must approve it before it becomes active — see
 * approve_action.php, which also enforces that the approver is not the
 * same person who registered the member (maker != checker).
 *
 * File uploads (photo, ID document) are optional at registration time —
 * a missing photo shouldn't block registration — but if provided, both
 * go through FileUploadHandler's validation and re-encoding before
 * anything is written to disk or referenced in the database.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\FileUploadHandler;
use App\Core\SequenceGenerator;
use App\Core\SessionManager;
use App\Core\SmsSender;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

require_login();
require_permission('members.register');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_registration(string $message, array $errors = []): never
{
    // Keys must match what src/members/register.php reads back, or the user is
    // bounced to a blank form with no explanation of what went wrong.
    flash_set('old_input', $_POST);
    flash_set('members_error', $message);
    flash_set('members_field_errors', $errors);
    redirect_to('/members/register');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'members.register');
} catch (\RuntimeException $e) {
    fail_registration($e->getMessage());
}

$validator = new Validator($_POST);
$validator->required('first_name')->maxLength('first_name', 100);
$validator->required('last_name')->maxLength('last_name', 100);
$validator->required('national_id')->maxLength('national_id', 30);
$validator->required('phone')->phone('phone');
$validator->optional('email')->email('email');

// Extended profile. These are optional so a cashier can still register someone
// quickly from a queue with only the essentials, but when supplied they're
// validated properly rather than trusted.
$validator->optional('gender')->in('gender', ['male', 'female', 'other']);
$validator->optional('occupation')->maxLength('occupation', 120);
$validator->optional('physical_address')->maxLength('physical_address', 255);
$validator->optional('next_of_kin_name')->maxLength('next_of_kin_name', 120);
$validator->optional('next_of_kin_phone')->phone('next_of_kin_phone');
$validator->optional('next_of_kin_relationship')->maxLength('next_of_kin_relationship', 60);

if ($validator->fails()) {
    fail_registration('Please correct the errors below.', $validator->errors());
}

$data = $validator->validated();
$tenant = TenantContext::current();
$memberUuid = Uuid::v4();

// Normalise phones to +2567XXXXXXXX at the point of storage. The wizard also
// formats as you type, but that's cosmetic and disappears if JS is off — and a
// number stored as "0772123456" would silently fail to receive SMS later, since
// MemberNotifier sends to whatever is on the record. Normalising here means the
// column has one canonical shape no matter how the number was typed.
foreach (['phone', 'next_of_kin_phone'] as $phoneField) {
    if (($data[$phoneField] ?? '') !== '') {
        $normalised = SmsSender::normaliseUgandanNumber((string) $data[$phoneField]);
        if ($normalised === null) {
            fail_registration('Enter a valid Ugandan phone number.', [$phoneField => 'Not a valid Ugandan number.']);
        }
        $data[$phoneField] = $normalised;
    }
}

// Date of birth: optional, but if given it must be a real past date and the
// member must be an adult. A SACCO takes on financial obligations with its
// members, so a minor slipping through is a real problem, not a cosmetic one.
$dateOfBirth = trim((string) ($_POST['date_of_birth'] ?? ''));
if ($dateOfBirth !== '') {
    $dob = \DateTimeImmutable::createFromFormat('Y-m-d', $dateOfBirth);
    $errors = \DateTimeImmutable::getLastErrors();
    if ($dob === false || ($errors !== false && ($errors['warning_count'] ?? 0) + ($errors['error_count'] ?? 0) > 0)) {
        fail_registration('Enter a valid date of birth.', ['date_of_birth' => 'Invalid date.']);
    }
    $today = new \DateTimeImmutable('today');
    if ($dob > $today) {
        fail_registration('Date of birth cannot be in the future.', ['date_of_birth' => 'Must be in the past.']);
    }
    if ($dob->diff($today)->y < 18) {
        fail_registration('A member must be at least 18 years old.', ['date_of_birth' => 'Member must be 18 or older.']);
    }
} else {
    $dateOfBirth = null;
}

// Branch: must be a real branch belonging to THIS tenant. A forged branch_id
// from another SACCO must never attach.
$branchId = null;
$branchInput = trim((string) ($_POST['branch_id'] ?? ''));
if ($branchInput !== '' && ctype_digit($branchInput)) {
    $branchRow = Database::scoped(
        'SELECT id FROM branches WHERE id = :id AND {tenant_scope}',
        ['id' => (int) $branchInput]
    )->fetch();
    if ($branchRow === false) {
        fail_registration('That branch was not found.', ['branch_id' => 'Unknown branch.']);
    }
    $branchId = (int) $branchRow['id'];
}

// Validate uploads BEFORE opening a database transaction — there is no
// reason to hold a transaction open across filesystem I/O and image
// re-encoding, and if an upload is invalid we want to fail before
// touching the database at all.
$photoRelativePath = null;
$idDocumentRelativePath = null;
$signatureRelativePath = null;

try {
    if (isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $photoRelativePath = FileUploadHandler::storeImage(
            $_FILES['photo'],
            $tenant->uuid() . '/members/' . $memberUuid,
            'photo'
        );
    }

    if (isset($_FILES['id_document']) && $_FILES['id_document']['error'] !== UPLOAD_ERR_NO_FILE) {
        $idDocumentRelativePath = FileUploadHandler::storeImage(
            $_FILES['id_document'],
            $tenant->uuid() . '/members/' . $memberUuid,
            'id_document'
        );
    }

    if (isset($_FILES['signature']) && $_FILES['signature']['error'] !== UPLOAD_ERR_NO_FILE) {
        $signatureRelativePath = FileUploadHandler::storeImage(
            $_FILES['signature'],
            $tenant->uuid() . '/members/' . $memberUuid,
            'signature'
        );
    }
} catch (\InvalidArgumentException $e) {
    fail_registration($e->getMessage());
}

// One place that cleans up every stored upload. Having a single closure means a
// newly added upload can't be forgotten in one of the two rollback paths and
// leak an orphaned file into storage.
$discardUploads = static function () use ($photoRelativePath, $idDocumentRelativePath, $signatureRelativePath): void {
    foreach ([$photoRelativePath, $idDocumentRelativePath, $signatureRelativePath] as $path) {
        if ($path !== null) {
            FileUploadHandler::delete($path);
        }
    }
};

try {
    Database::beginTransaction();

    // National ID uniqueness is scoped to THIS tenant only — two
    // different SACCOs are separate organizations and may legitimately
    // share a member's national ID.
    $existing = Database::scoped(
        'SELECT id FROM members WHERE national_id = :national_id AND {tenant_scope}',
        ['national_id' => $data['national_id']]
    )->fetch();

    if ($existing) {
        Database::rollBack();
        $discardUploads();
        fail_registration('A member with this National ID is already registered.', ['national_id' => 'Already registered.']);
    }

    $memberNo = SequenceGenerator::next($tenant->id(), 'member_no', strtoupper($tenant->slug()));

    $memberId = Database::insertScoped('members', [
        'branch_id' => $branchId,
        'uuid' => $memberUuid,
        'member_no' => $memberNo,
        'first_name' => $data['first_name'],
        'last_name' => $data['last_name'],
        'national_id' => $data['national_id'],
        'phone' => $data['phone'],
        'email' => $data['email'] ?? null,
        'gender' => ($data['gender'] ?? '') !== '' ? $data['gender'] : null,
        'date_of_birth' => $dateOfBirth,
        'occupation' => ($data['occupation'] ?? '') !== '' ? $data['occupation'] : null,
        'physical_address' => ($data['physical_address'] ?? '') !== '' ? $data['physical_address'] : null,
        'next_of_kin_name' => ($data['next_of_kin_name'] ?? '') !== '' ? $data['next_of_kin_name'] : null,
        'next_of_kin_phone' => ($data['next_of_kin_phone'] ?? '') !== '' ? $data['next_of_kin_phone'] : null,
        'next_of_kin_relationship' => ($data['next_of_kin_relationship'] ?? '') !== '' ? $data['next_of_kin_relationship'] : null,
        'photo_path' => $photoRelativePath,
        'id_document_path' => $idDocumentRelativePath,
        'signature_path' => $signatureRelativePath,
        'source' => 'staff',
        'status' => 'pending_approval',
        'created_by' => SessionManager::userId(),
    ]);

    Database::commit();
} catch (\Throwable $e) {
    Database::rollBack();
    $discardUploads();
    \App\Core\Logger::exception($e, ['context' => 'members.register']);
    fail_registration('Registration failed due to a server error. Please try again.');
}

AuditLogger::log('member.registered', 'member', (int) $memberId, ['member_no' => $memberNo]);

flash_set('members_success', "Member {$memberNo} registered and awaiting approval.");
redirect_to('/members/view?uuid=' . $memberUuid);
