<?php

declare(strict_types=1);

/**
 * src/savings/accounts.php (GET /savings/accounts)
 *
 * The cashier's/manager's entry point into savings: every account with its
 * balance, searchable and filterable, click through to transact.
 *
 * Filtering, search and pagination are all SERVER-SIDE. A SACCO can hold tens
 * of thousands of accounts across tenants; shipping them all to the browser to
 * filter in JS would be slow and would leak other members' balances into the
 * page source. It also means the page works with JavaScript disabled.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\Paginator;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();
require_permission('savings.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$roleId = (int) SessionManager::roleId();
$canApprove = RoleChecker::hasPermission($roleId, 'savings.withdraw.approve');

$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$validStatus = ['active', 'dormant', 'closed'];
$status = $_GET['status'] ?? '';
$status = in_array($status, $validStatus, true) ? $status : null;

$productId = isset($_GET['product']) && ctype_digit((string) $_GET['product'])
    ? (int) $_GET['product']
    : null;

$conditions = ['sa.{tenant_scope}'];
$params = [];

if ($search !== '') {
    // Distinct placeholders per position: PDO/MySQL cannot bind one named
    // placeholder to several positions in a statement (SQLSTATE[HY093]).
    $conditions[] = '(sa.account_no LIKE :q_acc OR m.member_no LIKE :q_no
                      OR m.first_name LIKE :q_fn OR m.last_name LIKE :q_ln)';
    $like = '%' . $search . '%';
    $params['q_acc'] = $like;
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_ln'] = $like;
}
if ($status !== null) {
    $conditions[] = 'sa.status = :status';
    $params['status'] = $status;
}
if ($productId !== null) {
    $conditions[] = 'sa.product_id = :product_id';
    $params['product_id'] = $productId;
}

$where = implode(' AND ', $conditions);

$totalCount = (int) Database::scoped(
    "SELECT COUNT(*) AS c
     FROM savings_accounts sa
     JOIN members m ON m.id = sa.member_id
     WHERE {$where}",
    $params
)->fetch()['c'];

$paginator = Paginator::fromRequest($totalCount, 20);

$accounts = Database::scoped(
    "SELECT sa.uuid, sa.account_no, sa.balance_minor, sa.status, sa.opened_at,
            m.first_name, m.last_name, m.member_no, m.uuid AS member_uuid,
            sp.name AS product_name
     FROM savings_accounts sa
     JOIN members m ON m.id = sa.member_id
     JOIN savings_products sp ON sp.id = sa.product_id
     WHERE {$where}
     ORDER BY sa.opened_at DESC, sa.id DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

// Headline figures across the WHOLE book (unfiltered) — the pills describe the
// SACCO's position, not whatever slice is on screen.
$summary = Database::scoped(
    "SELECT COUNT(*) AS accounts,
            COALESCE(SUM(balance_minor), 0) AS total_balance,
            SUM(status = 'dormant') AS dormant
     FROM savings_accounts WHERE {tenant_scope}"
)->fetch();

$totalAccounts = (int) ($summary['accounts'] ?? 0);
$totalBalance = (int) ($summary['total_balance'] ?? 0);
$dormantCount = (int) ($summary['dormant'] ?? 0);

$pendingCount = 0;
if ($canApprove) {
    $pendingCount = (int) Database::scoped(
        "SELECT COUNT(*) AS c FROM pending_withdrawals WHERE status = 'pending' AND {tenant_scope}"
    )->fetch()['c'];
}

$products = Database::scoped(
    'SELECT id, name FROM savings_products WHERE {tenant_scope} ORDER BY name ASC'
)->fetchAll();

$linkWith = static function (array $overrides) use ($search, $status, $productId): string {
    $q = array_filter([
        'q' => $overrides['q'] ?? ($search !== '' ? $search : null),
        'status' => $overrides['status'] ?? $status,
        'product' => $overrides['product'] ?? ($productId !== null ? (string) $productId : null),
        'page' => $overrides['page'] ?? null,
    ], static fn ($v) => $v !== null && $v !== '');
    return $q === [] ? '' : '?' . http_build_query($q);
};

$statusBadge = ['active' => 'ok', 'dormant' => 'warn', 'closed' => 'mute'];

$pageTitle = 'Savings accounts';
$activeNavItem = 'savings';
$successMessage = flash_get('savings_success');
$errorMessage = flash_get('savings_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<style>
.sav { --g900:#1b5e20; --g800:#2e7d32; --g700:#388e3c; --g600:#43a047; --g100:#e8f5e9;
       --s-line:#e2e8f0; --s-muted:#64748b; --s-ink:#0f172a;
       --s-radius:14px; --s-shadow:0 1px 2px rgba(15,23,42,.04),0 4px 16px rgba(15,23,42,.06); }

.sav-head { background:linear-gradient(135deg,var(--g900) 0%,var(--g700) 100%); border-radius:var(--s-radius);
            padding:24px 28px; display:flex; align-items:center; justify-content:space-between;
            flex-wrap:wrap; gap:20px; margin-bottom:18px; box-shadow:0 6px 22px rgba(27,94,32,.22); }
.sav-head h1 { color:#fff; font-size:1.5rem; font-weight:800; margin:0; display:flex; align-items:center; gap:10px; }
.sav-head h1 svg { width:21px; height:21px; opacity:.9; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.sav-head p { color:rgba(255,255,255,.8); font-size:.88rem; margin:5px 0 0; }
.sav-pills { display:flex; gap:10px; flex-wrap:wrap; }
.sav-pill { background:rgba(255,255,255,.14); border:1px solid rgba(255,255,255,.18); border-radius:11px; padding:9px 16px; text-align:center; min-width:88px; }
.sav-pill .n { display:block; color:#fff; font-size:1.15rem; font-weight:800; line-height:1.15; }
.sav-pill .l { display:block; color:rgba(255,255,255,.75); font-size:.66rem; text-transform:uppercase; letter-spacing:.6px; margin-top:3px; }
.sav-pill.warnp { background:rgba(255,213,79,.22); border-color:rgba(255,213,79,.45); }

.sav-approve { display:inline-flex; align-items:center; gap:8px; padding:10px 16px; border-radius:10px; font-size:.85rem; font-weight:700;
               text-decoration:none; background:#fff; color:var(--g900); transition:all .16s; }
.sav-approve:hover { transform:translateY(-1px); box-shadow:0 4px 14px rgba(0,0,0,.16); }
.sav-approve svg { width:15px; height:15px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.sav-approve .cnt { background:#c62828; color:#fff; border-radius:20px; padding:1px 7px; font-size:.7rem; font-weight:800; }

.sav-card { background:#fff; border:1px solid var(--s-line); border-radius:var(--s-radius); box-shadow:var(--s-shadow); overflow:hidden; }
.sav-tools { display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap; padding:15px 18px; border-bottom:1px solid var(--s-line); }
.sav-tl, .sav-tr { display:flex; align-items:center; gap:9px; flex-wrap:wrap; }
.sav-search { position:relative; min-width:230px; }
.sav-search svg { position:absolute; left:11px; top:50%; transform:translateY(-50%); width:15px; height:15px; color:#94a3b8; fill:none; stroke:currentColor; stroke-width:2; }
.sav-search input { width:100%; padding:9px 12px 9px 34px; border:1.5px solid #d7e0d8; border-radius:9px; font-size:.875rem; font-family:inherit; }
.sav-search input:focus { outline:none; border-color:var(--g600); box-shadow:0 0 0 3px rgba(67,160,71,.13); }
.sav-select { padding:9px 12px; border:1.5px solid #d7e0d8; border-radius:9px; font-size:.875rem; font-family:inherit; background:#fff; cursor:pointer; }
.sav-select:focus { outline:none; border-color:var(--g600); }
.sav-count { font-size:.8rem; color:var(--s-muted); }

.sbtn { display:inline-flex; align-items:center; gap:7px; padding:9px 15px; border:none; border-radius:9px; font-size:.83rem;
        font-weight:600; font-family:inherit; cursor:pointer; text-decoration:none; transition:all .16s; white-space:nowrap; }
.sbtn svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.sbtn-outline { background:#fff; color:#475569; border:1.5px solid #d7e0d8; } .sbtn-outline:hover { background:#f1f5f9; }
.sbtn-pdf { background:#c62828; color:#fff; } .sbtn-pdf:hover { background:#a52020; }
.sbtn-csv { background:var(--g800); color:#fff; } .sbtn-csv:hover { background:var(--g900); }

.sav-wrap { overflow-x:auto; }
.sav-table { width:100%; border-collapse:collapse; }
.sav-table th { text-align:left; padding:11px 16px; font-size:.72rem; font-weight:700; color:var(--s-muted); text-transform:uppercase;
                letter-spacing:.5px; background:#f8fafb; border-bottom:1px solid var(--s-line); white-space:nowrap; }
.sav-table td { padding:12px 16px; font-size:.875rem; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
.sav-table tbody tr:hover { background:#f8fbf9; }
.sav-table tbody tr:last-child td { border-bottom:none; }
.sav-table .num { text-align:right; font-variant-numeric:tabular-nums; font-weight:700; }
.sav-acc { font-weight:700; color:var(--g800); text-decoration:none; font-variant-numeric:tabular-nums; }
.sav-acc:hover { text-decoration:underline; }
.sav-sub { font-size:.75rem; color:var(--s-muted); }
tr.is-dormant td { background:#fffdf5; }
tr.is-closed td { opacity:.6; }

.sbadge { display:inline-block; padding:3px 10px; border-radius:20px; font-size:.67rem; font-weight:800; text-transform:uppercase; letter-spacing:.4px; }
.sbadge.ok { background:#e8f5e9; color:#2e7d32; }
.sbadge.warn { background:#fff3e0; color:#e65100; }
.sbadge.mute { background:#eef2f6; color:#64748b; }

.sav-ic { width:30px; height:30px; border-radius:7px; display:inline-flex; align-items:center; justify-content:center; text-decoration:none;
          border:1px solid var(--s-line); background:#fff; color:#64748b; transition:all .16s; }
.sav-ic svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.sav-ic:hover { background:var(--g100); color:var(--g800); border-color:var(--g600); transform:translateY(-1px); }

.sav-pager { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; padding:14px 18px; border-top:1px solid var(--s-line); }
.sav-pager-info { font-size:.8rem; color:var(--s-muted); }
.sav-pages { display:flex; gap:5px; }
.sav-page { min-width:32px; height:32px; padding:0 8px; border:1.5px solid #d7e0d8; border-radius:7px; background:#fff; font-size:.82rem;
            font-weight:600; color:#475569; display:inline-flex; align-items:center; justify-content:center; text-decoration:none; transition:all .16s; }
.sav-page:hover { border-color:var(--g600); background:var(--g100); color:var(--g800); }
.sav-page.active { background:var(--g700); border-color:var(--g700); color:#fff; }
.sav-page.disabled { opacity:.38; pointer-events:none; }

.sav-empty { padding:52px 20px; text-align:center; color:var(--s-muted); }
.sav-empty svg { width:40px; height:40px; opacity:.35; margin-bottom:12px; fill:none; stroke:currentColor; stroke-width:1.6; }
.sav-empty p { margin:0 0 4px; font-size:.95rem; font-weight:600; color:#475569; }
.sav-alert { border-radius:10px; padding:12px 15px; font-size:.86rem; margin-bottom:14px; }
.sav-alert.ok { background:#e8f5e9; border:1px solid #a5d6a7; color:#1b5e20; }
.sav-alert.err { background:#ffebee; border:1px solid #ef9a9a; color:#b71c1c; }
@media (max-width:760px){ .sav-head{flex-direction:column;align-items:flex-start;} .sav-tools{flex-direction:column;align-items:stretch;} }
</style>

<main class="app-content sav" id="main-content">

    <div class="sav-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/><line x1="2" y1="12" x2="22" y2="12"/></svg>
                Savings accounts
            </h1>
            <p>Deposits, withdrawals and balances across the SACCO.</p>
        </div>
        <div class="sav-pills">
            <div class="sav-pill"><span class="n"><?= e((string) $totalAccounts) ?></span><span class="l">Accounts</span></div>
            <div class="sav-pill"><span class="n"><?= e($money($totalBalance)) ?></span><span class="l">Total held</span></div>
            <?php if ($dormantCount > 0): ?>
                <div class="sav-pill warnp"><span class="n"><?= e((string) $dormantCount) ?></span><span class="l">Dormant</span></div>
            <?php endif; ?>
            <?php if ($canApprove): ?>
                <a class="sav-approve" href="/savings/pending_withdrawals">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                    Approvals
                    <?php if ($pendingCount > 0): ?><span class="cnt"><?= e((string) $pendingCount) ?></span><?php endif; ?>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="sav-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="sav-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="sav-card">
        <form class="sav-tools" method="GET" action="/savings/accounts" id="sav-filter-form">
            <div class="sav-tl">
                <div class="sav-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" id="sav-q" value="<?= e($search) ?>" placeholder="Search account no, member name or no…" autocomplete="off">
                </div>

                <select name="product" class="sav-select" id="sav-product">
                    <option value="">All products</option>
                    <?php foreach ($products as $p): ?>
                        <option value="<?= e((string) $p['id']) ?>" <?= $productId === (int) $p['id'] ? 'selected' : '' ?>>
                            <?= e($p['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="status" class="sav-select" id="sav-status">
                    <option value="">All statuses</option>
                    <?php foreach ($validStatus as $s): ?>
                        <option value="<?= e($s) ?>" <?= $status === $s ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
                    <?php endforeach; ?>
                </select>

                <button type="submit" class="sbtn sbtn-outline" id="sav-apply">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                    Filter
                </button>

                <?php if ($search !== '' || $status !== null || $productId !== null): ?>
                    <a href="/savings/accounts" class="sbtn sbtn-outline">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                        Clear
                    </a>
                <?php endif; ?>

                <span class="sav-count"><?= e((string) $totalCount) ?> result<?= $totalCount === 1 ? '' : 's' ?></span>
            </div>

            <div class="sav-tr">
                <?php $qs = $linkWith([]); ?>
                <a class="sbtn sbtn-pdf" href="/savings/export<?= $qs === '' ? '?' : e($qs) . '&' ?>format=pdf">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    PDF
                </a>
                <a class="sbtn sbtn-csv" href="/savings/export<?= $qs === '' ? '?' : e($qs) . '&' ?>format=csv">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Excel / CSV
                </a>
            </div>
        </form>

        <?php if ($accounts === []): ?>
            <div class="sav-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><line x1="2" y1="12" x2="22" y2="12"/></svg>
                <p>No savings accounts found</p>
                <span><?= $search !== '' || $status !== null || $productId !== null
                    ? 'Try a different search or filter.'
                    : 'Accounts are opened automatically when a member is approved.' ?></span>
            </div>
        <?php else: ?>
            <div class="sav-wrap">
                <table class="sav-table">
                    <thead>
                        <tr>
                            <th>Account</th>
                            <th>Member</th>
                            <th>Product</th>
                            <th style="text-align:right">Balance</th>
                            <th>Status</th>
                            <th style="width:80px">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($accounts as $a): ?>
                            <tr class="<?= $a['status'] === 'dormant' ? 'is-dormant' : ($a['status'] === 'closed' ? 'is-closed' : '') ?>">
                                <td>
                                    <a class="sav-acc" href="/savings/view?uuid=<?= e($a['uuid']) ?>"><?= e($a['account_no']) ?></a>
                                    <div class="sav-sub">Opened <?= e(date('d M Y', strtotime((string) $a['opened_at']))) ?></div>
                                </td>
                                <td>
                                    <?= e($a['first_name'] . ' ' . $a['last_name']) ?>
                                    <div class="sav-sub"><?= e($a['member_no']) ?></div>
                                </td>
                                <td><?= e($a['product_name']) ?></td>
                                <td class="num"><?= e($money((int) $a['balance_minor'])) ?></td>
                                <td><span class="sbadge <?= e($statusBadge[$a['status']] ?? 'mute') ?>"><?= e($a['status']) ?></span></td>
                                <td>
                                    <a class="sav-ic" href="/savings/view?uuid=<?= e($a['uuid']) ?>" title="Open account" aria-label="Open account">
                                        <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                    </a>
                                    <a class="sav-ic" href="/members/view?uuid=<?= e($a['member_uuid']) ?>" title="Member profile" aria-label="Member profile">
                                        <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="sav-pager">
                <span class="sav-pager-info">
                    Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?>
                    · <?= e((string) $totalCount) ?> account<?= $totalCount === 1 ? '' : 's' ?>
                </span>
                <div class="sav-pages">
                    <?php $cur = $paginator->currentPage(); $last = $paginator->totalPages(); ?>
                    <a class="sav-page <?= $paginator->hasPrevious() ? '' : 'disabled' ?>"
                       href="<?= e($linkWith(['page' => (string) max(1, $cur - 1)])) ?>" aria-label="Previous page">&lsaquo;</a>
                    <?php
                    $from = max(1, $cur - 2);
                    $to = min($last, $from + 4);
                    $from = max(1, $to - 4);
                    for ($p = $from; $p <= $to; $p++):
                    ?>
                        <a class="sav-page <?= $p === $cur ? 'active' : '' ?>" href="<?= e($linkWith(['page' => (string) $p])) ?>"><?= e((string) $p) ?></a>
                    <?php endfor; ?>
                    <a class="sav-page <?= $paginator->hasNext() ? '' : 'disabled' ?>"
                       href="<?= e($linkWith(['page' => (string) min($last, $cur + 1)])) ?>" aria-label="Next page">&rsaquo;</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>

<script src="/js/savings-list.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
