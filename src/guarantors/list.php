<?php

declare(strict_types=1);

/**
 * src/guarantors/list.php (GET /guarantors/list)
 *
 * Guarantor exposure across the SACCO — a RISK view, not a registry. Guaranteeing
 * is captured per loan in the loan application flow; this turns it around to ask
 * "who is on the hook, for how much, and can they actually cover it?"
 *
 * BUG FIX (this rewrite): the previous version filtered on `lg.status = 'active'`.
 * That is not a value in the loan_guarantors.status ENUM
 * ('pending','accepted','declined','released'), and add_guarantor_action.php
 * writes 'accepted'. The old query therefore matched ZERO rows and this page was
 * permanently empty regardless of real exposure. We now filter on 'accepted',
 * which is what the rest of the system (e.g. disburse_action.php) already checks.
 *
 * Two risks are surfaced, because a bare total hides both:
 *   UNDER-COVERED  — the member has guaranteed more than their own savings.
 *                    If the borrower defaults, the SACCO cannot simply recover
 *                    from the guarantor's balance.
 *   CONCENTRATED   — the member is guaranteeing several live loans at once.
 *                    One person underwriting much of the book is a single point
 *                    of failure even if each individual guarantee looks fine.
 *
 * Savings-derived columns are gated on savings.view, so a user who may not see
 * savings balances elsewhere cannot infer them here.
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
require_permission('guarantors.view');

/** A member guaranteeing this many live loans is flagged as concentrated risk. */
const GUARANTOR_CONCENTRATION_THRESHOLD = 3;

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$canSeeSavings = RoleChecker::hasPermission((int) SessionManager::roleId(), 'savings.view');

$search = trim((string) ($_GET['q'] ?? ''));
$search = mb_substr($search, 0, 100);

$validRisk = ['under_covered', 'concentrated'];
$riskFilter = $_GET['risk'] ?? '';
$riskFilter = in_array($riskFilter, $validRisk, true) ? $riskFilter : null;

// Live exposure only: an 'accepted' guarantee on a loan that is still out.
// A 'released' guarantee, or one on a closed loan, is not exposure any more.
$conditions = ["lg.status = 'accepted'", "l.status IN ('disbursed','active')", 'lg.{tenant_scope}'];
$params = [];

if ($search !== '') {
    // Distinct placeholders per position — PDO/MySQL cannot bind one named
    // placeholder to several positions in the same statement (SQLSTATE[HY093]).
    $conditions[] = '(m.member_no LIKE :q_no OR m.first_name LIKE :q_fn OR m.last_name LIKE :q_ln)';
    $like = '%' . $search . '%';
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_ln'] = $like;
}
$where = implode(' AND ', $conditions);

// Savings are summed in a correlated subquery rather than a JOIN: joining
// savings_accounts would multiply the guarantee rows before SUM() and inflate
// every exposure figure.
$savingsExpr = "COALESCE((SELECT SUM(sa.balance_minor) FROM savings_accounts sa
                          WHERE sa.member_id = m.id AND sa.tenant_id = lg.tenant_id), 0)";

$having = '';
if ($riskFilter === 'under_covered') {
    $having = 'HAVING total_exposure_minor > savings_minor';
} elseif ($riskFilter === 'concentrated') {
    $having = 'HAVING loans_guaranteed >= ' . GUARANTOR_CONCENTRATION_THRESHOLD;
}

$baseSelect =
    "SELECT lg.guarantor_member_id,
            m.uuid AS member_uuid, m.member_no,
            CONCAT(m.first_name, ' ', m.last_name) AS member_name,
            COUNT(*) AS loans_guaranteed,
            SUM(lg.guaranteed_amount_minor) AS total_exposure_minor,
            {$savingsExpr} AS savings_minor
     FROM loan_guarantors lg
     JOIN loans l ON l.id = lg.loan_id
     JOIN members m ON m.id = lg.guarantor_member_id
     WHERE {$where}
     GROUP BY lg.guarantor_member_id, m.id, m.uuid, m.member_no, member_name
     {$having}";

// Count through a wrapper so the HAVING clause is respected.
$totalCount = (int) Database::scoped(
    "SELECT COUNT(*) AS c FROM ({$baseSelect}) AS t",
    $params
)->fetch()['c'];

$paginator = Paginator::fromRequest($totalCount, 25);

$rows = Database::scoped(
    $baseSelect . ' ORDER BY total_exposure_minor DESC
     LIMIT ' . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

// Headline figures across ALL live exposure (unfiltered), so the pills describe
// the SACCO's position rather than the current view.
$summary = Database::scoped(
    "SELECT COUNT(DISTINCT lg.guarantor_member_id) AS guarantors,
            COALESCE(SUM(lg.guaranteed_amount_minor), 0) AS exposure
     FROM loan_guarantors lg
     JOIN loans l ON l.id = lg.loan_id
     WHERE lg.status = 'accepted' AND l.status IN ('disbursed','active') AND lg.{tenant_scope}"
)->fetch();

$totalGuarantors = (int) ($summary['guarantors'] ?? 0);
$totalExposure = (int) ($summary['exposure'] ?? 0);

// How many are under-covered? (Only meaningful — and only shown — with savings.view.)
$atRisk = 0;
if ($canSeeSavings) {
    $atRisk = (int) Database::scoped(
        "SELECT COUNT(*) AS c FROM (
            SELECT lg.guarantor_member_id,
                   SUM(lg.guaranteed_amount_minor) AS exp_minor,
                   COALESCE((SELECT SUM(sa.balance_minor) FROM savings_accounts sa
                             WHERE sa.member_id = m.id AND sa.tenant_id = lg.tenant_id), 0) AS sav_minor
            FROM loan_guarantors lg
            JOIN loans l ON l.id = lg.loan_id
            JOIN members m ON m.id = lg.guarantor_member_id
            WHERE lg.status = 'accepted' AND l.status IN ('disbursed','active') AND lg.{tenant_scope}
            GROUP BY lg.guarantor_member_id, m.id
            HAVING exp_minor > sav_minor
        ) AS t"
    )->fetch()['c'];
}

/** Preserve filters across links. */
$linkWith = static function (array $overrides) use ($search, $riskFilter): string {
    $q = array_filter([
        'q' => $overrides['q'] ?? ($search !== '' ? $search : null),
        'risk' => $overrides['risk'] ?? $riskFilter,
        'page' => $overrides['page'] ?? null,
    ], static fn ($v) => $v !== null && $v !== '');
    return $q === [] ? '' : '?' . http_build_query($q);
};

$pageTitle = 'Guarantors';
$activeNavItem = 'guarantors';
$errorMessage = flash_get('guarantors_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<style>
.gua { --g900:#1b5e20; --g800:#2e7d32; --g700:#388e3c; --g600:#43a047; --g100:#e8f5e9;
       --u-line:#e2e8f0; --u-muted:#64748b; --u-ink:#0f172a;
       --u-radius:14px; --u-shadow:0 1px 2px rgba(15,23,42,.04),0 4px 16px rgba(15,23,42,.06); }

.gua-head { background:linear-gradient(135deg,var(--g900) 0%,var(--g700) 100%); border-radius:var(--u-radius);
            padding:24px 28px; display:flex; align-items:center; justify-content:space-between;
            flex-wrap:wrap; gap:20px; margin-bottom:18px; box-shadow:0 6px 22px rgba(27,94,32,.22); }
.gua-head h1 { color:#fff; font-size:1.5rem; font-weight:800; margin:0; display:flex; align-items:center; gap:10px; }
.gua-head h1 svg { width:21px; height:21px; opacity:.9; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.gua-head p { color:rgba(255,255,255,.8); font-size:.88rem; margin:5px 0 0; }
.gua-pills { display:flex; gap:10px; flex-wrap:wrap; }
.gua-pill { background:rgba(255,255,255,.14); border:1px solid rgba(255,255,255,.18); border-radius:11px; padding:9px 16px; text-align:center; min-width:86px; }
.gua-pill .n { display:block; color:#fff; font-size:1.15rem; font-weight:800; line-height:1.15; }
.gua-pill .l { display:block; color:rgba(255,255,255,.75); font-size:.66rem; text-transform:uppercase; letter-spacing:.6px; margin-top:3px; }
.gua-pill.danger { background:rgba(255,138,128,.22); border-color:rgba(255,138,128,.45); }

.gua-card { background:#fff; border:1px solid var(--u-line); border-radius:var(--u-radius); box-shadow:var(--u-shadow); overflow:hidden; }
.gua-tools { display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap; padding:15px 18px; border-bottom:1px solid var(--u-line); }
.gua-tl, .gua-tr { display:flex; align-items:center; gap:9px; flex-wrap:wrap; }
.gua-search { position:relative; min-width:230px; }
.gua-search svg { position:absolute; left:11px; top:50%; transform:translateY(-50%); width:15px; height:15px; color:#94a3b8; fill:none; stroke:currentColor; stroke-width:2; }
.gua-search input { width:100%; padding:9px 12px 9px 34px; border:1.5px solid #d7e0d8; border-radius:9px; font-size:.875rem; font-family:inherit; }
.gua-search input:focus { outline:none; border-color:var(--g600); box-shadow:0 0 0 3px rgba(67,160,71,.13); }
.gua-select { padding:9px 12px; border:1.5px solid #d7e0d8; border-radius:9px; font-size:.875rem; font-family:inherit; background:#fff; cursor:pointer; min-width:168px; }
.gua-select:focus { outline:none; border-color:var(--g600); }
.gua-count { font-size:.8rem; color:var(--u-muted); }

.gb { display:inline-flex; align-items:center; gap:7px; padding:9px 15px; border:none; border-radius:9px; font-size:.83rem;
      font-weight:600; font-family:inherit; cursor:pointer; text-decoration:none; transition:all .16s; white-space:nowrap; }
.gb svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.gb-outline { background:#fff; color:#475569; border:1.5px solid #d7e0d8; } .gb-outline:hover { background:#f1f5f9; }
.gb-pdf { background:#c62828; color:#fff; } .gb-pdf:hover { background:#a52020; }
.gb-csv { background:var(--g800); color:#fff; } .gb-csv:hover { background:var(--g900); }

.gua-wrap { overflow-x:auto; }
.gua-table { width:100%; border-collapse:collapse; }
.gua-table th { text-align:left; padding:11px 16px; font-size:.72rem; font-weight:700; color:var(--u-muted); text-transform:uppercase;
                letter-spacing:.5px; background:#f8fafb; border-bottom:1px solid var(--u-line); white-space:nowrap; }
.gua-table td { padding:12px 16px; font-size:.875rem; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
.gua-table tbody tr:hover { background:#f8fbf9; }
.gua-table tbody tr:last-child td { border-bottom:none; }
.gua-table .num { text-align:right; font-variant-numeric:tabular-nums; font-weight:600; }
.gua-table .mid { text-align:center; font-variant-numeric:tabular-nums; }
.g-name { font-weight:600; color:var(--u-ink); text-decoration:none; }
.g-name:hover { color:var(--g800); text-decoration:underline; }
.g-sub { font-size:.75rem; color:var(--u-muted); }

/* Coverage bar: exposure as a share of the guarantor's own savings. */
.cov { min-width:132px; }
.cov-top { display:flex; align-items:baseline; justify-content:space-between; gap:8px; margin-bottom:4px; }
.cov-pct { font-size:.78rem; font-weight:700; font-variant-numeric:tabular-nums; }
.cov-bar { height:6px; border-radius:4px; background:#eef2f6; overflow:hidden; }
.cov-fill { height:100%; border-radius:4px; }
.cov.ok   .cov-pct { color:var(--g800); } .cov.ok   .cov-fill { background:var(--g600); }
.cov.warn .cov-pct { color:#e65100; }     .cov.warn .cov-fill { background:#fb8c00; }
.cov.bad  .cov-pct { color:#c62828; }     .cov.bad  .cov-fill { background:#e53935; }
.cov-note { font-size:.7rem; color:var(--u-muted); margin-top:3px; }

.rb { display:inline-block; padding:3px 9px; border-radius:20px; font-size:.65rem; font-weight:800; text-transform:uppercase; letter-spacing:.4px; white-space:nowrap; }
.rb.ok { background:#e8f5e9; color:#2e7d32; }
.rb.bad { background:#ffebee; color:#c62828; }
.rb.warn { background:#fff3e0; color:#e65100; }
.rb + .rb { margin-left:4px; }

.gua-ic { width:30px; height:30px; border-radius:7px; display:inline-flex; align-items:center; justify-content:center; text-decoration:none;
          border:1px solid var(--u-line); background:#fff; color:#64748b; transition:all .16s; }
.gua-ic svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.gua-ic:hover { background:var(--g100); color:var(--g800); border-color:var(--g600); transform:translateY(-1px); }

.gua-pager { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; padding:14px 18px; border-top:1px solid var(--u-line); }
.gua-pager-info { font-size:.8rem; color:var(--u-muted); }
.gua-pages { display:flex; gap:5px; }
.gua-page { min-width:32px; height:32px; padding:0 8px; border:1.5px solid #d7e0d8; border-radius:7px; background:#fff; font-size:.82rem;
            font-weight:600; color:#475569; display:inline-flex; align-items:center; justify-content:center; text-decoration:none; transition:all .16s; }
.gua-page:hover { border-color:var(--g600); background:var(--g100); color:var(--g800); }
.gua-page.active { background:var(--g700); border-color:var(--g700); color:#fff; }
.gua-page.disabled { opacity:.38; pointer-events:none; }

.gua-empty { padding:52px 20px; text-align:center; color:var(--u-muted); }
.gua-empty svg { width:40px; height:40px; opacity:.35; margin-bottom:12px; fill:none; stroke:currentColor; stroke-width:1.6; }
.gua-empty p { margin:0 0 4px; font-size:.95rem; font-weight:600; color:#475569; }
.gua-alert { background:#ffebee; border:1px solid #ef9a9a; color:#b71c1c; border-radius:10px; padding:12px 15px; font-size:.86rem; margin-bottom:14px; }
@media (max-width:760px) { .gua-head { flex-direction:column; align-items:flex-start; } .gua-tools { flex-direction:column; align-items:stretch; } }
</style>

<main class="app-content gua" id="main-content">

    <div class="gua-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.42 4.58a5.4 5.4 0 0 0-7.65 0l-.77.78-.77-.78a5.4 5.4 0 0 0-7.65 0C1.46 6.7 1.33 10.28 4 13l8 8 8-8c2.67-2.72 2.54-6.3.42-8.42z"/></svg>
                Guarantor exposure
            </h1>
            <p>Who is underwriting the loan book — and whether they could actually cover it.</p>
        </div>
        <div class="gua-pills">
            <div class="gua-pill"><span class="n"><?= e((string) $totalGuarantors) ?></span><span class="l">Guarantors</span></div>
            <div class="gua-pill"><span class="n"><?= e($money($totalExposure)) ?></span><span class="l">Live exposure</span></div>
            <?php if ($canSeeSavings): ?>
                <div class="gua-pill<?= $atRisk > 0 ? ' danger' : '' ?>">
                    <span class="n"><?= e((string) $atRisk) ?></span><span class="l">Under-covered</span>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($errorMessage !== null): ?>
        <div class="gua-alert"><?= e($errorMessage) ?></div>
    <?php endif; ?>

    <div class="gua-card">
        <form class="gua-tools" method="GET" action="/guarantors/list" id="gua-filter-form">
            <div class="gua-tl">
                <div class="gua-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" id="gua-q" value="<?= e($search) ?>" placeholder="Search guarantor name or member no…" autocomplete="off">
                </div>

                <select name="risk" class="gua-select" id="gua-risk">
                    <option value="">All guarantors</option>
                    <?php if ($canSeeSavings): ?>
                        <option value="under_covered" <?= $riskFilter === 'under_covered' ? 'selected' : '' ?>>Under-covered only</option>
                    <?php endif; ?>
                    <option value="concentrated" <?= $riskFilter === 'concentrated' ? 'selected' : '' ?>>
                        Guaranteeing <?= GUARANTOR_CONCENTRATION_THRESHOLD ?>+ loans
                    </option>
                </select>

                <button type="submit" class="gb gb-outline" id="gua-apply">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                    Filter
                </button>

                <?php if ($search !== '' || $riskFilter !== null): ?>
                    <a href="/guarantors/list" class="gb gb-outline">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                        Clear
                    </a>
                <?php endif; ?>

                <span class="gua-count"><?= e((string) $totalCount) ?> result<?= $totalCount === 1 ? '' : 's' ?></span>
            </div>

            <div class="gua-tr">
                <?php $qs = $linkWith([]); ?>
                <a class="gb gb-pdf" href="/guarantors/export<?= $qs === '' ? '?' : e($qs) . '&' ?>format=pdf">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    PDF
                </a>
                <a class="gb gb-csv" href="/guarantors/export<?= $qs === '' ? '?' : e($qs) . '&' ?>format=csv">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Excel / CSV
                </a>
            </div>
        </form>

        <?php if ($rows === []): ?>
            <div class="gua-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.42 4.58a5.4 5.4 0 0 0-7.65 0l-.77.78-.77-.78a5.4 5.4 0 0 0-7.65 0C1.46 6.7 1.33 10.28 4 13l8 8 8-8c2.67-2.72 2.54-6.3.42-8.42z"/></svg>
                <p>No guarantor exposure found</p>
                <span><?= $search !== '' || $riskFilter !== null
                    ? 'Try a different search or filter.'
                    : 'Nobody is currently guaranteeing a live loan.' ?></span>
            </div>
        <?php else: ?>
            <div class="gua-wrap">
                <table class="gua-table">
                    <thead>
                        <tr>
                            <th>Guarantor</th>
                            <th class="mid">Loans</th>
                            <th style="text-align:right">Exposure</th>
                            <?php if ($canSeeSavings): ?>
                                <th style="text-align:right">Own savings</th>
                                <th>Cover</th>
                            <?php endif; ?>
                            <th>Risk</th>
                            <th style="width:80px">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $r): ?>
                            <?php
                            $exposure = (int) $r['total_exposure_minor'];
                            $savings = (int) $r['savings_minor'];
                            $count = (int) $r['loans_guaranteed'];

                            $underCovered = $exposure > $savings;
                            $concentrated = $count >= GUARANTOR_CONCENTRATION_THRESHOLD;

                            // Coverage: exposure as a % of the guarantor's own savings.
                            // With zero savings the ratio is undefined, not infinite —
                            // say so rather than printing a meaningless number.
                            $pct = $savings > 0 ? (int) round($exposure / $savings * 100) : null;
                            $covClass = $pct === null ? 'bad' : ($pct > 100 ? 'bad' : ($pct > 75 ? 'warn' : 'ok'));
                            $barWidth = $pct === null ? 100 : min(100, $pct);
                            ?>
                            <tr>
                                <td>
                                    <a class="g-name" href="/guarantors/view?uuid=<?= e($r['member_uuid']) ?>"><?= e($r['member_name']) ?></a>
                                    <div class="g-sub"><?= e($r['member_no']) ?></div>
                                </td>
                                <td class="mid"><?= e((string) $count) ?></td>
                                <td class="num"><?= e($money($exposure)) ?></td>

                                <?php if ($canSeeSavings): ?>
                                    <td class="num" style="font-weight:500;"><?= e($money($savings)) ?></td>
                                    <td>
                                        <div class="cov <?= e($covClass) ?>">
                                            <div class="cov-top">
                                                <span class="cov-pct"><?= $pct === null ? 'No savings' : e((string) $pct) . '%' ?></span>
                                            </div>
                                            <div class="cov-bar"><div class="cov-fill" style="width:<?= e((string) $barWidth) ?>%"></div></div>
                                            <?php if ($pct !== null && $pct > 100): ?>
                                                <div class="cov-note">Guaranteed beyond savings</div>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                <?php endif; ?>

                                <td>
                                    <?php if (!$underCovered && !$concentrated): ?>
                                        <span class="rb ok">OK</span>
                                    <?php else: ?>
                                        <?php if ($underCovered && $canSeeSavings): ?>
                                            <span class="rb bad" title="Exposure exceeds their own savings">Under-covered</span>
                                        <?php endif; ?>
                                        <?php if ($concentrated): ?>
                                            <span class="rb warn" title="Guaranteeing several live loans at once">Concentrated</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <a class="gua-ic" href="/guarantors/view?uuid=<?= e($r['member_uuid']) ?>" title="View guarantees" aria-label="View guarantees">
                                        <svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                    </a>
                                    <a class="gua-ic" href="/members/view?uuid=<?= e($r['member_uuid']) ?>" title="Member profile" aria-label="Member profile">
                                        <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="gua-pager">
                <span class="gua-pager-info">
                    Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?>
                    · <?= e((string) $totalCount) ?> guarantor<?= $totalCount === 1 ? '' : 's' ?>
                </span>
                <div class="gua-pages">
                    <?php $cur = $paginator->currentPage(); $last = $paginator->totalPages(); ?>
                    <a class="gua-page <?= $paginator->hasPrevious() ? '' : 'disabled' ?>"
                       href="<?= e($linkWith(['page' => (string) max(1, $cur - 1)])) ?>" aria-label="Previous page">&lsaquo;</a>
                    <?php
                    $from = max(1, $cur - 2);
                    $to = min($last, $from + 4);
                    $from = max(1, $to - 4);
                    for ($p = $from; $p <= $to; $p++):
                    ?>
                        <a class="gua-page <?= $p === $cur ? 'active' : '' ?>" href="<?= e($linkWith(['page' => (string) $p])) ?>"><?= e((string) $p) ?></a>
                    <?php endfor; ?>
                    <a class="gua-page <?= $paginator->hasNext() ? '' : 'disabled' ?>"
                       href="<?= e($linkWith(['page' => (string) min($last, $cur + 1)])) ?>" aria-label="Next page">&rsaquo;</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>

<script src="/js/guarantors-list.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
