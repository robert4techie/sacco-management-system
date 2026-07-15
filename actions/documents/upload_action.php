<?php

declare(strict_types=1);

/**
 * POST /documents/upload — store an uploaded document (validated + stored
 * under storage/uploads via FileUploadHandler::storeDocument) and record its
 * metadata. Optionally links it to a member by member number.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\FileUploadHandler;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('documents.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_document(string $message): never
{
    $scalars = array_filter($_POST, 'is_scalar');
    unset($scalars['_csrf_token']);
    flash_set('old_input', $scalars);
    flash_set('errors', ['general' => $message]);
    redirect_to('/documents/upload');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'documents.upload');
} catch (\RuntimeException $e) {
    fail_document($e->getMessage());
}

$title = trim((string) ($_POST['title'] ?? ''));
$category = (string) ($_POST['category'] ?? 'general');
$validCategories = ['general', 'policy', 'form', 'minutes', 'member', 'other'];

if ($title === '' || mb_strlen($title) > 200) {
    fail_document('Enter a valid title.');
}
if (!in_array($category, $validCategories, true)) {
    $category = 'general';
}

if (!isset($_FILES['document']) || ($_FILES['document']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    fail_document('Please choose a file to upload.');
}

$tenant = TenantContext::current();

// Optional member linkage by member number.
$memberId = null;
$memberNo = trim((string) ($_POST['member_no'] ?? ''));
if ($memberNo !== '') {
    $member = Database::scoped(
        "SELECT id FROM members WHERE member_no = :no AND {tenant_scope}",
        ['no' => $memberNo]
    )->fetch();
    if ($member === false) {
        fail_document('No member found with number ' . $memberNo . '.');
    }
    $memberId = (int) $member['id'];
}

$docUuid = Uuid::v4();

try {
    $stored = FileUploadHandler::storeDocument(
        $_FILES['document'],
        $tenant->uuid() . '/documents',
        'doc'
    );
} catch (\InvalidArgumentException $e) {
    fail_document($e->getMessage());
} catch (\Throwable $e) {
    \App\Core\Logger::exception($e, ['context' => 'documents.upload']);
    fail_document('Could not store the file due to a server error.');
}

try {
    Database::insertScoped('documents', [
        'uuid' => $docUuid,
        'member_id' => $memberId,
        'title' => $title,
        'category' => $category,
        'file_path' => $stored['path'],
        'original_name' => $stored['original_name'],
        'mime_type' => $stored['mime_type'],
        'size_bytes' => $stored['size_bytes'],
        'uploaded_by' => (int) SessionManager::userId(),
    ]);
} catch (\Throwable $e) {
    FileUploadHandler::delete($stored['path']);
    \App\Core\Logger::exception($e, ['context' => 'documents.upload.insert']);
    fail_document('Could not save the document due to a server error.');
}

AuditLogger::log('document.uploaded', 'document', null, ['uuid' => $docUuid, 'title' => $title]);
flash_set('documents_success', 'Document uploaded.');
redirect_to('/documents/list');
