<?php

declare(strict_types=1);

/**
 * src/members/view.php — the member profile.
 *
 * Shows who the member is, their financial position with the SACCO, their
 * documents, and (where applicable) the approval and portal-access controls.
 *
 * Two things worth knowing about the security model here:
 *
 *  1. The approve/reject controls are hidden unless the viewer holds
 *     members.approve AND is not the person who registered this member. That
 *     hiding is UX only — the maker-checker rule is genuinely enforced in
 *     approve_action.php / reject_action.php, where it cannot be bypassed by
 *     crafting a request.
 *  2. Photos and documents are served through the authenticated streaming
 *     endpoint (/members/file), never a direct storage URL, so every byte read
 *     re-checks auth, permission and tenant ownership.
 *
 * The financial snapshot is permission-gated per section: a user who cannot see
 * savings simply doesn't get the savings figures.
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
use App\Core\Money;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('members.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$roleId = (int) SessionManager::roleId();

$memberUuid = $_GET['uuid'] ?? '';
if (!Uuid::isValid($memberUuid)) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$member = Database::scoped(
    'SELECT m.*, creator.full_name AS created_by_name, approver.full_name AS approved_by_name
     FROM members m
     LEFT JOIN users creator ON creator.id = m.created_by
     LEFT JOIN users approver ON approver.id = m.approved_by
     WHERE m.uuid = :uuid AND m.{tenant_scope}',
    ['uuid' => $memberUuid]
)->fetch();

if ($member === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$memberId = (int) $member['id'];
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$fmt = static fn (int $minor): string => Money::fromMinorUnits($minor, $currency, $decimals)->format();

$canApprove = RoleChecker::hasPermission($roleId, 'members.approve')
    && (int) $member['created_by'] !== (int) SessionManager::userId()
    && $member['status'] === 'pending_approval';

$isOwnRegistrationPending = $member['status'] === 'pending_approval'
    && (int) $member['created_by'] === (int) SessionManager::userId();

$canSeeSavings = RoleChecker::hasPermission($roleId, 'savings.view');
$canSeeLoans = RoleChecker::hasPermission($roleId, 'loans.view');
$canSeeShares = RoleChecker::hasPermission($roleId, 'shares.view');
$canManagePortal = RoleChecker::hasPermission($roleId, 'members.manage_portal');

// ── Financial snapshot (each part gated by its own permission) ──────────
$savingsTotal = 0;
$savingsAccounts = [];
if ($canSeeSavings) {
    $savingsAccounts = Database::scoped(
        "SELECT uuid, account_no, balance_minor, status FROM savings_accounts
         WHERE member_id = :m AND {tenant_scope} ORDER BY opened_at",
        ['m' => $memberId]
    )->fetchAll();
    foreach ($savingsAccounts as $a) {
        $savingsTotal += (int) $a['balance_minor'];
    }
}

$loanOutstanding = 0;
$loans = [];
if ($canSeeLoans) {
    $loans = Database::scoped(
        "SELECT uuid, loan_no, principal_minor, outstanding_minor, status
         FROM loans WHERE member_id = :m AND {tenant_scope} ORDER BY applied_at DESC LIMIT 5",
        ['m' => $memberId]
    )->fetchAll();
    $loanOutstanding = (int) Database::scoped(
        "SELECT COALESCE(SUM(outstanding_minor),0) AS t FROM loans
         WHERE member_id = :m AND status IN ('active','disbursed') AND {tenant_scope}",
        ['m' => $memberId]
    )->fetch()['t'];
}

$sharesValue = 0;
$sharesHeld = 0;
if ($canSeeShares) {
    $sh = Database::scoped(
        "SELECT COALESCE(SUM(ms.shares_held),0) AS held,
                COALESCE(SUM(ms.shares_held * sp.share_value_minor),0) AS val
         FROM member_shares ms
         JOIN share_products sp ON sp.id = ms.product_id
         WHERE ms.member_id = :m AND ms.{tenant_scope}",
        ['m' => $memberId]
    )->fetch();
    $sharesHeld = (int) ($sh['held'] ?? 0);
    $sharesValue = (int) ($sh['val'] ?? 0);
}

$badgeClass = [
    'active' => 'ok', 'pending_approval' => 'warn', 'inactive' => 'mute',
    'suspended' => 'bad', 'rejected' => 'bad',
];
$statusClass = $badgeClass[$member['status']] ?? 'mute';
$isSelfReg = ($member['source'] ?? 'staff') === 'self_registration';

$pageTitle = $member['first_name'] . ' ' . $member['last_name'];
$activeNavItem = 'members';
$successMessage = flash_get('members_success');
$errorMessage = flash_get('members_error');
$portalCreds = flash_get('members_portal_credentials');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<style>
.prof { --g900:#1b5e20; --g800:#2e7d32; --g700:#388e3c; --g600:#43a047; --g100:#e8f5e9;
        --p-line:#e2e8f0; --p-muted:#64748b; --p-ink:#0f172a;
        --p-radius:14px; --p-shadow:0 1px 2px rgba(15,23,42,.04),0 4px 16px rgba(15,23,42,.06); }
.prof-back { display:inline-flex; align-items:center; gap:6px; color:var(--p-muted); text-decoration:none; font-size:.83rem; margin-bottom:14px; }
.prof-back:hover { color:var(--g800); }
.prof-back svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }

/* Hero */
.prof-hero { background:linear-gradient(135deg,var(--g900) 0%,var(--g700) 100%); border-radius:var(--p-radius);
             padding:24px 28px; margin-bottom:18px; box-shadow:0 6px 22px rgba(27,94,32,.22);
             display:flex; align-items:center; gap:22px; flex-wrap:wrap; }
.prof-avatar { width:88px; height:88px; border-radius:16px; object-fit:cover; border:3px solid rgba(255,255,255,.32); flex-shrink:0; }
.prof-avatar-ph { width:88px; height:88px; border-radius:16px; background:rgba(255,255,255,.16); border:3px solid rgba(255,255,255,.28);
                  display:flex; align-items:center; justify-content:center; color:#fff; font-size:2rem; font-weight:800; flex-shrink:0; }
.prof-id { flex:1; min-width:200px; }
.prof-id h1 { color:#fff; font-size:1.55rem; font-weight:800; margin:0 0 3px; letter-spacing:.2px; }
.prof-id .no { color:rgba(255,255,255,.82); font-size:.9rem; font-weight:600; }
.prof-id .badges { margin-top:9px; display:flex; gap:7px; flex-wrap:wrap; }
.prof-hero-actions { display:flex; gap:8px; flex-wrap:wrap; }

.p-badge { display:inline-block; padding:4px 11px; border-radius:20px; font-size:.68rem; font-weight:800; text-transform:uppercase; letter-spacing:.4px; }
.p-badge.ok { background:#e8f5e9; color:#2e7d32; } .p-badge.warn { background:#fff3e0; color:#e65100; }
.p-badge.bad { background:#ffebee; color:#c62828; } .p-badge.mute { background:#eef2f6; color:#475569; }
.p-badge.ghost { background:rgba(255,255,255,.18); color:#fff; }

.p-btn { display:inline-flex; align-items:center; gap:7px; padding:9px 15px; border:none; border-radius:9px;
         font-size:.83rem; font-weight:600; font-family:inherit; cursor:pointer; text-decoration:none; transition:all .16s; }
.p-btn svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.p-btn-light { background:rgba(255,255,255,.16); color:#fff; border:1px solid rgba(255,255,255,.28); }
.p-btn-light:hover { background:rgba(255,255,255,.26); }
.p-btn-primary { background:var(--g700); color:#fff; } .p-btn-primary:hover { background:var(--g800); }
.p-btn-danger { background:#fff; color:#c62828; border:1.5px solid #ef9a9a; } .p-btn-danger:hover { background:#ffebee; }
.p-btn-outline { background:#fff; color:#475569; border:1.5px solid #d7e0d8; } .p-btn-outline:hover { background:#f1f5f9; }

/* Snapshot stat cards */
.prof-snap { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:13px; margin-bottom:18px; }
.snap { background:#fff; border:1px solid var(--p-line); border-radius:var(--p-radius); padding:15px 17px; box-shadow:var(--p-shadow); position:relative; overflow:hidden; }
.snap::before { content:""; position:absolute; left:0; top:0; bottom:0; width:3px; background:var(--g600); }
.snap .l { font-size:11.5px; font-weight:700; color:var(--p-muted); text-transform:uppercase; letter-spacing:.5px; }
.snap .v { font-size:19px; font-weight:800; color:var(--p-ink); margin-top:6px; letter-spacing:-.3px; }
.snap .s { font-size:11.5px; color:var(--p-muted); margin-top:2px; }

/* Cards + detail grid */
.prof-cols { display:grid; grid-template-columns:1.15fr .85fr; gap:16px; align-items:start; }
@media (max-width:960px) { .prof-cols { grid-template-columns:1fr; } }
.p-card { background:#fff; border:1px solid var(--p-line); border-radius:var(--p-radius); box-shadow:var(--p-shadow); margin-bottom:16px; overflow:hidden; }
.p-card-head { display:flex; align-items:center; gap:9px; padding:14px 18px; border-bottom:1px solid var(--p-line); background:#f8fafb; }
.p-card-head svg { width:16px; height:16px; color:var(--g700); fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.p-card-head h2 { margin:0; font-size:.92rem; font-weight:700; color:var(--p-ink); }
.p-card-body { padding:6px 18px 14px; }

.d-row { display:flex; gap:14px; padding:10px 0; border-bottom:1px solid #f1f5f9; }
.d-row:last-child { border-bottom:none; }
.d-label { width:140px; flex-shrink:0; font-size:.8rem; color:var(--p-muted); }
.d-val { font-size:.875rem; color:var(--p-ink); font-weight:500; word-break:break-word; }

/* Doc links */
.doc-link { display:flex; align-items:center; gap:10px; padding:10px 12px; border:1px solid var(--p-line); border-radius:10px;
            text-decoration:none; color:var(--p-ink); font-size:.85rem; margin-bottom:8px; transition:all .16s; }
.doc-link:hover { border-color:var(--g600); background:var(--g100); color:var(--g800); }
.doc-link svg { width:16px; height:16px; color:var(--g700); fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; flex-shrink:0; }
.doc-none { font-size:.83rem; color:var(--p-muted); padding:8px 0; }

/* Mini table (accounts/loans) */
.mini { width:100%; border-collapse:collapse; }
.mini th { text-align:left; padding:8px 0; font-size:.7rem; font-weight:700; color:var(--p-muted); text-transform:uppercase; letter-spacing:.4px; border-bottom:1px solid var(--p-line); }
.mini td { padding:9px 0; font-size:.84rem; border-bottom:1px solid #f1f5f9; }
.mini tr:last-child td { border-bottom:none; }
.mini a { color:var(--g800); font-weight:600; text-decoration:none; }
.mini a:hover { text-decoration:underline; }
.mini .num { text-align:right; font-weight:600; }

.p-alert { border-radius:10px; padding:12px 15px; font-size:.86rem; margin-bottom:14px; }
.p-alert.info { background:#e8f5e9; border:1px solid #a5d6a7; color:#1b5e20; }
.p-alert.err  { background:#ffebee; border:1px solid #ef9a9a; color:#b71c1c; }
.p-alert.warn { background:#fff8e1; border:1px solid #ffe082; color:#8d6e00; }

.p-actions-row { display:flex; gap:10px; align-items:flex-start; flex-wrap:wrap; }
.p-input { padding:9px 12px; border:1.5px solid #d7e0d8; border-radius:9px; font-size:.85rem; font-family:inherit; }
.p-input:focus { outline:none; border-color:var(--g600); box-shadow:0 0 0 3px rgba(67,160,71,.13); }
.p-cred { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; user-select:all; font-weight:700; }
</style>

<main class="app-content prof" id="main-content">

    <a href="/members/list" class="prof-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to members
    </a>

    <!-- Hero -->
    <div class="prof-hero">
        <?php if (!empty($member['photo_path'])): ?>
            <img class="prof-avatar" src="/members/file?uuid=<?= e($member['uuid']) ?>&type=photo" alt="Member photo">
        <?php else: ?>
            <div class="prof-avatar-ph" aria-hidden="true"><?= e(strtoupper(substr((string) $member['first_name'], 0, 1))) ?></div>
        <?php endif; ?>

        <div class="prof-id">
            <h1><?= e($member['first_name'] . ' ' . $member['last_name']) ?></h1>
            <div class="no"><?= e($member['member_no']) ?></div>
            <div class="badges">
                <span class="p-badge <?= e($statusClass) ?>"><?= e(str_replace('_', ' ', $member['status'])) ?></span>
                <?php if ($isSelfReg): ?>
                    <span class="p-badge ghost">Self-registered</span>
                <?php endif; ?>
                <?php if ((int) ($member['portal_enabled'] ?? 0) === 1): ?>
                    <span class="p-badge ghost">Portal enabled</span>
                <?php endif; ?>
            </div>
        </div>

        <div class="prof-hero-actions">
            <a class="p-btn p-btn-light" href="/documents/statement?member=<?= e($member['uuid']) ?>">
                <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                Statement (PDF)
            </a>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="p-alert info"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="p-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <?php if ($isOwnRegistrationPending): ?>
        <div class="p-alert warn">
            This member is awaiting approval. Because <strong>you</strong> registered them, a different manager must approve —
            that separation is the point of maker-checker.
        </div>
    <?php endif; ?>

    <!-- Financial snapshot -->
    <?php if ($canSeeSavings || $canSeeLoans || $canSeeShares): ?>
        <div class="prof-snap">
            <?php if ($canSeeSavings): ?>
                <div class="snap">
                    <div class="l">Savings balance</div>
                    <div class="v"><?= e($fmt($savingsTotal)) ?></div>
                    <div class="s"><?= e((string) count($savingsAccounts)) ?> account<?= count($savingsAccounts) === 1 ? '' : 's' ?></div>
                </div>
            <?php endif; ?>
            <?php if ($canSeeLoans): ?>
                <div class="snap">
                    <div class="l">Loan outstanding</div>
                    <div class="v"><?= e($fmt($loanOutstanding)) ?></div>
                    <div class="s"><?= e((string) count($loans)) ?> loan<?= count($loans) === 1 ? '' : 's' ?> on record</div>
                </div>
            <?php endif; ?>
            <?php if ($canSeeShares): ?>
                <div class="snap">
                    <div class="l">Shares</div>
                    <div class="v"><?= e($fmt($sharesValue)) ?></div>
                    <div class="s"><?= e(number_format($sharesHeld)) ?> share<?= $sharesHeld === 1 ? '' : 's' ?> held</div>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="prof-cols">
        <!-- LEFT column -->
        <div>
            <!-- Personal details -->
            <div class="p-card">
                <div class="p-card-head">
                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <h2>Personal details</h2>
                </div>
                <div class="p-card-body">
                    <?php
                    $fields = [
                        'Member No' => $member['member_no'],
                        'National ID' => $member['national_id'],
                        'Phone' => $member['phone'],
                        'Email' => $member['email'] ?: '—',
                    ];
                    if (!empty($member['gender'])) {
                        $fields['Gender'] = ucfirst((string) $member['gender']);
                    }
                    if (!empty($member['date_of_birth'])) {
                        $fields['Date of birth'] = $member['date_of_birth'];
                    }
                    if (!empty($member['physical_address'])) {
                        $fields['Address'] = $member['physical_address'];
                    }
                    if (!empty($member['next_of_kin_name'])) {
                        $fields['Next of kin'] = $member['next_of_kin_name']
                            . (!empty($member['next_of_kin_phone']) ? ' · ' . $member['next_of_kin_phone'] : '');
                    }
                    foreach ($fields as $label => $value):
                    ?>
                        <div class="d-row">
                            <div class="d-label"><?= e($label) ?></div>
                            <div class="d-val"><?= e((string) $value) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Savings accounts -->
            <?php if ($canSeeSavings): ?>
                <div class="p-card">
                    <div class="p-card-head">
                        <svg viewBox="0 0 24 24"><path d="M19 5c-1.5 0-2.8 1.4-3 2-3.5-1.5-11-.3-11 5 0 1.8 0 3 2 4.5V20h4v-2h3v2h4v-4c1-.5 1.7-1 2-2h2v-4h-2c0-1-.5-1.5-1-2V5z"/></svg>
                        <h2>Savings accounts</h2>
                    </div>
                    <div class="p-card-body">
                        <?php if ($savingsAccounts === []): ?>
                            <div class="doc-none">No savings account yet. One is opened automatically when a member is approved.</div>
                        <?php else: ?>
                            <table class="mini">
                                <thead><tr><th>Account</th><th>Status</th><th class="num">Balance</th></tr></thead>
                                <tbody>
                                <?php foreach ($savingsAccounts as $a): ?>
                                    <tr>
                                        <td><a href="/savings/view?uuid=<?= e($a['uuid']) ?>"><?= e($a['account_no']) ?></a></td>
                                        <td><span class="p-badge <?= $a['status'] === 'active' ? 'ok' : 'mute' ?>"><?= e($a['status']) ?></span></td>
                                        <td class="num"><?= e($fmt((int) $a['balance_minor'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Loans -->
            <?php if ($canSeeLoans): ?>
                <div class="p-card">
                    <div class="p-card-head">
                        <svg viewBox="0 0 24 24"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                        <h2>Loans</h2>
                    </div>
                    <div class="p-card-body">
                        <?php if ($loans === []): ?>
                            <div class="doc-none">No loans on record for this member.</div>
                        <?php else: ?>
                            <table class="mini">
                                <thead><tr><th>Loan No</th><th>Status</th><th class="num">Outstanding</th></tr></thead>
                                <tbody>
                                <?php foreach ($loans as $l): ?>
                                    <tr>
                                        <td><a href="/loans/view?uuid=<?= e($l['uuid']) ?>"><?= e($l['loan_no']) ?></a></td>
                                        <td>
                                            <span class="p-badge <?= in_array($l['status'], ['active', 'disbursed'], true) ? 'ok' : ($l['status'] === 'pending' ? 'warn' : ($l['status'] === 'defaulted' ? 'bad' : 'mute')) ?>">
                                                <?= e($l['status']) ?>
                                            </span>
                                        </td>
                                        <td class="num"><?= e($fmt((int) $l['outstanding_minor'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- RIGHT column -->
        <div>
            <!-- Approval decision -->
            <?php if ($canApprove): ?>
                <div class="p-card">
                    <div class="p-card-head">
                        <svg viewBox="0 0 24 24"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                        <h2>Approval decision</h2>
                    </div>
                    <div class="p-card-body">
                        <p style="font-size:.83rem; color:var(--p-muted); margin:8px 0 14px;">
                            Approving activates the member and opens their savings account in the same transaction.
                        </p>
                        <div class="p-actions-row">
                            <form method="POST" action="/members/approve">
                                <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('members.approve')) ?>">
                                <input type="hidden" name="uuid" value="<?= e($member['uuid']) ?>">
                                <button type="submit" class="p-btn p-btn-primary">
                                    <svg viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>
                                    Approve &amp; activate
                                </button>
                            </form>
                        </div>
                        <form method="POST" action="/members/reject" style="margin-top:12px;">
                            <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('members.reject')) ?>">
                            <input type="hidden" name="uuid" value="<?= e($member['uuid']) ?>">
                            <div class="p-actions-row">
                                <input type="text" name="reason" class="p-input" placeholder="Reason for rejection" required style="flex:1; min-width:150px;">
                                <button type="submit" class="p-btn p-btn-danger">
                                    <svg viewBox="0 0 24 24"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                    Reject
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Documents -->
            <div class="p-card">
                <div class="p-card-head">
                    <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    <h2>Documents</h2>
                </div>
                <div class="p-card-body">
                    <?php
                    $docs = [
                        'id_document' => 'National ID / passport',
                        'signature' => 'Signature specimen',
                        'proof_of_address' => 'Proof of address',
                    ];
                    $anyDoc = false;
                    foreach ($docs as $type => $label):
                        $col = $type . '_path';
                        if (empty($member[$col])) {
                            continue;
                        }
                        $anyDoc = true;
                    ?>
                        <a class="doc-link" href="/members/file?uuid=<?= e($member['uuid']) ?>&type=<?= e($type) ?>" target="_blank" rel="noopener">
                            <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                            <?= e($label) ?>
                        </a>
                    <?php endforeach; ?>
                    <?php if (!$anyDoc): ?>
                        <div class="doc-none">No documents on file.</div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Registration audit -->
            <div class="p-card">
                <div class="p-card-head">
                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <h2>Registration</h2>
                </div>
                <div class="p-card-body">
                    <?php
                    $audit = [
                        'Registered by' => $isSelfReg ? 'Self-registered (online)' : ($member['created_by_name'] ?? '—'),
                        'Registered on' => $member['created_at'],
                    ];
                    if ($member['status'] === 'active') {
                        $audit['Approved by'] = $member['approved_by_name'] ?? '—';
                        $audit['Approved on'] = $member['approved_at'] ?? '—';
                    }
                    if ($member['status'] === 'rejected') {
                        $audit['Rejection reason'] = $member['rejection_reason'] ?? '—';
                    }
                    foreach ($audit as $label => $value):
                    ?>
                        <div class="d-row">
                            <div class="d-label"><?= e($label) ?></div>
                            <div class="d-val"><?= e((string) $value) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Portal access -->
            <?php if ($canManagePortal && $member['status'] === 'active'): ?>
                <div class="p-card">
                    <div class="p-card-head">
                        <svg viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <h2>Member portal access</h2>
                    </div>
                    <div class="p-card-body">
                        <?php if (is_array($portalCreds) && isset($portalCreds['password'])): ?>
                            <div class="p-alert info" style="margin:10px 0 14px;">
                                <strong>Temporary credentials — shown once.</strong><br>
                                Login: <span class="p-cred"><?= e($portalCreds['login']) ?></span><br>
                                Password: <span class="p-cred"><?= e($portalCreds['password']) ?></span><br>
                                <span style="font-size:12px;">They must change it on first sign-in at <strong>/portal/login</strong>.</span>
                            </div>
                        <?php endif; ?>

                        <?php if ((int) ($member['portal_enabled'] ?? 0) === 1): ?>
                            <p style="font-size:.83rem; color:var(--p-muted); margin:8px 0 14px;">
                                Portal access is <strong style="color:var(--g800);">enabled</strong>. They sign in at
                                <strong>/portal/login</strong> as <?= e($member['email'] ?: $member['member_no']) ?>.
                            </p>
                            <div class="p-actions-row">
                                <form method="POST" action="/members/portal_access" data-guard-resubmit>
                                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('members.portal_access')) ?>">
                                    <input type="hidden" name="uuid" value="<?= e($member['uuid']) ?>">
                                    <input type="hidden" name="action" value="reset">
                                    <button type="submit" class="p-btn p-btn-outline">
                                        <svg viewBox="0 0 24 24"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                                        Reset password
                                    </button>
                                </form>
                                <form method="POST" action="/members/portal_access" data-guard-resubmit>
                                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('members.portal_access')) ?>">
                                    <input type="hidden" name="uuid" value="<?= e($member['uuid']) ?>">
                                    <input type="hidden" name="action" value="disable">
                                    <button type="submit" class="p-btn p-btn-danger">
                                        <svg viewBox="0 0 24 24"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                                        Disable access
                                    </button>
                                </form>
                            </div>
                        <?php else: ?>
                            <p style="font-size:.83rem; color:var(--p-muted); margin:8px 0 14px;">
                                Give this member online access to view their savings, loans and shares. A temporary password is generated and shown once.
                            </p>
                            <form method="POST" action="/members/enable_portal" data-guard-resubmit>
                                <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('members.enable_portal')) ?>">
                                <input type="hidden" name="uuid" value="<?= e($member['uuid']) ?>">
                                <button type="submit" class="p-btn p-btn-primary">
                                    <svg viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                    Enable portal access
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>




