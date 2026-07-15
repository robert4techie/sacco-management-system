<?php

declare(strict_types=1);

/**
 * src/guarantors/view.php (GET /guarantors/view?uuid={member_uuid})
 *
 * Everything one member is guaranteeing: the loans, the borrowers, the amount
 * pledged on each, and — the point of the page — whether their pledges are
 * covered by their own savings.
 *
 * Read-only. Guarantor relationships are created and released in the loan
 * application flow, not here.
 *
 * Like the list, this now reads status = 'accepted' (what add_guarantor_action
 * writes) rather than the non-existent 'active' the previous version looked for.
 * It shows released/declined guarantees too, but greys them out and excludes
 * them from exposure — history is useful, but only LIVE pledges are risk.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('guarantors.view');

const GUARANTOR_CONCENTRATION_THRESHOLD = 3;

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$canSeeSavings = RoleChecker::hasPermission((int) SessionManager::roleId(), 'savings.view');
$canSeeMember = RoleChecker::hasPermission((int) SessionManager::roleId(), 'members.view');

$uuid = $_GET['uuid'] ?? '';
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$member = Database::scoped(
    'SELECT id, uuid, member_no, first_name, last_name, phone, photo_path
     FROM members WHERE uuid = :uuid AND {tenant_scope}',
    ['uuid' => $uuid]
)->fetch();

if ($member === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$memberId = (int) $member['id'];

$guaranteed = Database::scoped(
    "SELECT lg.guaranteed_amount_minor, lg.status AS guarantee_status, lg.created_at,
            l.loan_no, l.uuid AS loan_uuid, l.principal_minor, l.outstanding_minor, l.status AS loan_status,
            CONCAT(bm.first_name, ' ', bm.last_name) AS borrower_name,
            bm.member_no AS borrower_no, bm.uuid AS borrower_uuid
     FROM loan_guarantors lg
     JOIN loans l ON l.id = lg.loan_id
     JOIN members bm ON bm.id = l.member_id
     WHERE lg.guarantor_member_id = :mid AND lg.{tenant_scope}
     ORDER BY FIELD(l.status,'disbursed','active','approved','pending','closed','rejected'), l.applied_at DESC",
    ['mid' => $memberId]
)->fetchAll();

// LIVE exposure only: an accepted pledge against a loan that is still out.
$activeExposure = 0;
$liveCount = 0;
foreach ($guaranteed as $g) {
    if ($g['guarantee_status'] === 'accepted' && in_array($g['loan_status'], ['disbursed', 'active'], true)) {
        $activeExposure += (int) $g['guaranteed_amount_minor'];
        $liveCount++;
    }
}

$savings = 0;
if ($canSeeSavings) {
    $savings = (int) Database::scoped(
        'SELECT COALESCE(SUM(balance_minor), 0) AS t FROM savings_accounts
         WHERE member_id = :m AND {tenant_scope}',
        ['m' => $memberId]
    )->fetch()['t'];
}

$pct = ($canSeeSavings && $savings > 0) ? (int) round($activeExposure / $savings * 100) : null;
$underCovered = $canSeeSavings && $activeExposure > $savings;
$concentrated = $liveCount >= GUARANTOR_CONCENTRATION_THRESHOLD;
$covClass = $pct === null ? 'bad' : ($pct > 100 ? 'bad' : ($pct > 75 ? 'warn' : 'ok'));

$loanBadge = [
    'active' => 'ok', 'disbursed' => 'ok', 'pending' => 'warn', 'approved' => 'info',
    'closed' => 'mute', 'rejected' => 'mute', 'defaulted' => 'bad',
];
$gBadge = ['accepted' => 'ok', 'pending' => 'warn', 'declined' => 'mute', 'released' => 'mute'];

$pageTitle = $member['first_name'] . ' ' . $member['last_name'] . ' — guarantees';
$activeNavItem = 'guarantors';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<style>
.gv { --g900:#1b5e20; --g800:#2e7d32; --g700:#388e3c; --g600:#43a047; --g100:#e8f5e9;
      --v-line:#e2e8f0; --v-muted:#64748b; --v-ink:#0f172a;
      --v-radius:14px; --v-shadow:0 1px 2px rgba(15,23,42,.04),0 4px 16px rgba(15,23,42,.06); }
.gv-back { display:inline-flex; align-items:center; gap:6px; color:var(--v-muted); text-decoration:none; font-size:.83rem; margin-bottom:14px; }
.gv-back:hover { color:var(--g800); }
.gv-back svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }

.gv-hero { background:linear-gradient(135deg,var(--g900) 0%,var(--g700) 100%); border-radius:var(--v-radius);
           padding:24px 28px; margin-bottom:18px; box-shadow:0 6px 22px rgba(27,94,32,.22);
           display:flex; align-items:center; gap:20px; flex-wrap:wrap; }
.gv-av { width:74px; height:74px; border-radius:14px; object-fit:cover; border:3px solid rgba(255,255,255,.32); flex-shrink:0; }
.gv-av-ph { width:74px; height:74px; border-radius:14px; background:rgba(255,255,255,.16); border:3px solid rgba(255,255,255,.28);
            display:flex; align-items:center; justify-content:center; color:#fff; font-size:1.7rem; font-weight:800; flex-shrink:0; }
.gv-id { flex:1; min-width:190px; }
.gv-id h1 { color:#fff; font-size:1.45rem; font-weight:800; margin:0 0 3px; }
.gv-id .no { color:rgba(255,255,255,.82); font-size:.88rem; font-weight:600; }
.gv-id .badges { margin-top:8px; display:flex; gap:6px; flex-wrap:wrap; }
.gv-actions { display:flex; gap:8px; flex-wrap:wrap; }
.gv-btn { display:inline-flex; align-items:center; gap:7px; padding:9px 15px; border-radius:9px; font-size:.83rem; font-weight:600;
          text-decoration:none; background:rgba(255,255,255,.16); color:#fff; border:1px solid rgba(255,255,255,.28); transition:all .16s; }
.gv-btn:hover { background:rgba(255,255,255,.26); }
.gv-btn svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }

.vb { display:inline-block; padding:4px 11px; border-radius:20px; font-size:.67rem; font-weight:800; text-transform:uppercase; letter-spacing:.4px; }
.vb.ghost { background:rgba(255,255,255,.18); color:#fff; }
.vb.alarm { background:#ffcdd2; color:#b71c1c; }
.vb.caution { background:#ffe0b2; color:#e65100; }
.vb.ok { background:#e8f5e9; color:#2e7d32; } .vb.warn { background:#fff3e0; color:#e65100; }
.vb.bad { background:#ffebee; color:#c62828; } .vb.mute { background:#eef2f6; color:#64748b; }
.vb.info { background:#e3f2fd; color:#1565c0; }

.gv-snap { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:13px; margin-bottom:18px; }
.gs { background:#fff; border:1px solid var(--v-line); border-radius:var(--v-radius); padding:15px 17px; box-shadow:var(--v-shadow); position:relative; overflow:hidden; }
.gs::before { content:""; position:absolute; left:0; top:0; bottom:0; width:3px; background:var(--g600); }
.gs.risk::before { background:#e53935; }
.gs .l { font-size:11.5px; font-weight:700; color:var(--v-muted); text-transform:uppercase; letter-spacing:.5px; }
.gs .v { font-size:19px; font-weight:800; color:var(--v-ink); margin-top:6px; letter-spacing:-.3px; }
.gs .s { font-size:11.5px; color:var(--v-muted); margin-top:3px; }

/* Coverage meter */
.cov-card { background:#fff; border:1px solid var(--v-line); border-radius:var(--v-radius); box-shadow:var(--v-shadow); padding:18px 20px; margin-bottom:18px; }
.cov-head { display:flex; align-items:baseline; justify-content:space-between; gap:10px; margin-bottom:10px; flex-wrap:wrap; }
.cov-head h2 { margin:0; font-size:.92rem; font-weight:700; color:var(--v-ink); }
.cov-val { font-size:1.05rem; font-weight:800; font-variant-numeric:tabular-nums; }
.cov-track { height:9px; border-radius:6px; background:#eef2f6; overflow:hidden; }
.cov-fillv { height:100%; border-radius:6px; }
.cov-ok .cov-val { color:var(--g800); }  .cov-ok .cov-fillv { background:var(--g600); }
.cov-warn .cov-val { color:#e65100; }    .cov-warn .cov-fillv { background:#fb8c00; }
.cov-bad .cov-val { color:#c62828; }     .cov-bad .cov-fillv { background:#e53935; }
.cov-legend { display:flex; justify-content:space-between; font-size:.75rem; color:var(--v-muted); margin-top:7px; }
.cov-msg { margin-top:11px; font-size:.83rem; padding:10px 13px; border-radius:9px; }
.cov-msg.bad { background:#ffebee; border:1px solid #ef9a9a; color:#b71c1c; }
.cov-msg.warn { background:#fff8e1; border:1px solid #ffe082; color:#8d6e00; }
.cov-msg.ok { background:#e8f5e9; border:1px solid #a5d6a7; color:#1b5e20; }

.gv-card { background:#fff; border:1px solid var(--v-line); border-radius:var(--v-radius); box-shadow:var(--v-shadow); overflow:hidden; }
.gv-card-head { display:flex; align-items:center; gap:9px; padding:14px 18px; border-bottom:1px solid var(--v-line); background:#f8fafb; }
.gv-card-head svg { width:16px; height:16px; color:var(--g700); fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.gv-card-head h2 { margin:0; font-size:.92rem; font-weight:700; color:var(--v-ink); }

.gv-wrap { overflow-x:auto; }
.gv-table { width:100%; border-collapse:collapse; }
.gv-table th { text-align:left; padding:11px 16px; font-size:.72rem; font-weight:700; color:var(--v-muted); text-transform:uppercase;
               letter-spacing:.5px; background:#f8fafb; border-bottom:1px solid var(--v-line); white-space:nowrap; }
.gv-table td { padding:12px 16px; font-size:.875rem; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
.gv-table tbody tr:last-child td { border-bottom:none; }
.gv-table tbody tr:hover { background:#f8fbf9; }
.gv-table tr.dead td { opacity:.55; }
.gv-table .num { text-align:right; font-variant-numeric:tabular-nums; font-weight:600; }
.gv-link { color:var(--g800); font-weight:600; text-decoration:none; }
.gv-link:hover { text-decoration:underline; }
.gv-sub { font-size:.75rem; color:var(--v-muted); }
.gv-empty { padding:48px 20px; text-align:center; color:var(--v-muted); }
.gv-empty p { margin:0 0 4px; font-size:.95rem; font-weight:600; color:#475569; }
</style>

<main class="app-content gv" id="main-content">

    <a href="/guarantors/list" class="gv-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to guarantors
    </a>

    <div class="gv-hero">
        <?php if (!empty($member['photo_path'])): ?>
            <img class="gv-av" src="/members/file?uuid=<?= e($member['uuid']) ?>&type=photo" alt="">
        <?php else: ?>
            <div class="gv-av-ph" aria-hidden="true"><?= e(strtoupper(substr((string) $member['first_name'], 0, 1))) ?></div>
        <?php endif; ?>

        <div class="gv-id">
            <h1><?= e($member['first_name'] . ' ' . $member['last_name']) ?></h1>
            <div class="no"><?= e($member['member_no']) ?></div>
            <div class="badges">
                <?php if ($underCovered): ?>
                    <span class="vb alarm">Under-covered</span>
                <?php endif; ?>
                <?php if ($concentrated): ?>
                    <span class="vb caution">Concentrated · <?= e((string) $liveCount) ?> live loans</span>
                <?php endif; ?>
                <?php if (!$underCovered && !$concentrated && $liveCount > 0): ?>
                    <span class="vb ghost">Within cover</span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($canSeeMember): ?>
            <div class="gv-actions">
                <a class="gv-btn" href="/members/view?uuid=<?= e($member['uuid']) ?>">
                    <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    Member profile
                </a>
            </div>
        <?php endif; ?>
    </div>

    <!-- Snapshot -->
    <div class="gv-snap">
        <div class="gs<?= $underCovered ? ' risk' : '' ?>">
            <div class="l">Live exposure</div>
            <div class="v"><?= e($money($activeExposure)) ?></div>
            <div class="s">Across <?= e((string) $liveCount) ?> live loan<?= $liveCount === 1 ? '' : 's' ?></div>
        </div>
        <?php if ($canSeeSavings): ?>
            <div class="gs">
                <div class="l">Own savings</div>
                <div class="v"><?= e($money($savings)) ?></div>
                <div class="s">What could be recovered from them</div>
            </div>
            <div class="gs<?= $underCovered ? ' risk' : '' ?>">
                <div class="l">Cover</div>
                <div class="v"><?= $pct === null ? 'No savings' : e((string) $pct) . '%' ?></div>
                <div class="s">Exposure as a share of savings</div>
            </div>
        <?php endif; ?>
        <div class="gs">
            <div class="l">Guarantees on record</div>
            <div class="v"><?= e((string) count($guaranteed)) ?></div>
            <div class="s">Including released and closed</div>
        </div>
    </div>

    <!-- Coverage meter -->
    <?php if ($canSeeSavings && $liveCount > 0): ?>
        <div class="cov-card cov-<?= e($covClass) ?>">
            <div class="cov-head">
                <h2>Can they cover what they've pledged?</h2>
                <span class="cov-val"><?= $pct === null ? 'No savings on record' : e((string) $pct) . '% of savings' ?></span>
            </div>
            <div class="cov-track">
                <div class="cov-fillv" style="width:<?= e((string) ($pct === null ? 100 : min(100, $pct))) ?>%"></div>
            </div>
            <div class="cov-legend">
                <span>Exposure <?= e($money($activeExposure)) ?></span>
                <span>Savings <?= e($money($savings)) ?></span>
            </div>

            <?php if ($pct === null): ?>
                <div class="cov-msg bad">
                    This member is guaranteeing <?= e($money($activeExposure)) ?> but holds <strong>no savings</strong> with the SACCO.
                    If the borrower defaults there is nothing here to recover against.
                </div>
            <?php elseif ($pct > 100): ?>
                <div class="cov-msg bad">
                    Pledged <strong><?= e($money($activeExposure - $savings)) ?> more</strong> than they hold in savings.
                    Their guarantee is only partly recoverable from their own balance.
                </div>
            <?php elseif ($pct > 75): ?>
                <div class="cov-msg warn">
                    Most of this member's savings are committed as guarantees. Consider that before they guarantee anything further.
                </div>
            <?php else: ?>
                <div class="cov-msg ok">
                    Their savings comfortably cover what they've pledged.
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- Guarantees -->
    <div class="gv-card">
        <div class="gv-card-head">
            <svg viewBox="0 0 24 24"><path d="M20.42 4.58a5.4 5.4 0 0 0-7.65 0l-.77.78-.77-.78a5.4 5.4 0 0 0-7.65 0C1.46 6.7 1.33 10.28 4 13l8 8 8-8c2.67-2.72 2.54-6.3.42-8.42z"/></svg>
            <h2>Loans guaranteed</h2>
        </div>

        <?php if ($guaranteed === []): ?>
            <div class="gv-empty">
                <p>Not guaranteeing anything</p>
                <span>This member isn't a guarantor on any loan.</span>
            </div>
        <?php else: ?>
            <div class="gv-wrap">
                <table class="gv-table">
                    <thead>
                        <tr>
                            <th>Loan</th>
                            <th>Borrower</th>
                            <th style="text-align:right">Guaranteed</th>
                            <th style="text-align:right">Outstanding</th>
                            <th>Loan status</th>
                            <th>Pledge</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($guaranteed as $g): ?>
                            <?php
                            $isLive = $g['guarantee_status'] === 'accepted'
                                && in_array($g['loan_status'], ['disbursed', 'active'], true);
                            ?>
                            <tr class="<?= $isLive ? '' : 'dead' ?>">
                                <td><a class="gv-link" href="/loans/view?uuid=<?= e($g['loan_uuid']) ?>"><?= e($g['loan_no']) ?></a></td>
                                <td>
                                    <?php if ($canSeeMember): ?>
                                        <a class="gv-link" href="/members/view?uuid=<?= e($g['borrower_uuid']) ?>"><?= e($g['borrower_name']) ?></a>
                                    <?php else: ?>
                                        <?= e($g['borrower_name']) ?>
                                    <?php endif; ?>
                                    <div class="gv-sub"><?= e($g['borrower_no']) ?></div>
                                </td>
                                <td class="num"><?= e($money((int) $g['guaranteed_amount_minor'])) ?></td>
                                <td class="num" style="font-weight:500;"><?= e($money((int) $g['outstanding_minor'])) ?></td>
                                <td><span class="vb <?= e($loanBadge[$g['loan_status']] ?? 'mute') ?>"><?= e($g['loan_status']) ?></span></td>
                                <td><span class="vb <?= e($gBadge[$g['guarantee_status']] ?? 'mute') ?>"><?= e($g['guarantee_status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
