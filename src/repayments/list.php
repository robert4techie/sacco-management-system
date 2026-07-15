<?php

declare(strict_types=1);

/**
 * src/repayments/list.php (GET /repayments/list)
 *
 * The consolidated repayments hub: every repayment across every loan and member,
 * in one stream. Repayments are RECORDED per-loan (on the loan detail page);
 * this page exists to see the whole flow, reconcile it, and export it. Read-only.
 *
 * The reconciliation panel is the point of this page. A repayment is either CASH
 * — physical money that should be in the drawer at close of day — or SAVINGS, an
 * internal transfer that never touches the till. Totalling them together tells a
 * cashier nothing useful, so they're split out: cash collected is what must
 * balance against the till, savings is what moved between ledgers.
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
require_permission('repayments.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$roleId = (int) SessionManager::roleId();
$canViewLoans = RoleChecker::hasPermission($roleId, 'loans.view');
$canRecord = RoleChecker::hasPermission($roleId, 'repayments.record');

// ── Filters ───────────────────────────────────────────────────────────
// Dates are validated as real calendar dates, not merely as digits in the right
// shape: '2026-99-99' matches /^\d{4}-\d{2}-\d{2}$/ but isn't a date, and letting
// it through just returns a silently empty result set that looks like "no data".
$validDate = static function (mixed $v): ?string {
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return null;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $v));
    return checkdate($m, $d, $y) ? $v : null;
};

$from = $validDate($_GET['from'] ?? null);
$to = $validDate($_GET['to'] ?? null);

// A backwards range returns nothing and looks like a bug; swap it instead.
if ($from !== null && $to !== null && $from > $to) {
    [$from, $to] = [$to, $from];
}

$source = $_GET['source'] ?? '';
$source = in_array($source, ['cash', 'savings'], true) ? $source : null;

$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$conditions = ['lr.{tenant_scope}'];
$params = [];

if ($from !== null) {
    $conditions[] = 'lr.paid_at >= :from';
    $params['from'] = $from . ' 00:00:00';
}
if ($to !== null) {
    $conditions[] = 'lr.paid_at <= :to';
    $params['to'] = $to . ' 23:59:59';
}
if ($source !== null) {
    $conditions[] = 'lr.source = :source';
    $params['source'] = $source;
}
if ($search !== '') {
    // Distinct placeholders — PDO will not bind one named placeholder to several
    // positions (SQLSTATE[HY093]).
    $conditions[] = '(l.loan_no LIKE :q_ln OR m.member_no LIKE :q_no OR m.first_name LIKE :q_fn'
        . ' OR m.last_name LIKE :q_lastn OR lr.reference LIKE :q_ref)';
    $like = '%' . $search . '%';
    $params['q_ln'] = $like;
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_lastn'] = $like;
    $params['q_ref'] = $like;
}
$where = implode(' AND ', $conditions);

// ── Totals for the current filter, split by source ────────────────────
$totals = Database::scoped(
    "SELECT COUNT(*) AS cnt,
            COALESCE(SUM(lr.amount_paid_minor), 0) AS total,
            COALESCE(SUM(lr.principal_component_minor), 0) AS principal,
            COALESCE(SUM(lr.interest_component_minor), 0) AS interest,
            COALESCE(SUM(lr.penalty_component_minor), 0) AS penalty,
            COALESCE(SUM(CASE WHEN lr.source = 'cash' THEN lr.amount_paid_minor ELSE 0 END), 0) AS cash_total,
            COALESCE(SUM(lr.source = 'cash'), 0) AS cash_count,
            COALESCE(SUM(CASE WHEN lr.source = 'savings' THEN lr.amount_paid_minor ELSE 0 END), 0) AS savings_total,
            COALESCE(SUM(lr.source = 'savings'), 0) AS savings_count
     FROM loan_repayments lr
     JOIN loans l ON l.id = lr.loan_id
     JOIN members m ON m.id = l.member_id
     WHERE {$where}",
    $params
)->fetch();

$paginator = Paginator::fromRequest((int) $totals['cnt'], 25);

$repayments = Database::scoped(
    "SELECT lr.uuid, lr.amount_paid_minor, lr.principal_component_minor, lr.interest_component_minor,
            lr.penalty_component_minor, lr.source, lr.reference, lr.paid_at,
            l.loan_no, l.uuid AS loan_uuid,
            CONCAT(m.first_name, ' ', m.last_name) AS member_name, m.member_no,
            u.full_name AS received_by_name
     FROM loan_repayments lr
     JOIN loans l ON l.id = lr.loan_id
     JOIN members m ON m.id = l.member_id
     LEFT JOIN users u ON u.id = lr.received_by
     WHERE {$where}
     ORDER BY lr.paid_at DESC, lr.id DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

$linkWith = static function (array $o) use ($search, $from, $to, $source): string {
    $q = array_filter([
        'q' => array_key_exists('q', $o) ? $o['q'] : ($search !== '' ? $search : null),
        'from' => array_key_exists('from', $o) ? $o['from'] : $from,
        'to' => array_key_exists('to', $o) ? $o['to'] : $to,
        'source' => array_key_exists('source', $o) ? $o['source'] : $source,
        'page' => $o['page'] ?? null,
    ], static fn ($v) => $v !== null && $v !== '');
    return $q === [] ? '' : '?' . http_build_query($q);
};

$hasFilter = $search !== '' || $from !== null || $to !== null || $source !== null;

$pageTitle = 'Repayments';
$activeNavItem = 'repayments';
$successMessage = flash_get('repayments_success');
$errorMessage = flash_get('repayments_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/repayments.css">

<main class="app-content rp" id="main-content">

    <div class="rp-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 1v22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                Repayments
            </h1>
            <p>Every repayment across every loan, in one stream.</p>
        </div>
        <div class="rp-pills">
            <div class="rp-pill"><span class="n"><?= e(number_format((int) $totals['cnt'])) ?></span><span class="l">Payments</span></div>
            <div class="rp-pill"><span class="n"><?= e($money((int) $totals['total'])) ?></span><span class="l">Collected</span></div>
            <?php if ($canRecord): ?>
                <a class="rp-cta" href="/repayments/record">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Record a repayment
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php /* The old page wrote this flash but never rendered it, so a failed
             export bounced the user back to a page that said nothing at all. */ ?>
    <?php if ($successMessage !== null): ?><div class="rp-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="rp-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <!-- Till reconciliation -->
    <div class="rp-card">
        <div class="rp-card-head">
            <div class="ttl">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                <h2>Reconciliation<?= $hasFilter ? ' (filtered)' : '' ?></h2>
            </div>
            <span class="rp-muted">Cash must balance against the till; savings never touches it.</span>
        </div>
        <div class="rp-recon">
            <div class="rp-sum cash">
                <div class="l">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2"/></svg>
                    Cash collected
                </div>
                <div class="v"><?= e($money((int) $totals['cash_total'])) ?></div>
                <div class="n"><?= e((string) (int) $totals['cash_count']) ?> payment<?= (int) $totals['cash_count'] === 1 ? '' : 's' ?> · balance against the till</div>
            </div>
            <div class="rp-sum savings">
                <div class="l">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12V7H5a2 2 0 0 1 0-4h14v4"/><path d="M3 5v14a2 2 0 0 0 2 2h16v-5"/><path d="M18 12a2 2 0 0 0 0 4h4v-4z"/></svg>
                    From savings
                </div>
                <div class="v"><?= e($money((int) $totals['savings_total'])) ?></div>
                <div class="n"><?= e((string) (int) $totals['savings_count']) ?> payment<?= (int) $totals['savings_count'] === 1 ? '' : 's' ?> · internal transfer</div>
            </div>
            <div class="rp-sum">
                <div class="l">Principal</div>
                <div class="v"><?= e($money((int) $totals['principal'])) ?></div>
                <div class="n">reduces the loan book</div>
            </div>
            <div class="rp-sum">
                <div class="l">Interest</div>
                <div class="v"><?= e($money((int) $totals['interest'])) ?></div>
                <div class="n">income earned</div>
            </div>
            <?php if ((int) $totals['penalty'] > 0): ?>
                <div class="rp-sum">
                    <div class="l">Penalty</div>
                    <div class="v"><?= e($money((int) $totals['penalty'])) ?></div>
                    <div class="n">late-payment charges</div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="rp-card">
        <form class="rp-tools" method="GET" action="/repayments/list" id="rp-filter-form">
            <div class="rp-tl">
                <div class="rp-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" id="rp-q" value="<?= e($search) ?>" placeholder="Search member, loan no, reference…" autocomplete="off">
                </div>
                <div class="rp-dates">
                    <div class="f">
                        <label for="rp-from">From</label>
                        <input type="date" id="rp-from" name="from" value="<?= e((string) ($from ?? '')) ?>">
                    </div>
                    <div class="f">
                        <label for="rp-to">To</label>
                        <input type="date" id="rp-to" name="to" value="<?= e((string) ($to ?? '')) ?>">
                    </div>
                </div>
                <select class="rp-select" name="source" id="rp-source" aria-label="Payment source">
                    <option value="">All sources</option>
                    <option value="cash" <?= $source === 'cash' ? 'selected' : '' ?>>Cash only</option>
                    <option value="savings" <?= $source === 'savings' ? 'selected' : '' ?>>Savings only</option>
                </select>
                <button type="submit" class="hbtn hbtn-outline">Filter</button>
                <?php if ($hasFilter): ?>
                    <a href="/repayments/list" class="hbtn hbtn-outline">Clear</a>
                <?php endif; ?>
            </div>
            <div class="rp-tr">
                <?php $qs = $linkWith([]); ?>
                <?php /* Exports are GET. The old export was a POST behind a ONE-TIME CSRF
                         token, and since a download never reloads the page, the token on
                         screen was already spent — so the button worked exactly once and
                         then silently failed. An export changes nothing; it needs no token. */ ?>
                <a class="hbtn hbtn-pdf" href="/repayments/export<?= $qs === '' ? '?' : e($qs) . '&' ?>format=pdf">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    PDF
                </a>
                <a class="hbtn hbtn-csv" href="/repayments/export<?= $qs === '' ? '?' : e($qs) . '&' ?>format=csv">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Excel / CSV
                </a>
            </div>
        </form>

        <?php if ($repayments === []): ?>
            <div class="rp-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 1v22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                <p>No repayments<?= $hasFilter ? ' match this filter' : ' recorded yet' ?></p>
                <?php if ($hasFilter): ?>
                    <span>Try a wider date range or clear the filters.</span>
                <?php elseif ($canRecord): ?>
                    <span>Take the first payment at the counter — find the member, and pay off their oldest instalment.</span>
                    <div style="margin-top:16px;">
                        <a class="hbtn hbtn-csv" href="/repayments/record" style="padding:11px 20px;">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                            Record a repayment
                        </a>
                    </div>
                <?php else: ?>
                    <span>Repayments are recorded by a cashier once a loan has been disbursed.</span>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="rp-wrap">
                <table class="rp-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Member</th>
                            <th>Loan</th>
                            <th style="text-align:right">Amount</th>
                            <th style="text-align:right">Principal</th>
                            <th style="text-align:right">Interest</th>
                            <th>Source</th>
                            <th>Received by</th>
                            <th style="width:56px">Receipt</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($repayments as $r): ?>
                            <tr>
                                <td class="rp-muted" style="white-space:nowrap;">
                                    <?= e(date('d M Y', strtotime((string) $r['paid_at']))) ?>
                                    <div class="rp-sub"><?= e(date('H:i', strtotime((string) $r['paid_at']))) ?></div>
                                </td>
                                <td>
                                    <?= e((string) $r['member_name']) ?>
                                    <div class="rp-sub"><?= e((string) $r['member_no']) ?></div>
                                </td>
                                <td>
                                    <?php if ($canViewLoans): ?>
                                        <a class="rp-link" href="/loans/view?uuid=<?= e((string) $r['loan_uuid']) ?>"><?= e((string) $r['loan_no']) ?></a>
                                    <?php else: ?>
                                        <?= e((string) $r['loan_no']) ?>
                                    <?php endif; ?>
                                    <?php if (!empty($r['reference'])): ?>
                                        <div class="rp-sub">ref <?= e((string) $r['reference']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= e($money((int) $r['amount_paid_minor'])) ?></td>
                                <td class="num" style="font-weight:500;"><?= e($money((int) $r['principal_component_minor'])) ?></td>
                                <td class="num" style="font-weight:500;"><?= e($money((int) $r['interest_component_minor'])) ?></td>
                                <td><span class="lbadge <?= e((string) $r['source']) ?>"><?= e((string) $r['source']) ?></span></td>
                                <td class="rp-muted"><?= e((string) ($r['received_by_name'] ?? '—')) ?></td>
                                <td>
                                    <a class="rp-ic" href="/loans/receipt_pdf?uuid=<?= e((string) $r['uuid']) ?>" title="Download receipt" aria-label="Download receipt">
                                        <svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="rp-pager">
                <span class="rp-pager-info">
                    Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?>
                    · <?= e((string) (int) $totals['cnt']) ?> payment<?= (int) $totals['cnt'] === 1 ? '' : 's' ?>
                </span>
                <div class="rp-pages">
                    <?php $cur = $paginator->currentPage(); $last = $paginator->totalPages(); ?>
                    <a class="rp-page <?= $paginator->hasPrevious() ? '' : 'disabled' ?>" href="<?= e($linkWith(['page' => (string) max(1, $cur - 1)])) ?>">&lsaquo;</a>
                    <?php
                    $start = max(1, $cur - 2);
                    $end = min($last, $start + 4);
                    $start = max(1, $end - 4);
                    for ($p = $start; $p <= $end; $p++):
                    ?>
                        <a class="rp-page <?= $p === $cur ? 'active' : '' ?>" href="<?= e($linkWith(['page' => (string) $p])) ?>"><?= e((string) $p) ?></a>
                    <?php endfor; ?>
                    <a class="rp-page <?= $paginator->hasNext() ? '' : 'disabled' ?>" href="<?= e($linkWith(['page' => (string) min($last, $cur + 1)])) ?>">&rsaquo;</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>

<script src="/js/repayments-list.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
