<?php

declare(strict_types=1);

/**
 * POST /join  — public "become a member" application handler.
 *
 * This is an UNAUTHENTICATED endpoint, so it's hardened accordingly:
 *   - CSRF token (session-issued when the form was rendered)
 *   - honeypot field ("website") that real users never fill
 *   - IP-based rate limiting (fixed window) to blunt scripted abuse
 *   - strict validation of every field
 *   - all four documents required and run through FileUploadHandler, which
 *     verifies real MIME type + dimensions and RE-ENCODES the image (so an
 *     uploaded file is never served back verbatim)
 *   - duplicate detection by national ID within the tenant
 *
 * The applicant cannot influence anything sensitive: status is forced to
 * pending_approval, source to self_registration, created_by is NULL (no staff
 * maker), and the member number is allocated server-side. Staff review the
 * application through the normal maker-checker approval flow.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/flash.php';

use App\Core\Database;
use App\Core\FileUploadHandler;
use App\Core\RateLimiter;
use App\Core\SequenceGenerator;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\Validator;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$tenant = TenantContext::current();

function fail_join(string $message, array $errors = []): never
{
    // Never flash uploaded files back; only scalar fields.
    $scalars = array_filter($_POST, 'is_scalar');
    unset($scalars['_csrf_token'], $scalars['website']);
    flash_set('old_input', $scalars);
    flash_set('errors', array_merge(['general' => $message], $errors));
    redirect_to('/join');
}

// --- CSRF -----------------------------------------------------------------
try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'members.self_register');
} catch (\RuntimeException $e) {
    fail_join('Your session expired. Please review the form and submit again.');
}

// --- Honeypot -------------------------------------------------------------
// A real browser leaves this hidden field empty. If it's filled, silently
// treat it as success (don't tell the bot why) without creating anything.
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    flash_set('application_reference', 'APP-' . strtoupper(substr(Uuid::v4(), 0, 8)));
    redirect_to('/join_submitted');
}

// --- Rate limit -----------------------------------------------------------
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$bucket = 'join:' . $tenant->id() . ':' . $ip;
if (RateLimiter::tooMany($bucket, 5, 3600)) {
    fail_join('Too many applications from this connection. Please try again later.');
}

// --- Validate scalar fields ----------------------------------------------
$validator = new Validator($_POST);
$validator->required('first_name')->maxLength('first_name', 100);
$validator->required('last_name')->maxLength('last_name', 100);
$validator->required('national_id')->maxLength('national_id', 30);
$validator->required('phone')->phone('phone');
$validator->optional('email')->email('email');
$validator->required('gender')->in('gender', ['male', 'female', 'other']);
$validator->required('physical_address')->maxLength('physical_address', 255);
$validator->required('next_of_kin_name')->maxLength('next_of_kin_name', 150);
$validator->required('next_of_kin_phone')->phone('next_of_kin_phone');
$validator->required('date_of_birth');

if ($validator->fails()) {
    fail_join('Please correct the highlighted fields.', $validator->errors());
}
$data = $validator->validated();

// Date of birth: valid date, applicant at least 18, not absurdly old.
$dob = $data['date_of_birth'];
$dobTs = strtotime($dob);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) || $dobTs === false) {
    fail_join('Enter a valid date of birth.', ['date_of_birth' => 'Invalid date.']);
}
$age = (int) floor((time() - $dobTs) / (365.25 * 24 * 3600));
if ($age < 18) {
    fail_join('Applicants must be at least 18 years old.', ['date_of_birth' => 'You must be 18 or older.']);
}
if ($age > 120) {
    fail_join('Enter a valid date of birth.', ['date_of_birth' => 'Invalid date.']);
}

// --- Require all four documents ------------------------------------------
$documentFields = [
    'photo' => 'Passport photo',
    'id_document' => 'National ID',
    'signature' => 'Signature specimen',
    'proof_of_address' => 'Proof of address',
];
$fieldErrors = [];
foreach ($documentFields as $field => $label) {
    if (!isset($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        $fieldErrors[$field] = $label . ' is required.';
    }
}
if ($fieldErrors !== []) {
    fail_join('Please attach all required documents.', $fieldErrors);
}

$memberUuid = Uuid::v4();
$storedPaths = [];

// Store each upload (validated + re-encoded). If any fails, roll back the
// ones already written so we don't leave orphans.
try {
    foreach ($documentFields as $field => $label) {
        $storedPaths[$field] = FileUploadHandler::storeImage(
            $_FILES[$field],
            $tenant->uuid() . '/members/' . $memberUuid,
            $field
        );
    }
} catch (\InvalidArgumentException $e) {
    foreach ($storedPaths as $p) {
        FileUploadHandler::delete($p);
    }
    fail_join($e->getMessage());
}

// --- Persist --------------------------------------------------------------
try {
    Database::beginTransaction();

    // Duplicate application / member by national ID within this tenant.
    $existing = Database::scoped(
        'SELECT id FROM members WHERE national_id = :nid AND {tenant_scope}',
        ['nid' => $data['national_id']]
    )->fetch();
    if ($existing !== false) {
        Database::rollBack();
        foreach ($storedPaths as $p) {
            FileUploadHandler::delete($p);
        }
        fail_join('An application or membership already exists for this National ID. Please contact us if you need help.',
            ['national_id' => 'Already on file.']);
    }

    $memberNo = SequenceGenerator::next($tenant->id(), 'member_no', strtoupper($tenant->slug()));

    Database::insertScoped('members', [
        'branch_id' => null,
        'uuid' => $memberUuid,
        'member_no' => $memberNo,
        'first_name' => $data['first_name'],
        'last_name' => $data['last_name'],
        'gender' => $data['gender'],
        'national_id' => $data['national_id'],
        'phone' => $data['phone'],
        'physical_address' => $data['physical_address'],
        'next_of_kin_name' => $data['next_of_kin_name'],
        'next_of_kin_phone' => $data['next_of_kin_phone'],
        'email' => ($data['email'] ?? '') !== '' ? $data['email'] : null,
        'date_of_birth' => $dob,
        'photo_path' => $storedPaths['photo'],
        'id_document_path' => $storedPaths['id_document'],
        'signature_path' => $storedPaths['signature'],
        'proof_of_address_path' => $storedPaths['proof_of_address'],
        'status' => 'pending_approval',
        'source' => 'self_registration',
        'created_by' => null,
    ]);

    Database::commit();
} catch (\Throwable $e) {
    Database::rollBack();
    foreach ($storedPaths as $p) {
        FileUploadHandler::delete($p);
    }
    \App\Core\Logger::exception($e, ['context' => 'members.self_register']);
    fail_join('We could not submit your application due to a server error. Please try again.');
}

// Record the rate-limit hit only on a genuine submission, and prune old rows
// occasionally so the ledger stays small.
RateLimiter::hit($bucket);
if (random_int(1, 20) === 1) {
    RateLimiter::pruneOlderThan(7 * 24 * 3600);
}

flash_set('application_reference', $memberNo);
redirect_to('/join_submitted');
