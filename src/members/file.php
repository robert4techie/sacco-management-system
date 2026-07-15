<?php

declare(strict_types=1);

/**
 * GET /members/file?uuid={member_uuid}&type=photo|id_document
 *
 * Streams a member's photo or ID document. Deliberately NOT a static
 * file under public/ — every request here re-checks authentication,
 * permission, and tenant ownership before a single byte is read from
 * disk, which a plain static file served by the web server could never
 * do. This is the actual access-control boundary for uploaded files;
 * FileUploadHandler's re-encoding/validation on the way in is a second,
 * independent layer, not a substitute for this one.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\FileUploadHandler;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('members.view');

$tenant = TenantContext::current();
$memberUuid = $_GET['uuid'] ?? '';
$type = $_GET['type'] ?? '';

// Map each allowed type to its column. Using a fixed allowlist map (rather
// than interpolating the type) keeps the column name un-tamperable.
$typeColumns = [
    'photo' => 'photo_path',
    'id_document' => 'id_document_path',
    'signature' => 'signature_path',
    'proof_of_address' => 'proof_of_address_path',
];

if (!Uuid::isValid($memberUuid) || !isset($typeColumns[$type])) {
    http_response_code(404);
    exit;
}

$column = $typeColumns[$type];

$member = Database::scoped(
    "SELECT {$column} AS path FROM members WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $memberUuid]
)->fetch();

if ($member === false || $member['path'] === null) {
    http_response_code(404);
    exit;
}

$absolutePath = FileUploadHandler::absolutePathFor($member['path']);

if ($absolutePath === null || !is_file($absolutePath)) {
    http_response_code(404);
    exit;
}

$extension = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
$contentType = $extension === 'png' ? 'image/png' : 'image/jpeg';

header('Content-Type: ' . $contentType);
header('Content-Length: ' . filesize($absolutePath));
header('Content-Disposition: inline; filename="' . $type . '.' . $extension . '"');
header('X-Content-Type-Options: nosniff');
// Private, short-lived caching only — this is per-tenant member data, not
// something a shared/CDN cache should ever be allowed to serve to a
// different request without re-checking authorization.
header('Cache-Control: private, max-age=60');

readfile($absolutePath);
