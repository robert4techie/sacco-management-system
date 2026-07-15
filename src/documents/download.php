<?php

declare(strict_types=1);

/**
 * GET /documents/download?uuid={document_uuid}
 *
 * Streams a stored document to an authenticated, permission-holding user.
 * Deliberately NOT a static URL: files live under storage/uploads (never
 * web-servable) and are read only after a tenant-scoped lookup confirms the
 * document belongs to this SACCO. The absolute path is re-validated to be
 * inside the storage root before any bytes are read.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\FileUploadHandler;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('documents.view');

$uuid = $_GET['uuid'] ?? '';
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    exit;
}

$tenant = TenantContext::current();

$doc = Database::scoped(
    "SELECT file_path, original_name, mime_type FROM documents WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();

if ($doc === false) {
    http_response_code(404);
    exit;
}

$absolutePath = FileUploadHandler::absolutePathFor($doc['file_path']);
if ($absolutePath === null || !is_file($absolutePath)) {
    http_response_code(404);
    exit;
}

// Force download with the original filename; never inline-render untrusted
// documents in a way that could execute in the browser context.
$safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $doc['original_name']) ?: 'document';

header('Content-Type: ' . $doc['mime_type']);
header('Content-Disposition: attachment; filename="' . $safeName . '"');
header('Content-Length: ' . (string) filesize($absolutePath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

readfile($absolutePath);
exit;
