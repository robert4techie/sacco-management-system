<?php

declare(strict_types=1);

/**
 * src/dashboard.php
 *
 * The authenticated landing page. It renders instantly with SKELETON
 * placeholders and then fills itself from GET /api/dashboard_stats, so a slow
 * aggregate query never delays first paint.
 *
 * The content is role-aware: the API returns only the stats, queues and charts
 * the caller's permissions allow, and this page renders whatever it gets back.
 * A cashier therefore sees till activity, a loan officer the lending pipeline,
 * and an admin/manager the full picture — without this file needing to know the
 * rules.
 *
 * Charts are drawn as inline SVG by /js/dashboard.js (no charting library, no
 * CDN) so the app's strict Content-Security-Policy is respected.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../includes/current_user.php';

use App\Core\TenantContext;

require_login();

$tenant = TenantContext::current();
$currentUser = load_current_user();

$pageTitle = 'Dashboard';
$activeNavItem = 'dashboard';

$firstName = explode(' ', trim((string) $currentUser['full_name']))[0];
$hour = (int) date('H');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

require __DIR__ . '/../includes/layouts/header.php';
require __DIR__ . '/../includes/layouts/sidebar.php';
?>
<style>
/* Dashboard styles. A restrained green accent on a neutral base, so the
   numbers — not the chrome — carry the page. */
.dash {
    --g900:#1b5e20; --g800:#2e7d32; --g700:#388e3c; --g600:#43a047;
    --d-card:#fff; --d-line:rgba(15,23,42,.08); --d-muted:#64748b; --d-ink:#0f172a;
    --d-shadow:0 1px 2px rgba(15,23,42,.04), 0 4px 16px rgba(15,23,42,.05);
    --d-radius:14px;
    max-width:none;   /* full-width: the sidebar is a drawer, so nothing steals horizontal space */
}
.dash-head { margin-bottom:22px; }
.dash-hello { font-size:24px; font-weight:800; letter-spacing:-.3px; color:var(--d-ink); margin:0 0 4px; }
.dash-sub { font-size:14px; color:var(--d-muted); margin:0; }

/* Stat cards */
/* auto-fit with a smaller floor lets 5+ cards share a row on wide screens
   instead of leaving one stranded on a line of its own */
.dash-stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:13px; margin-bottom:18px; }
.dash-stat { background:var(--d-card); border:1px solid var(--d-line); border-radius:var(--d-radius); padding:16px 18px; box-shadow:var(--d-shadow); position:relative; overflow:hidden; }
.dash-stat::before { content:""; position:absolute; left:0; top:0; bottom:0; width:3px; background:var(--g600); opacity:.85; }
.dash-stat-top { display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:9px; min-height:30px; }
.dash-stat-label { font-size:11.5px; font-weight:700; color:var(--d-muted); text-transform:uppercase; letter-spacing:.5px; }
.dash-stat-ic { width:30px; height:30px; border-radius:9px; background:rgba(67,160,71,.10); color:var(--g800); display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.dash-stat-ic svg { width:16px; height:16px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.dash-stat-value { font-size:24px; font-weight:800; color:var(--d-ink); letter-spacing:-.5px; line-height:1.15; word-break:break-word; }
.dash-stat-value.is-money { font-size:18.5px; }

/* Panels */
.dash-grid { display:grid; grid-template-columns:2fr 1fr; gap:16px; margin-bottom:16px; }
.dash-grid-2 { display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px; }
@media (max-width:900px) { .dash-grid, .dash-grid-2 { grid-template-columns:1fr; } }
.dash-panel { background:var(--d-card); border:1px solid var(--d-line); border-radius:var(--d-radius); padding:18px 20px 16px; box-shadow:var(--d-shadow); }
.dash-panel-head { display:flex; align-items:baseline; justify-content:space-between; gap:10px; margin-bottom:14px; }
.dash-panel-title { font-size:14.5px; font-weight:700; color:var(--d-ink); margin:0; }
.dash-panel-note { font-size:11.5px; color:var(--d-muted); }
.dash-chart { width:100%; }
.dash-chart svg { width:100%; height:auto; display:block; overflow:visible; }

/* Legend */
.dash-legend { display:flex; flex-wrap:wrap; gap:12px; margin-top:10px; }
.dash-leg { display:flex; align-items:center; gap:6px; font-size:11.5px; color:var(--d-muted); }
.dash-leg i { width:9px; height:9px; border-radius:3px; display:inline-block; }

/* Queues / actions */
.dash-queue { list-style:none; margin:0; padding:0; }
.dash-queue li + li { border-top:1px solid var(--d-line); }
.dash-queue a { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:11px 2px; text-decoration:none; color:var(--d-ink); font-size:13.5px; transition:padding-left .18s ease, color .18s ease; }
.dash-queue a:hover { color:var(--g800); padding-left:5px; }
.dash-count { background:rgba(67,160,71,.12); color:var(--g900); font-weight:800; font-size:12px; min-width:26px; height:23px; padding:0 8px; border-radius:20px; display:inline-flex; align-items:center; justify-content:center; }
.dash-queue-empty { font-size:13px; color:var(--d-muted); padding:16px 0; text-align:center; }

/* Skeletons */
@keyframes dashShimmer { 0%{background-position:-380px 0;} 100%{background-position:380px 0;} }
.sk { background:#eef1f4; background-image:linear-gradient(90deg,#eef1f4 0px,#f7f9fa 120px,#eef1f4 240px); background-size:380px 100%; animation:dashShimmer 1.25s linear infinite; border-radius:6px; }
.sk-line { height:11px; display:block; }
.sk-value { height:24px; width:64%; margin-top:4px; }
.sk-chart { height:190px; border-radius:10px; display:block; }
.sk-row { height:38px; margin-bottom:9px; border-radius:8px; display:block; }
.dash-err { background:#fef2f2; border:1px solid #fecaca; color:#b91c1c; border-radius:10px; padding:12px 14px; font-size:13.5px; }
@media (prefers-reduced-motion:reduce) { .sk { animation:none; } }
</style>

<main class="app-content dash" id="main-content">
    <div class="dash-head">
        <h1 class="dash-hello"><?= e($greeting) ?>, <?= e($firstName) ?></h1>
        <p class="dash-sub"><?= e($tenant->name()) ?> — here's where things stand today.</p>
    </div>

    <div id="dash-error" hidden></div>

    <!-- Stat cards: skeletons until /api/dashboard_stats returns -->
    <section class="dash-stats" id="dash-stats" aria-busy="true" aria-label="Key figures">
        <?php for ($i = 0; $i < 4; $i++): ?>
            <div class="dash-stat">
                <div class="dash-stat-top"><span class="sk sk-line" style="width:52%"></span></div>
                <span class="sk sk-value"></span>
            </div>
        <?php endfor; ?>
    </section>

    <div class="dash-grid">
        <section class="dash-panel">
            <div class="dash-panel-head">
                <h2 class="dash-panel-title">Savings activity</h2>
                <span class="dash-panel-note">Last 30 days</span>
            </div>
            <div class="dash-chart" id="chart-savings"><span class="sk sk-chart"></span></div>
            <div class="dash-legend" id="legend-savings"></div>
        </section>

        <section class="dash-panel">
            <div class="dash-panel-head">
                <h2 class="dash-panel-title">Needs your attention</h2>
            </div>
            <div id="dash-queues">
                <span class="sk sk-row"></span><span class="sk sk-row"></span><span class="sk sk-row"></span>
            </div>
        </section>
    </div>

    <div class="dash-grid-2">
        <section class="dash-panel">
            <div class="dash-panel-head">
                <h2 class="dash-panel-title">Loan portfolio</h2>
                <span class="dash-panel-note">By status</span>
            </div>
            <div class="dash-chart" id="chart-loans"><span class="sk sk-chart"></span></div>
            <div class="dash-legend" id="legend-loans"></div>
        </section>

        <section class="dash-panel">
            <div class="dash-panel-head">
                <h2 class="dash-panel-title">Repayments collected</h2>
                <span class="dash-panel-note">Last 6 months</span>
            </div>
            <div class="dash-chart" id="chart-repayments"><span class="sk sk-chart"></span></div>
        </section>
    </div>

    <div class="dash-grid-2">
        <section class="dash-panel">
            <div class="dash-panel-head">
                <h2 class="dash-panel-title">Member growth</h2>
                <span class="dash-panel-note">Cumulative, last 6 months</span>
            </div>
            <div class="dash-chart" id="chart-members"><span class="sk sk-chart"></span></div>
        </section>

        <section class="dash-panel">
            <div class="dash-panel-head">
                <h2 class="dash-panel-title">Quick actions</h2>
            </div>
            <ul class="dash-queue" id="dash-actions"></ul>
        </section>
    </div>
</main>

<script src="/js/dashboard.js"></script>
<?php require __DIR__ . '/../includes/layouts/footer.php'; ?>