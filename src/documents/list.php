<?php

declare(strict_types=1);

/**
 * src/documents/list.php (GET /documents/list)
 *
 * The SACCO's document repository: policies, forms, minutes, and member records.
 *
 * File bytes are never served from a static URL — they stream through an
 * authenticated endpoint, and the files live outside the web root entirely. That part
 * of the system was already built properly.
 *
 * Archiving, not deleting. These are LEGAL RECORDS: a signed loan agreement is the
 * SACCO's evidence if a member later disputes the debt. Archive keeps the row and the
 * file; the document simply leaves the active list, and can be restored.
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
use App\Core\Paginator;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();
require_permission('documents.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$canManage = RoleChecker::hasPermission((int) SessionManager::roleId(), 'documents.manage');

$categories = [
    'general' => 'General',
    'policy' => 'Policy',
    'form' => 'Form',
    'minutes' => 'Minutes',
    'member' => 'Member document',
    'other' => 'Other',
];

$showArchived = ($_GET['status'] ?? '') === 'archived';
$category = (string) ($_GET['category'] ?? '');
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$conditions = ['d.{tenant_scope}', 'd.status = :status'];
$params = ['status' => $showArchived ? 'archived' : 'active'];

if (isset($categories[$category])) {
    $conditions[] = 'd.category = :cat';
    $params['cat'] = $category;
}
if ($search !== '') {
    $conditions[] = '(d.title LIKE :q_title OR d.original_name LIKE :q_file)';
    $params['q_title'] = '%' . $search . '%';
    $params['q_file'] = '%' . $search . '%';
}
$where = implode(' AND ', $conditions);

$totalCount = (int) Database::scoped("SELECT COUNT(*) AS c FROM documents d WHERE {$where}", $params)->fetch()['c'];
$paginator = Paginator::fromRequest($totalCount, 25);

$documents = Database::scoped(
    "SELECT d.uuid, d.title, d.category, d.original_name, d.mime_type, d.size_bytes,
            d.created_at, d.status, d.member_visible, d.archive_reason,
            u.full_name AS uploaded_by_name,
            a.full_name AS archived_by_name,
            CONCAT(m.first_name, ' ', m.last_name) AS member_name, m.member_no
     FROM documents d
     LEFT JOIN users u ON u.id = d.uploaded_by
     LEFT JOIN users a ON a.id = d.archived_by
     LEFT JOIN members m ON m.id = d.member_id
     WHERE {$where}
     ORDER BY d.created_at DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

$archivedCount = (int) Database::scoped(
    "SELECT COUNT(*) AS c FROM documents WHERE status = 'archived' AND {tenant_scope}"
)->fetch()['c'];

$activeCount = (int) Database::scoped(
    "SELECT COUNT(*) AS c FROM documents WHERE status = 'active' AND {tenant_scope}"
)->fetch()['c'];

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

$pageTitle = 'Documents';
$activeNavItem = 'documents';
$successMessage = flash_get('documents_success');
$errorMessage = flash_get('documents_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/documents.css">

<main class="app-content dc" id="main-content">

    <div class="dc-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                Documents
            </h1>
            <p>Policies, forms, minutes and member records. Files are never served from a public URL.</p>
        </div>
        <div class="dc-pills">
            <div class="dc-pill"><span class="n"><?= e((string) $activeCount) ?></span><span class="l">Active</span></div>
            <?php if ($canManage): ?>
                <a class="dc-cta" href="/documents/upload">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                    Upload
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="dc-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="dc-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="dc-card">
        <form class="dc-tools" method="GET" action="/documents/list">
            <div class="dc-tl">
                <div class="dc-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search title or filename…" autocomplete="off">
                </div>
                <select class="dc-select" name="category" aria-label="Category">
                    <option value="">All categories</option>
                    <?php foreach ($categories as $k => $lbl): ?>
                        <option value="<?= e($k) ?>" <?= $category === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
                <select class="dc-select" name="status" aria-label="Status">
                    <option value="">Active</option>
                    <option value="archived" <?= $showArchived ? 'selected' : '' ?>>Archived (<?= e((string) $archivedCount) ?>)</option>
                </select>
                <button type="submit" class="hbtn hbtn-outline">Filter</button>
            </div>
            <div class="dc-tr">
                <span class="dc-count"><?= e((string) $totalCount) ?> document<?= $totalCount === 1 ? '' : 's' ?></span>
            </div>
        </form>

        <?php if ($showArchived): ?>
            <div class="dc-warn" style="margin:16px 20px 0;">
                <svg viewBox="0 0 24 24"><polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/></svg>
                <span>
                    These documents are <strong>archived, not deleted</strong> — the records and the files are all still
                    here. Nothing in this system destroys a document, because the SACCO's documents are legal records.
                    Restore any of them below.
                </span>
            </div>
        <?php endif; ?>

        <?php if ($documents === []): ?>
            <div class="dc-empty">
                <p><?= $showArchived ? 'Nothing archived' : 'No documents' ?></p>
                <span><?= $search !== '' || $category !== '' ? 'Nothing matches that filter.' : 'Upload a policy, form, or member record to get started.' ?></span>
            </div>
        <?php else: ?>
            <div class="dc-wrap">
                <table class="dc-table">
                    <thead>
                        <tr>
                            <th>Document</th>
                            <th style="width:130px">Category</th>
                            <th style="width:160px">Member</th>
                            <th style="width:90px">Size</th>
                            <th style="width:110px">Uploaded</th>
                            <?php if ($canManage): ?><th style="width:90px"></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($documents as $d): ?>
                            <tr class="<?= $showArchived ? 'dc-row-dead' : '' ?>">
                                <td>
                                    <div class="dc-file">
                                        <span class="dc-ficon"><?= e($extensionOf((string) $d['original_name'])) ?></span>
                                        <div>
                                            <a class="dc-link" href="/documents/download?uuid=<?= e((string) $d['uuid']) ?>"><?= e((string) $d['title']) ?></a>
                                            <div class="dc-sub"><?= e((string) $d['original_name']) ?></div>
                                            <?php if ($showArchived && !empty($d['archive_reason'])): ?>
                                                <div class="dc-sub">
                                                    Archived by <?= e((string) ($d['archived_by_name'] ?? '—')) ?>:
                                                    <?= e((string) $d['archive_reason']) ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td class="dc-muted"><?= e($categories[$d['category']] ?? (string) $d['category']) ?></td>
                                <td>
                                    <?php if ($d['member_name'] !== null): ?>
                                        <div class="dc-sub" style="font-weight:600;color:var(--h-ink);"><?= e((string) $d['member_name']) ?></div>
                                        <div class="dc-sub">
                                            <?= e((string) $d['member_no']) ?>
                                            <?php if ((int) $d['member_visible'] === 1): ?>
                                                · <span class="dc-badge visible">member can see</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="dc-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="dc-muted" style="white-space:nowrap;"><?= e($humanSize((int) $d['size_bytes'])) ?></td>
                                <td class="dc-muted" style="white-space:nowrap;"><?= e(date('d M Y', strtotime((string) $d['created_at']))) ?></td>
                                <?php if ($canManage): ?>
                                    <td>
                                        <div class="dc-rowacts">
                                            <?php if ($showArchived): ?>
                                                <form method="POST" action="/documents/restore" style="margin:0;">
                                                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('documents.restore:' . $d['uuid'])) ?>">
                                                    <input type="hidden" name="uuid" value="<?= e((string) $d['uuid']) ?>">
                                                    <button type="submit" class="dc-iconbtn" title="Restore" aria-label="Restore this document">
                                                        <svg viewBox="0 0 24 24"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <!-- A LINK to a confirmation page, not an instant POST.
                                                     The old confirm() was inline JS, which the CSP blocks — so the
                                                     delete fired with no prompt at all. -->
                                                <a class="dc-iconbtn danger" href="/documents/archive?uuid=<?= e((string) $d['uuid']) ?>"
                                                   title="Archive" aria-label="Archive this document">
                                                    <svg viewBox="0 0 24 24"><polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/></svg>
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="dc-pager">
                <span class="dc-pager-info">Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?></span>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
