<?php

declare(strict_types=1);

/**
 * src/documents/upload.php (GET /documents/upload)
 *
 * Upload a document, optionally attaching it to a member.
 *
 * The file's real type is determined by reading its MAGIC BYTES on the server, never
 * by trusting what the browser claims — a .php script renamed to .pdf is caught. Files
 * are stored outside the web root with a random filename, and can only ever be
 * retrieved through an authenticated endpoint.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('documents.manage');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$categories = [
    'general' => 'General',
    'policy' => 'Policy',
    'form' => 'Form',
    'minutes' => 'Minutes',
    'member' => 'Member document',
    'other' => 'Other',
];

$pageTitle = 'Upload document';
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
            <h1>Upload document</h1>
            <p>PDF, Word, Excel, image or text — up to 10&nbsp;MB.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="dc-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <form method="POST" action="/documents/upload" enctype="multipart/form-data" data-guard-resubmit novalidate>
        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('documents.upload')) ?>">
        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">

        <div class="dc-card">
            <div class="dc-body">
                <div class="hfld">
                    <label for="title">Title</label>
                    <input type="text" id="title" name="title" value="<?= old('title') ?>" maxlength="200"
                           required autocomplete="off" placeholder="e.g. Loan Policy 2026">
                    <?php if (validation_error('title') !== ''): ?>
                        <div class="field-error-message"><?= validation_error('title') ?></div>
                    <?php endif; ?>
                </div>

                <div class="dc-grid-2">
                    <div class="hfld">
                        <label for="category">Category</label>
                        <select id="category" name="category" required>
                            <?php foreach ($categories as $val => $label): ?>
                                <option value="<?= e($val) ?>" <?= old('category') === $val ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="hfld">
                        <label for="member_no">Attach to member <span class="dc-muted" style="font-weight:400;">(optional)</span></label>
                        <input type="text" id="member_no" name="member_no" value="<?= old('member_no') ?>"
                               maxlength="30" autocomplete="off" placeholder="e.g. KPAS-000001">
                        <div class="hint">Leave blank for a general SACCO document.</div>
                    </div>
                </div>

                <div class="hfld">
                    <label for="document">File</label>
                    <input type="file" id="document" name="document" required
                           accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.txt">
                    <div class="hint">The file's real type is checked on the server by reading its contents — renaming a file does not fool it.</div>
                    <?php if (validation_error('document') !== ''): ?>
                        <div class="field-error-message"><?= validation_error('document') ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="dc-body" style="border-top:1px solid var(--h-line);background:#f8fafb;">
                <label class="dc-check" for="member_visible">
                    <input type="checkbox" id="member_visible" name="member_visible" value="1"
                           <?= old('member_visible') === '1' ? 'checked' : '' ?>>
                    <span>
                        <span class="t">The member may see this in their portal</span>
                        <span class="d">
                            Off by default, and deliberately so. Not everything attached to a member is <em>for</em> the
                            member — an internal credit assessment, a delinquency note or a committee memo is about them,
                            not theirs to read. Tick this only for documents they are entitled to see, like their own
                            signed agreement or ID copy. Members can never delete what they can see.
                        </span>
                    </span>
                </label>
            </div>
        </div>

        <button type="submit" class="hsubmit" style="max-width:220px;" data-loading-text="Uploading…">Upload</button>
    </form>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
