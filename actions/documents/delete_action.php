<?php

declare(strict_types=1);

/**
 * POST /documents/delete — remove a document (metadata row + the file on
 * disk). Tenant-scoped and permission-gated. The DB row is deleted first;
 * only then is the file unlinked, so a failure can't leave a dangling row
 * pointing at a missing file.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\FileUploadHandler;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('documents.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'documents.delete');
} catch (\RuntimeException $e) {
    flash_set('documents_error', $e->getMessage());
    redirect_to('/documents/list');
}

$uuid = $_POST['uuid'] ?? '';
if (!Uuid::isValid($uuid)) {
    redirect_to('/documents/list');
}

$tenant = TenantContext::current();

$doc = Database::scoped(
    "SELECT id, file_path FROM documents WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($doc === false) {
    flash_set('documents_error', 'That document no longer exists.');
    redirect_to('/documents/list');
}

Database::scoped("DELETE FROM documents WHERE uuid = :uuid AND {tenant_scope}", ['uuid' => $uuid]);
FileUploadHandler::delete($doc['file_path']);

AuditLogger::log('document.deleted', 'document', (int) $doc['id']);
flash_set('documents_success', 'Document deleted.');
redirect_to('/documents/list');
