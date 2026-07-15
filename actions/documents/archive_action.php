<?php

declare(strict_types=1);

/**
 * POST /documents/archive — archive a document (formerly "delete").
 *
 * IT NO LONGER DESTROYS ANYTHING. The row stays, the file stays on disk, and the
 * document simply drops out of the normal list. It can be restored.
 *
 * The documents a SACCO holds are LEGAL RECORDS: signed loan agreements, ID copies,
 * guarantor forms, AGM minutes. A signed loan agreement is the SACCO's evidence if a
 * member later disputes the debt. Permanently destroying that on one click — a click
 * whose confirmation dialogue did not even work, because it was inline JavaScript the
 * CSP blocks — was a liability, not a feature.
 *
 * A reason is required. A record that vanished with no explanation is exactly what an
 * auditor will ask about, and "I don't know" is not an answer.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('documents.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$uuid = (string) ($_POST['uuid'] ?? '');

// The CSRF intent is SCOPED TO THE DOCUMENT.
//
// Every row used to share ONE token for the whole page, and tokens are one-time. So
// the first delete consumed it and every further delete on that page failed with a
// baffling "this form has expired" until the user reloaded. A per-document intent
// gives each row its own token.
$intent = 'documents.archive:' . $uuid;

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, $intent);
} catch (\RuntimeException $e) {
    flash_set('documents_error', $e->getMessage());
    redirect_to('/documents/list');
}

if (!Uuid::isValid($uuid)) {
    redirect_to('/documents/list');
}

$reason = trim((string) ($_POST['reason'] ?? ''));
if ($reason === '') {
    flash_set('documents_error', 'Give a reason for archiving this document.');
    redirect_to('/documents/archive?uuid=' . urlencode($uuid));
}
$reason = mb_substr($reason, 0, 255);

$tenant = TenantContext::current();

$doc = Database::scoped(
    "SELECT id, title, status FROM documents WHERE uuid = :uuid AND {tenant_scope}",
    ['uuid' => $uuid]
)->fetch();

if ($doc === false) {
    flash_set('documents_error', 'That document no longer exists.');
    redirect_to('/documents/list');
}
if ($doc['status'] === 'archived') {
    flash_set('documents_error', 'That document is already archived.');
    redirect_to('/documents/list');
}

Database::scoped(
    "UPDATE documents
        SET status = 'archived', archived_at = NOW(), archived_by = :by, archive_reason = :reason
      WHERE uuid = :uuid AND status = 'active' AND {tenant_scope}",
    ['by' => (int) SessionManager::userId(), 'reason' => $reason, 'uuid' => $uuid]
);

AuditLogger::log('document.archived', 'document', (int) $doc['id'], [
    'title' => $doc['title'],
    'reason' => $reason,
]);

flash_set('documents_success', 'Archived. The document and its file are kept — nothing was destroyed. You can restore it from the archive.');
redirect_to('/documents/list');
