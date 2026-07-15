<?php

declare(strict_types=1);

/**
 * src/portal/documents.php (GET /portal/documents)
 *
 * A member's own documents.
 *
 * TWO RULES GOVERN THIS PAGE, and both matter.
 *
 * 1. A member sees ONLY documents explicitly marked visible to them. Staff attach
 *    internal notes, credit assessments and committee memos to a member's file; those
 *    are ABOUT the member, not FOR them. Visibility is opt-in, never assumed.
 *
 * 2. A member can VIEW but never delete. A borrower who could delete their own signed
 *    loan agreement could destroy the SACCO's evidence of their own debt. No lender
 *    anywhere gives a borrower that power, and neither does this.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\Database;
use App\Core\TenantContext;

require_member_login();

$tenant = TenantContext::current();
$member = load_current_member();
$memberId = (int) $member['id'];

// Visible ONLY if: attached to me, explicitly marked visible, and not archived.
$documents = Database::scoped(
    "SELECT uuid, title, category, original_name, size_bytes, created_at
     FROM documents
     WHERE member_id = :mid
       AND member_visible = 1
       AND status = 'active'
       AND {tenant_scope}
     ORDER BY created_at DESC",
    ['mid' => $memberId]
)->fetchAll();

$humanSize = static function (int $bytes): string {
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return round($bytes / 1024, 1) . ' KB';
    }

    return round($bytes / 1048576, 1) . ' MB';
};

$extensionOf = static function (string $filename): string {
    $ext = pathinfo($filename, PATHINFO_EXTENSION);

    return $ext !== '' ? mb_substr($ext, 0, 4) : 'file';
};

$categories = [
    'general' => 'General', 'policy' => 'Policy', 'form' => 'Form',
    'minutes' => 'Minutes', 'member' => 'Member document', 'other' => 'Other',
];

$pageTitle = 'My documents';
$activePortalNav = 'documents';

require __DIR__ . '/../../includes/layouts/portal_header.php';
?>
<link rel="stylesheet" href="/css/documents.css">

<main class="app-content dc" id="main-content">

    <div class="dc-head">
        <div>
            <h1>My documents</h1>
            <p>Documents the SACCO has shared with you.</p>
        </div>
    </div>

    <div class="dc-card">
        <?php if ($documents === []): ?>
            <div class="dc-empty">
                <p>No documents</p>
                <span>The SACCO has not shared any documents with you yet.</span>
            </div>
        <?php else: ?>
            <div class="dc-wrap">
                <table class="dc-table">
                    <thead>
                        <tr>
                            <th>Document</th>
                            <th style="width:150px">Category</th>
                            <th style="width:90px">Size</th>
                            <th style="width:120px">Shared</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($documents as $d): ?>
                            <tr>
                                <td>
                                    <div class="dc-file">
                                        <span class="dc-ficon"><?= e($extensionOf((string) $d['original_name'])) ?></span>
                                        <div>
                                            <a class="dc-link" href="/portal/document_download?uuid=<?= e((string) $d['uuid']) ?>">
                                                <?= e((string) $d['title']) ?>
                                            </a>
                                            <div class="dc-sub"><?= e((string) $d['original_name']) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td class="dc-muted"><?= e($categories[$d['category']] ?? (string) $d['category']) ?></td>
                                <td class="dc-muted"><?= e($humanSize((int) $d['size_bytes'])) ?></td>
                                <td class="dc-muted"><?= e(date('d M Y', strtotime((string) $d['created_at']))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <p class="dc-note">
        These are your records, kept safely by the SACCO. You can download them at any time, but they cannot be removed
        from here — documents like a signed loan agreement are permanent records for both you and the SACCO.
    </p>
</main>
<?php require __DIR__ . '/../../includes/layouts/portal_footer.php'; ?>
