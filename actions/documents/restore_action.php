<?php

declare(strict_types=1);

/**
 * POST /documents/restore — bring an archived document back into the active list.
 *
 * The whole point of archiving rather than deleting is that this is possible.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('documents.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = (string) ($_POST['uuid'] ?? '');

// Per-document intent, so one restore does not invalidate the next.
try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'documents.restore:' . $uuid);
} catch (\RuntimeException $e) {
    flash_set('documents_error', $e->getMessage());
    redirect_to('/documents/list?status=archived');
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/documents/list');
}

$tenant = TenantContext::current();

$doc = Database::scoped(
    "SELECT id, title FROM documents WHERE uuid = :uuid AND status = 'archived' AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();

if ($doc === false) {
    flash_set('documents_error', 'That archived document could not be found.');
    redirect_to('/documents/list?status=archived');
}

Database::scoped(
    "UPDATE documents
        SET status = 'active', archived_at = NULL, archived_by = NULL, archive_reason = NULL
      WHERE uuid = :uuid AND status = 'archived' AND {tenant_scope}",
    ['uuid' => $uuid]
);

AuditLogger::log('document.restored', 'document', (int) $doc['id'], ['title' => $doc['title']]);

flash_set('documents_success', 'Restored to the active documents.');
redirect_to('/documents/list');
