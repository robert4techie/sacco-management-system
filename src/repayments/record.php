<?php

declare(strict_types=1);

/**
 * src/repayments/record.php (GET /repayments/record)
 *
 * The counter page. A member walks in to pay; the cashier finds them, sees what
 * they owe, and takes the money — without having to know a loan number or go
 * digging through the loans module.
 *
 * This is the entry point the repayments hub was missing. Recording a payment was
 * previously only possible from inside an individual loan's detail page, which
 * meant the one page named after the cashier's job couldn't actually do it.
 *
 * NO NEW MONEY LOGIC LIVES HERE. The form posts to the same
 * /loans/record_repayment action as the loan detail page — same validation, same
 * locking, same interest-first split, same idempotency guard, same audit trail.
 * This page only finds the right installment and shows what's owed.
 *
 * WHICH INSTALLMENT GETS PAID: the oldest unpaid one. That's the standard rule —
 * arrears are cleared before anything else, so a payment can never skip past an
 * overdue instalment to settle a future one and leave the borrower quietly in
 * default. The full schedule is one click away if a specific instalment is meant.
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
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('repayments.record');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();
$major = static fn (int $m): string => number_format($m / (10 ** $decimals), $decimals, '.', '');

$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

// Only loans that can actually receive money.
$conditions = ["l.status IN ('disbursed','active','defaulted')", 'l.{tenant_scope}'];
$params = [];

if ($search !== '') {
    $conditions[] = '(l.loan_no LIKE :q_ln OR m.member_no LIKE :q_no OR m.first_name LIKE :q_fn OR m.last_name LIKE :q_lastn)';
    $like = '%' . $search . '%';
    $params['q_ln'] = $like;
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_lastn'] = $like;
}
$where = implode(' AND ', $conditions);

// Each live loan, with its oldest unpaid installment — the one a payment lands on.
$loans = Database::scoped(
    "SELECT l.id, l.uuid, l.loan_no, l.outstanding_minor, l.status,
            m.first_name, m.last_name, m.member_no, m.status AS member_status,
            (SELECT COUNT(*) FROM loan_schedules ls
              WHERE ls.loan_id = l.id AND ls.status <> 'paid' AND ls.due_date < CURDATE()) AS overdue_count
     FROM loans l
     JOIN members m ON m.id = l.member_id
     WHERE {$where}
     ORDER BY overdue_count DESC, l.loan_no ASC
     LIMIT 50",
    $params
)->fetchAll();

// Pull the target installment for each loan in one pass rather than N queries.
$loanIds = array_map(static fn (array $l): int => (int) $l['id'], $loans);
$targets = [];
if ($loanIds !== []) {
    $in = implode(',', array_map('intval', $loanIds));
    // {tenant_scope} appears EXACTLY ONCE. It expands to `tenant_id = :__tenant_id`,
    // and PDO will not bind one named placeholder to two positions — a second
    // occurrence throws SQLSTATE[HY093]. The inner subquery doesn't need its own
    // scope: it is already restricted to loan IDs that came from the tenant-scoped
    // query above, so no other tenant's rows can reach it.
    foreach (Database::scoped(
        "SELECT ls.id, ls.loan_id, ls.installment_no, ls.due_date, ls.status,
                (ls.principal_due_minor - ls.principal_paid_minor)
              + (ls.interest_due_minor - ls.interest_paid_minor) AS remaining_minor
         FROM loan_schedules ls
         JOIN (
             SELECT loan_id, MIN(installment_no) AS first_unpaid
             FROM loan_schedules
             WHERE loan_id IN ({$in}) AND status <> 'paid'
             GROUP BY loan_id
         ) f ON f.loan_id = ls.loan_id AND f.first_unpaid = ls.installment_no
         WHERE ls.loan_id IN ({$in}) AND ls.{tenant_scope}"
    )->fetchAll() as $row) {
        $targets[(int) $row['loan_id']] = $row;
    }
}

// ONE token for every quick-pay form on this page. Csrf::token() stores a single
// token per intent and overwrites it on each call, so minting inside the loop
// would leave only the last row's button working.
$payToken = Csrf::token('loans.record_repayment');

$today = date('Y-m-d');

$pageTitle = 'Record a repayment';
$activeNavItem = 'repayments_record';
$successMessage = flash_get('repayments_success');
$errorMessage = flash_get('repayments_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/repayments.css">

<main class="app-content rp" id="main-content">

    <a href="/repayments/list" class="rp-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to repayments
    </a>

    <div class="rp-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 1v22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                Record a repayment
            </h1>
            <p>Find the member, take the money. Payment clears the oldest unpaid instalment first.</p>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="rp-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="rp-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="rp-card">
        <form class="rp-tools" method="GET" action="/repayments/record" id="rp-find-form">
            <div class="rp-tl">
                <div class="rp-search" style="min-width:300px;">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" id="rp-find" value="<?= e($search) ?>"
                           placeholder="Member name, member number, or loan number…" autocomplete="off" autofocus>
                </div>
                <button type="submit" class="hbtn hbtn-outline">Find</button>
                <?php if ($search !== ''): ?>
                    <a href="/repayments/record" class="hbtn hbtn-outline">Clear</a>
                <?php endif; ?>
            </div>
            <div class="rp-tr">
                <span class="rp-muted"><?= e((string) count($loans)) ?> loan<?= count($loans) === 1 ? '' : 's' ?> currently repayable</span>
            </div>
        </form>

        <?php if ($loans === []): ?>
            <div class="rp-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                <p><?= $search !== '' ? 'No repayable loan matches that' : 'No loans are currently repayable' ?></p>
                <span>
                    <?php if ($search !== ''): ?>
                        Only disbursed loans can take a repayment. Try the member number, or search again.
                    <?php else: ?>
                        A loan can only take repayments once it has been disbursed.
                    <?php endif; ?>
                </span>
            </div>
        <?php else: ?>
            <div class="rp-wrap">
                <table class="rp-table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th>Loan</th>
                            <th style="text-align:right">Outstanding</th>
                            <th>Next instalment due</th>
                            <th style="text-align:right">Amount due</th>
                            <th>Take payment</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($loans as $loan): ?>
                            <?php
                            $target = $targets[(int) $loan['id']] ?? null;
                            $overdue = (int) $loan['overdue_count'];
                            $late = $target !== null && $target['due_date'] < $today;
                            $remaining = $target !== null ? max(0, (int) $target['remaining_minor']) : 0;
                            ?>
                            <tr class="<?= $late ? 'overdue' : '' ?>">
                                <td>
                                    <strong><?= e($loan['first_name'] . ' ' . $loan['last_name']) ?></strong>
                                    <div class="rp-sub">
                                        <?= e((string) $loan['member_no']) ?>
                                        <?php if ($loan['member_status'] !== 'active'): ?>
                                            · <span style="color:#c62828;font-weight:600;"><?= e((string) $loan['member_status']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <a class="rp-link" href="/loans/view?uuid=<?= e((string) $loan['uuid']) ?>"><?= e((string) $loan['loan_no']) ?></a>
                                    <div class="rp-sub">
                                        <?php if ($overdue > 0): ?>
                                            <span class="lbadge overdue"><?= e((string) $overdue) ?> overdue</span>
                                        <?php else: ?>
                                            <span class="lbadge <?= e((string) $loan['status']) ?>"><?= e((string) $loan['status']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="num"><?= e($money((int) $loan['outstanding_minor'])) ?></td>
                                <td>
                                    <?php if ($target !== null): ?>
                                        #<?= e((string) $target['installment_no']) ?>
                                        · <?= e(date('d M Y', strtotime((string) $target['due_date']))) ?>
                                        <?php if ($late): ?>
                                            <div class="rp-sub" style="color:#c62828;font-weight:700;">
                                                <?= e((string) max(1, (int) floor((strtotime($today) - strtotime((string) $target['due_date'])) / 86400))) ?> days late
                                            </div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="rp-muted">Fully scheduled &amp; paid</span>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= $target !== null ? e($money($remaining)) : '<span class="rp-muted">—</span>' ?></td>
                                <td>
                                    <?php if ($target !== null): ?>
                                        <form method="POST" action="/loans/record_repayment" class="rp-pay" data-guard-resubmit>
                                            <input type="hidden" name="_csrf_token" value="<?= e($payToken) ?>">
                                            <input type="hidden" name="loan_uuid" value="<?= e((string) $loan['uuid']) ?>">
                                            <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                                            <input type="hidden" name="schedule_id" value="<?= e((string) $target['id']) ?>">
                                            <input type="text" name="amount" inputmode="decimal" required
                                                   value="<?= e($major($remaining)) ?>"
                                                   aria-label="Amount to pay for <?= e((string) $loan['loan_no']) ?>">
                                            <select name="source" aria-label="Payment source">
                                                <option value="cash">Cash</option>
                                                <option value="savings">Savings</option>
                                            </select>
                                            <button type="submit" data-loading-text="…">Pay</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="rp-muted">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="rp-blocked">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                <span>
                    The amount is pre-filled with what that instalment still owes; overwrite it for a partial payment.
                    Interest is settled before principal. To pay a specific instalment instead of the oldest one,
                    open the loan and use its schedule.
                </span>
            </div>
        <?php endif; ?>
    </div>
</main>

<script src="/js/repayments-record.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>