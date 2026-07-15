<?php

declare(strict_types=1);

/**
 * GET /portal/document_download?uuid={document_uuid}
 *
 * Streams a document to the MEMBER it belongs to.
 *
 * THIS IS THE SECURITY-CRITICAL PART OF THE PORTAL. A member must never be able to
 * fetch another member's file, and must never be able to fetch an internal note about
 * themselves. Both would be a data breach — a SACCO holds ID copies, loan agreements
 * and credit assessments.
 *
 * So the lookup itself does the enforcing. It is not "find the document, then check
 * permission" — it is a single query that CANNOT return a row the member is not
 * entitled to:
 *
 *     member_id      = the logged-in member   (not someone else's)
 *     member_visible = 1                      (shared with them, not an internal note)
 *     status         = 'active'               (not archived)
 *     tenant_scope                            (not another SACCO's)
 *
 * Guessing a UUID gets you a 404, because the UUID alone is never enough.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\Database;
use App\Core\FileUploadHandler;
use App\Core\TenantContext;
use App\Core\Uuid;

require_member_login();

$uuid = (string) ($_GET['uuid'] ?? '');
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    exit;
}

$tenant = TenantContext::current();
$member = load_current_member();

$doc = Database::scoped(
    "SELECT file_path, original_name, mime_type
     FROM documents
     WHERE uuid = :uuid
       AND member_id = :mid
       AND member_visible = 1
       AND status = 'active'
       AND {tenant_scope}",
    ['uuid' => $uuid, 'mid' => (int) $member['id']]
)->fetch();

if ($doc === false) {
    // Deliberately indistinguishable from "does not exist". Telling someone that a
    // document exists but is not theirs is itself a small leak.
    http_response_code(404);
    exit;
}

$absolutePath = FileUploadHandler::absolutePathFor((string) $doc['file_path']);
if ($absolutePath === null || !is_file($absolutePath)) {
    http_response_code(404);
    exit;
}

// Always download, never render inline. An HTML or SVG file rendered in the browser's
// own origin could run script against the member's session.
$safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $doc['original_name']) ?: 'document';

header('Content-Type: ' . $doc['mime_type']);
header('Content-Disposition: attachment; filename="' . $safeName . '"');
header('Content-Length: ' . (string) filesize($absolutePath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

readfile($absolutePath);
exit;
