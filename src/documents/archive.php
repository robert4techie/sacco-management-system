<?php

declare(strict_types=1);

/**
 * src/documents/archive.php (GET /documents/archive?uuid=…)
 *
 * The confirmation page for archiving a document.
 *
 * There USED to be a confirmation — onsubmit="return confirm(…)" — but it was inline
 * JavaScript, and the Content-Security-Policy blocks inline scripts. So it never ran:
 * clicking Delete destroyed the document and its file instantly, with no prompt and
 * no undo.
 *
 * A dedicated page is the right fix, not a patched-up dialogue box. It works with no
 * JavaScript at all, it shows exactly what is about to happen, and it can ask for a
 * reason — which a browser confirm() cannot.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\Database;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('documents.manage');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$uuid = (string) ($_GET['uuid'] ?? '');
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$doc = Database::scoped(
    "SELECT d.*, CONCAT(m.first_name, ' ', m.last_name) AS member_name, m.member_no
     FROM documents d
     LEFT JOIN members m ON m.id = d.member_id
     WHERE d.uuid = :uuid AND d.{tenant_scope}",
    ['uuid' => $uuid]
)->fetch();

if ($doc === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}
if ($doc['status'] === 'archived') {
    flash_set('documents_error', 'That document is already archived.');
    redirect_to('/documents/list');
}

$isMemberRecord = $doc['member_id'] !== null;

$pageTitle = 'Archive document';
$activeNavItem = 'documents';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/documents.css">

<main class="app-content dc" id="main-content">

    <a href="/documents/list" class="dc-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to documents
    </a>

    <div class="dc-head">
        <div>
            <h1>Archive this document</h1>
            <p>It will be kept, not destroyed — and you can restore it.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="dc-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <?php if ($isMemberRecord): ?>
        <div class="dc-warn stop">
            <svg viewBox="0 0 24 24"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            <span>
                <strong>This is attached to <?= e((string) $doc['member_name']) ?> (<?= e((string) $doc['member_no']) ?>).</strong>
                Member documents are legal records — a signed loan agreement or an ID copy may be the SACCO's evidence
                years from now, if a member disputes a debt. Archiving keeps it, which is why the button no longer
                destroys anything. Be sure you mean to remove it from the active file.
            </span>
        </div>
    <?php else: ?>
        <div class="dc-warn">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <span>
                Archiving removes this from the active list but <strong>keeps the record and the file</strong>. Nothing
                is destroyed, and you can restore it at any time.
            </span>
        </div>
    <?php endif; ?>

    <div class="dc-card">
        <table class="dc-kv">
            <tr><td>Title</td><td><strong><?= e((string) $doc['title']) ?></strong></td></tr>
            <tr><td>File</td><td><?= e((string) $doc['original_name']) ?></td></tr>
            <tr><td>Category</td><td><?= e(ucfirst(str_replace('_', ' ', (string) $doc['category']))) ?></td></tr>
            <?php if ($isMemberRecord): ?>
                <tr><td>Attached to</td><td><?= e((string) $doc['member_name']) ?> (<?= e((string) $doc['member_no']) ?>)</td></tr>
            <?php endif; ?>
            <tr><td>Uploaded</td><td><?= e(date('j M Y', strtotime((string) $doc['created_at']))) ?></td></tr>
        </table>

        <div class="dc-body" style="border-top:1px solid var(--h-line);">
            <form method="POST" action="/documents/archive" data-guard-resubmit novalidate>
                <!-- The CSRF intent is scoped to THIS document, so archiving one does not
                     invalidate the buttons on every other row. -->
                <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('documents.archive:' . $uuid)) ?>">
                <input type="hidden" name="uuid" value="<?= e($uuid) ?>">

                <div class="hfld">
                    <label for="reason">Why are you archiving it? <span style="color:#c62828;">*</span></label>
                    <input type="text" id="reason" name="reason" value="<?= old('reason') ?>" maxlength="255"
                           required autocomplete="off" placeholder="e.g. Superseded by the 2026 revision">
                    <div class="hint">Required. A record that disappeared with no explanation is exactly what an auditor will ask about.</div>
                </div>

                <div style="display:flex;gap:12px;align-items:center;margin-top:18px;">
                    <button type="submit" class="hbtn hbtn-primary" data-loading-text="Archiving…">Archive document</button>
                    <a href="/documents/list" class="hbtn hbtn-outline">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
