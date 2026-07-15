<?php

declare(strict_types=1);

/**
 * src/members/list.php — the member registry.
 *
 * Filtering, searching and pagination are all SERVER-SIDE and tenant-scoped.
 * That's deliberate for a multi-tenant financial system: a SACCO's registry can
 * grow to thousands of members, so we never ship the whole table to the browser
 * to filter it there (slow, memory-hungry, and it puts more member data on the
 * client than any one screen needs). The search box still *feels* instant —
 * /js/members-list.js debounces it and auto-submits — but with JS off it
 * degrades to a plain search button and everything still works.
 *
 * The status filter is validated against a fixed allowlist before it reaches
 * SQL; the free-text search is bound as a parameter, never interpolated.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Database;
use App\Core\Paginator;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();
require_permission('members.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$roleId = (int) SessionManager::roleId();
$canRegister = RoleChecker::hasPermission($roleId, 'members.register');
$canApprove = RoleChecker::hasPermission($roleId, 'members.approve');

$validStatuses = ['pending_approval', 'active', 'inactive', 'suspended', 'rejected'];
$statusFilter = $_GET['status'] ?? '';
$statusFilter = in_array($statusFilter, $validStatuses, true) ? $statusFilter : null;

$search = trim((string) ($_GET['q'] ?? ''));
$search = mb_substr($search, 0, 100);

$conditions = ['{tenant_scope}'];
$params = [];
if ($statusFilter !== null) {
    $conditions[] = 'status = :status';
    $params['status'] = $statusFilter;
}
if ($search !== '') {
    // NOTE: PDO/MySQL cannot bind one named placeholder to several positions in
    // the same statement (SQLSTATE[HY093]), so each LIKE gets its own name and
    // they're all bound to the same value.
    $conditions[] = '(member_no LIKE :q_no OR first_name LIKE :q_fn OR last_name LIKE :q_ln OR phone LIKE :q_ph)';
    $like = '%' . $search . '%';
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_ln'] = $like;
    $params['q_ph'] = $like;
}
$where = implode(' AND ', $conditions);

$totalCount = (int) Database::scoped(
    "SELECT COUNT(*) AS count FROM members WHERE {$where}",
    $params
)->fetch()['count'];

$paginator = Paginator::fromRequest($totalCount, 20);

$members = Database::scoped(
    "SELECT uuid, member_no, first_name, last_name, phone, email, status, photo_path, created_at
     FROM members
     WHERE {$where}
     ORDER BY created_at DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

// Headline counts for the stat pills — unfiltered, so they always describe the
// whole registry rather than the current view.
$counts = Database::scoped(
    "SELECT
        COUNT(*) AS total,
        SUM(status = 'active') AS active,
        SUM(status = 'pending_approval') AS pending
     FROM members WHERE {tenant_scope}"
)->fetch();

$statTotal = (int) ($counts['total'] ?? 0);
$statActive = (int) ($counts['active'] ?? 0);
$statPending = (int) ($counts['pending'] ?? 0);

/** Preserve the current filters when building a link (e.g. pagination). */
$linkWith = static function (array $overrides) use ($statusFilter, $search): string {
    $q = array_filter([
        'status' => $overrides['status'] ?? $statusFilter,
        'q' => $overrides['q'] ?? ($search !== '' ? $search : null),
        'page' => $overrides['page'] ?? null,
    ], static fn ($v) => $v !== null && $v !== '');
    return '/members/list' . ($q === [] ? '' : '?' . http_build_query($q));
};

$badgeClass = [
    'active' => 'ok',
    'pending_approval' => 'warn',
    'inactive' => 'mute',
    'suspended' => 'bad',
    'rejected' => 'bad',
];

$pageTitle = 'Members';
$activeNavItem = 'members';
$successMessage = flash_get('members_success');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<style>
.reg { --g900:#1b5e20; --g800:#2e7d32; --g700:#388e3c; --g600:#43a047; --g100:#e8f5e9;
       --r-line:#e2e8f0; --r-muted:#64748b; --r-ink:#0f172a;
       --r-radius:14px; --r-shadow:0 1px 2px rgba(15,23,42,.04),0 4px 16px rgba(15,23,42,.06); }

/* Gradient page header with stat pills */
.reg-head { background:linear-gradient(135deg,var(--g900) 0%,var(--g700) 100%); border-radius:var(--r-radius);
            padding:24px 28px; display:flex; align-items:center; justify-content:space-between;
            flex-wrap:wrap; gap:20px; margin-bottom:20px; box-shadow:0 6px 22px rgba(27,94,32,.22); }
.reg-head h1 { color:#fff; font-size:1.5rem; font-weight:800; margin:0; letter-spacing:.2px; display:flex; align-items:center; gap:11px; }
.reg-head h1 svg { width:22px; height:22px; opacity:.9; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.reg-head p { color:rgba(255,255,255,.8); font-size:.88rem; margin:4px 0 0; }
.reg-pills { display:flex; gap:10px; flex-wrap:wrap; }
.reg-pill { background:rgba(255,255,255,.14); border:1px solid rgba(255,255,255,.18); border-radius:11px;
            padding:9px 16px; text-align:center; min-width:78px; backdrop-filter:blur(2px); }
.reg-pill .n { display:block; color:#fff; font-size:1.25rem; font-weight:800; line-height:1.1; }
.reg-pill .l { display:block; color:rgba(255,255,255,.75); font-size:.68rem; text-transform:uppercase; letter-spacing:.6px; margin-top:2px; }

/* Card + toolbar */
.reg-card { background:#fff; border:1px solid var(--r-line); border-radius:var(--r-radius); box-shadow:var(--r-shadow); overflow:hidden; }
.reg-toolbar { display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap;
               padding:15px 18px; border-bottom:1px solid var(--r-line); }
.reg-tl, .reg-tr { display:flex; align-items:center; gap:9px; flex-wrap:wrap; }
.reg-search { position:relative; min-width:230px; }
.reg-search svg { position:absolute; left:11px; top:50%; transform:translateY(-50%); width:15px; height:15px;
                  color:#94a3b8; fill:none; stroke:currentColor; stroke-width:2; }
.reg-search input { width:100%; padding:9px 12px 9px 34px; border:1.5px solid #d7e0d8; border-radius:9px;
                    font-size:.875rem; font-family:inherit; transition:border-color .2s, box-shadow .2s; }
.reg-search input:focus { outline:none; border-color:var(--g600); box-shadow:0 0 0 3px rgba(67,160,71,.13); }
.reg-select { padding:9px 12px; border:1.5px solid #d7e0d8; border-radius:9px; font-size:.875rem;
              font-family:inherit; background:#fff; cursor:pointer; min-width:150px; }
.reg-select:focus { outline:none; border-color:var(--g600); }
.reg-count { font-size:.8rem; color:var(--r-muted); }

.reg-btn { display:inline-flex; align-items:center; gap:7px; padding:9px 15px; border:none; border-radius:9px;
           font-size:.84rem; font-weight:600; font-family:inherit; cursor:pointer; text-decoration:none;
           transition:transform .16s, box-shadow .16s, background .16s; white-space:nowrap; }
.reg-btn svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.reg-btn:hover { transform:translateY(-1px); box-shadow:0 4px 12px rgba(0,0,0,.14); }
.reg-btn-primary { background:var(--g700); color:#fff; }
.reg-btn-primary:hover { background:var(--g800); }
.reg-btn-outline { background:#fff; color:#475569; border:1.5px solid #d7e0d8; }
.reg-btn-outline:hover { background:#f1f5f9; transform:none; box-shadow:none; }
.reg-btn-pdf { background:#c62828; color:#fff; }
.reg-btn-pdf:hover { background:#a52020; }
.reg-btn-csv { background:var(--g800); color:#fff; }
.reg-btn-csv:hover { background:var(--g900); }

/* Table */
.reg-wrap { overflow-x:auto; }
.reg-table { width:100%; border-collapse:collapse; }
.reg-table th { text-align:left; padding:11px 16px; font-size:.72rem; font-weight:700; color:var(--r-muted);
                text-transform:uppercase; letter-spacing:.5px; background:#f8fafb; border-bottom:1px solid var(--r-line); white-space:nowrap; }
.reg-table td { padding:11px 16px; font-size:.875rem; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
.reg-table tbody tr:hover { background:#f8fbf9; }
.reg-table tbody tr:last-child td { border-bottom:none; }
.reg-avatar { width:34px; height:34px; border-radius:50%; object-fit:cover; border:1.5px solid var(--r-line); display:block; }
.reg-avatar-ph { width:34px; height:34px; border-radius:50%; background:var(--g100); color:var(--g800);
                 display:flex; align-items:center; justify-content:center; font-weight:700; font-size:.78rem; }
.reg-no { color:var(--g800); font-weight:700; text-decoration:none; }
.reg-no:hover { text-decoration:underline; }
.reg-name { font-weight:600; color:var(--r-ink); }
.reg-sub { font-size:.75rem; color:var(--r-muted); }

/* Status badges */
.reg-badge { display:inline-block; padding:4px 10px; border-radius:20px; font-size:.68rem; font-weight:800;
             text-transform:uppercase; letter-spacing:.4px; white-space:nowrap; }
.reg-badge.ok   { background:#e8f5e9; color:#2e7d32; }
.reg-badge.warn { background:#fff3e0; color:#e65100; }
.reg-badge.bad  { background:#ffebee; color:#c62828; }
.reg-badge.mute { background:#eef2f6; color:#64748b; }

/* Row actions */
.reg-actions { display:flex; gap:6px; }
.reg-ic { width:30px; height:30px; border-radius:7px; display:inline-flex; align-items:center; justify-content:center;
          text-decoration:none; border:1px solid var(--r-line); background:#fff; color:#64748b;
          transition:all .16s; flex-shrink:0; }
.reg-ic svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.reg-ic:hover { transform:translateY(-1px); box-shadow:0 3px 8px rgba(0,0,0,.14); }
.reg-ic.view:hover  { background:var(--g100); color:var(--g800); border-color:var(--g600); }
.reg-ic.pdf:hover   { background:#ffebee; color:#c62828; border-color:#ef9a9a; }
.reg-ic.check:hover { background:#fff3e0; color:#e65100; border-color:#ffb74d; }

/* Pagination */
.reg-pager { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; padding:14px 18px; border-top:1px solid var(--r-line); }
.reg-pager-info { font-size:.8rem; color:var(--r-muted); }
.reg-pages { display:flex; gap:5px; }
.reg-page { min-width:32px; height:32px; padding:0 8px; border:1.5px solid #d7e0d8; border-radius:7px; background:#fff;
            font-size:.82rem; font-weight:600; color:#475569; display:inline-flex; align-items:center; justify-content:center;
            text-decoration:none; transition:all .16s; }
.reg-page:hover { border-color:var(--g600); background:var(--g100); color:var(--g800); }
.reg-page.active { background:var(--g700); border-color:var(--g700); color:#fff; }
.reg-page.disabled { opacity:.38; pointer-events:none; }

.reg-empty { padding:52px 20px; text-align:center; color:var(--r-muted); }
.reg-empty svg { width:40px; height:40px; opacity:.35; margin-bottom:12px; fill:none; stroke:currentColor; stroke-width:1.6; }
.reg-empty p { margin:0 0 4px; font-size:.95rem; font-weight:600; color:#475569; }
.reg-empty span { font-size:.83rem; }

@media (max-width:760px) {
    .reg-head { flex-direction:column; align-items:flex-start; }
    .reg-toolbar { flex-direction:column; align-items:stretch; }
    .reg-tl, .reg-tr { justify-content:space-between; }
}
</style>

<main class="app-content reg" id="main-content">

    <div class="reg-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                Member Registry
            </h1>
            <p>Search, filter and export every member of <?= e($tenant->name()) ?>.</p>
        </div>
        <div class="reg-pills">
            <div class="reg-pill"><span class="n"><?= e((string) $statTotal) ?></span><span class="l">Total</span></div>
            <div class="reg-pill"><span class="n"><?= e((string) $statActive) ?></span><span class="l">Active</span></div>
            <div class="reg-pill"><span class="n"><?= e((string) $statPending) ?></span><span class="l">Pending</span></div>
        </div>
    </div>

    <?php if ($successMessage !== null): ?>
        <div class="alert alert-info" style="margin-bottom:16px;"><?= e($successMessage) ?></div>
    <?php endif; ?>

    <div class="reg-card">

        <!-- Toolbar: GET form so filters survive a reload and are shareable/bookmarkable -->
        <form class="reg-toolbar" method="GET" action="/members/list" id="reg-filter-form">
            <div class="reg-tl">
                <div class="reg-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" id="reg-q" value="<?= e($search) ?>"
                           placeholder="Search name, member no or phone…" autocomplete="off">
                </div>

                <select name="status" class="reg-select" id="reg-status">
                    <option value="">All statuses</option>
                    <?php foreach ($validStatuses as $s): ?>
                        <option value="<?= e($s) ?>" <?= $statusFilter === $s ? 'selected' : '' ?>>
                            <?= e(ucwords(str_replace('_', ' ', $s))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <!-- Submit button: the fallback when JS is unavailable. -->
                <button type="submit" class="reg-btn reg-btn-outline" id="reg-apply">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                    Filter
                </button>

                <?php if ($statusFilter !== null || $search !== ''): ?>
                    <a href="/members/list" class="reg-btn reg-btn-outline">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                        Clear
                    </a>
                <?php endif; ?>

                <span class="reg-count"><?= e((string) $totalCount) ?> result<?= $totalCount === 1 ? '' : 's' ?></span>
            </div>

            <div class="reg-tr">
                <a class="reg-btn reg-btn-pdf" href="<?= e(str_replace('/members/list', '/members/export', $linkWith([])) . (str_contains($linkWith([]), '?') ? '&' : '?') . 'format=pdf') ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    PDF
                </a>
                <a class="reg-btn reg-btn-csv" href="<?= e(str_replace('/members/list', '/members/export', $linkWith([])) . (str_contains($linkWith([]), '?') ? '&' : '?') . 'format=csv') ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Excel / CSV
                </a>
                <?php if ($canRegister): ?>
                    <a class="reg-btn reg-btn-primary" href="/members/register">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>
                        Register member
                    </a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($members === []): ?>
            <div class="reg-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <p>No members found</p>
                <span><?= $search !== '' || $statusFilter !== null ? 'Try a different search or filter.' : 'Register your first member to get started.' ?></span>
            </div>
        <?php else: ?>
            <div class="reg-wrap">
                <table class="reg-table">
                    <thead>
                        <tr>
                            <th style="width:44px"></th>
                            <th>Member No</th>
                            <th>Name</th>
                            <th>Phone</th>
                            <th>Status</th>
                            <th>Registered</th>
                            <th style="width:118px">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($members as $m): ?>
                            <?php $initial = strtoupper(substr((string) $m['first_name'], 0, 1)); ?>
                            <tr>
                                <td>
                                    <?php if (!empty($m['photo_path'])): ?>
                                        <img class="reg-avatar" src="/members/file?uuid=<?= e($m['uuid']) ?>&type=photo" alt="">
                                    <?php else: ?>
                                        <div class="reg-avatar-ph" aria-hidden="true"><?= e($initial) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><a class="reg-no" href="/members/view?uuid=<?= e($m['uuid']) ?>"><?= e($m['member_no']) ?></a></td>
                                <td>
                                    <div class="reg-name"><?= e($m['first_name'] . ' ' . $m['last_name']) ?></div>
                                    <?php if (!empty($m['email'])): ?>
                                        <div class="reg-sub"><?= e($m['email']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($m['phone']) ?></td>
                                <td>
                                    <span class="reg-badge <?= e($badgeClass[$m['status']] ?? 'mute') ?>">
                                        <?= e(str_replace('_', ' ', $m['status'])) ?>
                                    </span>
                                </td>
                                <td class="reg-sub"><?= e(substr((string) $m['created_at'], 0, 10)) ?></td>
                                <td>
                                    <div class="reg-actions">
                                        <a class="reg-ic view" href="/members/view?uuid=<?= e($m['uuid']) ?>" title="View profile" aria-label="View profile">
                                            <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                        </a>
                                        <a class="reg-ic pdf" href="/documents/statement?member=<?= e($m['uuid']) ?>" title="Savings statement (PDF)" aria-label="Savings statement PDF">
                                            <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                                        </a>
                                        <?php if ($canApprove && $m['status'] === 'pending_approval'): ?>
                                            <a class="reg-ic check" href="/members/view?uuid=<?= e($m['uuid']) ?>" title="Review for approval" aria-label="Review for approval">
                                                <svg viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="reg-pager">
                <span class="reg-pager-info">
                    Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?>
                    · <?= e((string) $totalCount) ?> member<?= $totalCount === 1 ? '' : 's' ?>
                </span>
                <div class="reg-pages">
                    <?php $cur = $paginator->currentPage(); $last = $paginator->totalPages(); ?>
                    <a class="reg-page <?= $paginator->hasPrevious() ? '' : 'disabled' ?>"
                       href="<?= e($linkWith(['page' => (string) max(1, $cur - 1)])) ?>" aria-label="Previous page">&lsaquo;</a>

                    <?php
                    // A compact window of page numbers around the current page.
                    $from = max(1, $cur - 2);
                    $to = min($last, $from + 4);
                    $from = max(1, $to - 4);
                    for ($p = $from; $p <= $to; $p++):
                    ?>
                        <a class="reg-page <?= $p === $cur ? 'active' : '' ?>"
                           href="<?= e($linkWith(['page' => (string) $p])) ?>"><?= e((string) $p) ?></a>
                    <?php endfor; ?>

                    <a class="reg-page <?= $paginator->hasNext() ? '' : 'disabled' ?>"
                       href="<?= e($linkWith(['page' => (string) min($last, $cur + 1)])) ?>" aria-label="Next page">&rsaquo;</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>

<script src="/js/members-list.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
