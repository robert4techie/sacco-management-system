<?php

declare(strict_types=1);

/**
 * src/loans/view.php (GET /loans/view?uuid={loan_uuid})
 *
 * One loan, end to end: the facts, the lifecycle actions available right now,
 * the amortisation schedule, every repayment recorded against it, and its
 * guarantors.
 *
 * ARREARS ARE THE HEADLINE. A loan with an installment past its due date and not
 * fully paid is in arrears, and this page says so loudly — at the top, in the
 * schedule, and in the totals. A repayment page that makes you work out for
 * yourself whether the borrower is late is not doing its job.
 *
 * Every action here is permission-gated in the UI AND re-enforced in its action
 * script. The UI gating exists so staff aren't shown buttons that will fail; it
 * is not the security boundary.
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
require_permission('loans.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$roleId = (int) SessionManager::roleId();
$myUserId = (int) SessionManager::userId();

$uuid = $_GET['uuid'] ?? '';
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$loan = Database::scoped(
    "SELECT l.id, l.uuid, l.loan_no, l.principal_minor, l.outstanding_minor, l.term_months,
            l.interest_rate_bps, l.status, l.purpose, l.applied_at, l.approved_at, l.disbursed_at,
            l.rejected_at, l.rejection_reason, l.created_by, l.request_channel,
            m.id AS member_id, m.uuid AS member_uuid, m.first_name, m.last_name, m.member_no,
            m.status AS member_status,
            lp.name AS product_name, lp.interest_method, lp.requires_guarantors,
            maker.full_name AS created_by_name,
            approver.full_name AS approved_by_name,
            discharger.full_name AS disbursed_by_name
     FROM loans l
     JOIN members m ON m.id = l.member_id
     JOIN loan_products lp ON lp.id = l.product_id
     LEFT JOIN users maker ON maker.id = l.created_by
     LEFT JOIN users approver ON approver.id = l.approved_by
     LEFT JOIN users discharger ON discharger.id = l.disbursed_by
     WHERE l.uuid = :uuid AND l.{tenant_scope}",
    ['uuid' => $uuid]
)->fetch();

if ($loan === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$loanId = (int) $loan['id'];
$status = (string) $loan['status'];
$isLive = in_array($status, ['disbursed', 'active', 'defaulted'], true);
$memberActive = $loan['member_status'] === 'active';

// ── Schedule ──────────────────────────────────────────────────────────
$schedule = Database::scoped(
    'SELECT id, installment_no, due_date, status,
            principal_due_minor, principal_paid_minor,
            interest_due_minor, interest_paid_minor, penalty_due_minor
     FROM loan_schedules
     WHERE loan_id = :l AND {tenant_scope}
     ORDER BY installment_no ASC',
    ['l' => $loanId]
)->fetchAll();

$today = date('Y-m-d');
$totalDue = 0;
$totalPaid = 0;
$arrearsMinor = 0;
$arrearsCount = 0;
$nextDue = null;

foreach ($schedule as $row) {
    $due = (int) $row['principal_due_minor'] + (int) $row['interest_due_minor'];
    $paid = (int) $row['principal_paid_minor'] + (int) $row['interest_paid_minor'];
    $totalDue += $due;
    $totalPaid += $paid;

    $settled = $row['status'] === 'paid';
    $isOverdue = !$settled && $row['due_date'] < $today;

    if ($isOverdue) {
        $arrearsCount++;
        $arrearsMinor += ($due - $paid);
    }
    if (!$settled && $nextDue === null && $row['due_date'] >= $today) {
        $nextDue = $row;
    }
}

$inArrears = $isLive && $arrearsCount > 0;
$repaidPct = $totalDue > 0 ? min(100, (int) round($totalPaid / $totalDue * 100)) : 0;

// ── Repayments ────────────────────────────────────────────────────────
$repayments = Database::scoped(
    "SELECT lr.uuid, lr.amount_paid_minor, lr.principal_component_minor, lr.interest_component_minor,
            lr.penalty_component_minor, lr.source, lr.reference, lr.paid_at,
            ls.installment_no,
            u.full_name AS received_by_name
     FROM loan_repayments lr
     LEFT JOIN loan_schedules ls ON ls.id = lr.schedule_id
     LEFT JOIN users u ON u.id = lr.received_by
     WHERE lr.loan_id = :l AND lr.{tenant_scope}
     ORDER BY lr.paid_at DESC, lr.id DESC",
    ['l' => $loanId]
)->fetchAll();

// ── Guarantors ────────────────────────────────────────────────────────
// 'accepted' is the value add_guarantor_action actually writes; the enum also
// allows pending/declined/released. Filtering on anything else here would show
// an empty list forever — a trap this project has already fallen into once.
$guarantors = Database::scoped(
    "SELECT lg.guaranteed_amount_minor, lg.status,
            m.uuid AS member_uuid, m.first_name, m.last_name, m.member_no, m.status AS member_status
     FROM loan_guarantors lg
     JOIN members m ON m.id = lg.guarantor_member_id
     WHERE lg.loan_id = :l AND lg.{tenant_scope}
     ORDER BY lg.id ASC",
    ['l' => $loanId]
)->fetchAll();

$acceptedGuarantors = 0;
$guaranteedTotal = 0;
$lapsedGuarantors = 0;
foreach ($guarantors as $g) {
    if ($g['status'] === 'accepted') {
        $acceptedGuarantors++;
        $guaranteedTotal += (int) $g['guaranteed_amount_minor'];
        if ($g['member_status'] !== 'active') {
            $lapsedGuarantors++;
        }
    }
}

$needsGuarantors = (int) $loan['requires_guarantors'] === 1;
$guarantorGateMet = !$needsGuarantors || $acceptedGuarantors > 0;

// ── What can this user do right now? ──────────────────────────────────
$canDecide = RoleChecker::hasPermission($roleId, 'loans.approve') && $status === 'pending';
$isOwnApplication = (int) $loan['created_by'] === $myUserId;

$canDisburse = RoleChecker::hasPermission($roleId, 'loans.disburse') && $status === 'approved';
$canManageGuarantors = RoleChecker::hasPermission($roleId, 'loans.guarantors.manage')
    && in_array($status, ['pending', 'approved'], true);
$canRecordRepayment = RoleChecker::hasPermission($roleId, 'repayments.record') && $isLive;

// Blockers the ACTION would raise anyway — surfaced so nobody clicks a button
// that was always going to fail.
$approveBlocked = !$memberActive;
$disburseBlocked = !$memberActive || !$guarantorGateMet;

$pageTitle = 'Loan ' . $loan['loan_no'];
$activeNavItem = 'loans';
$successMessage = flash_get('loans_success');
$errorMessage = flash_get('loans_error');

$headClass = $inArrears ? 'red' : ($status === 'pending' ? 'amber' : (in_array($status, ['closed', 'rejected'], true) ? 'slate' : ''));

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/loans.css">

<main class="app-content ln" id="main-content">

    <a href="/loans/list" class="ln-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to loan book
    </a>

    <div class="ln-head <?= e($headClass) ?>">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                <?= e($loan['loan_no']) ?>
            </h1>
            <div class="sub">
                <?= e($loan['first_name'] . ' ' . $loan['last_name']) ?> · <?= e($loan['member_no']) ?>
            </div>
            <p>
                <?= e($loan['product_name']) ?> ·
                <?= e(number_format((int) $loan['interest_rate_bps'] / 100, 2)) ?>%
                <?= e(str_replace('_', ' ', (string) $loan['interest_method'])) ?> ·
                <?= e((string) $loan['term_months']) ?> months
                <?php if ($loan['request_channel'] === 'member_portal'): ?> · applied via member portal<?php endif; ?>
            </p>
        </div>
        <div class="ln-pills">
            <div class="ln-pill">
                <span class="n" style="font-size:.78rem;text-transform:uppercase;letter-spacing:.5px;"><?= e($status) ?></span>
                <span class="l">Status</span>
            </div>
            <?php if ($isLive): ?>
                <div class="ln-pill"><span class="n"><?= e($money((int) $loan['outstanding_minor'])) ?></span><span class="l">Outstanding</span></div>
            <?php else: ?>
                <div class="ln-pill"><span class="n"><?= e($money((int) $loan['principal_minor'])) ?></span><span class="l">Principal</span></div>
            <?php endif; ?>
            <?php if ($inArrears): ?>
                <div class="ln-pill" style="background:rgba(0,0,0,.25);">
                    <span class="n"><?= e($money($arrearsMinor)) ?></span><span class="l"><?= e((string) $arrearsCount) ?> overdue</span>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="ln-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="ln-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <?php if ($inArrears): ?>
        <div class="ln-alert err">
            <strong>This loan is in arrears.</strong>
            <?= e((string) $arrearsCount) ?> installment<?= $arrearsCount === 1 ? ' is' : 's are' ?> past due,
            totalling <strong><?= e($money($arrearsMinor)) ?></strong> unpaid.
            <?php if ($lapsedGuarantors > 0): ?>
                <?= e((string) $lapsedGuarantors) ?> of its guarantors <?= $lapsedGuarantors === 1 ? 'is' : 'are' ?>
                no longer an active member, which weakens the security behind it.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (!$memberActive): ?>
        <div class="ln-alert warn">
            The borrower is <strong><?= e((string) $loan['member_status']) ?></strong>, not active.
            <?php if (in_array($status, ['pending', 'approved'], true)): ?>
                This loan cannot be approved or disbursed until they are reactivated.
            <?php else: ?>
                Repayments are still accepted — a suspended member still owes the SACCO.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($status === 'rejected' && $loan['rejection_reason'] !== null): ?>
        <div class="ln-alert err">
            <strong>Rejected.</strong> <?= e((string) $loan['rejection_reason']) ?>
        </div>
    <?php endif; ?>

    <!-- Facts -->
    <div class="ln-card">
        <div class="ln-facts">
            <div class="ln-fact"><div class="l">Principal</div><div class="v"><?= e($money((int) $loan['principal_minor'])) ?></div></div>
            <?php if ($isLive || $status === 'closed'): ?>
                <div class="ln-fact"><div class="l">Total repayable</div><div class="v"><?= e($money($totalDue)) ?></div></div>
                <div class="ln-fact"><div class="l">Repaid</div><div class="v"><?= e($money($totalPaid)) ?></div></div>
                <div class="ln-fact"><div class="l">Outstanding</div><div class="v"><?= e($money((int) $loan['outstanding_minor'])) ?></div></div>
            <?php endif; ?>
            <div class="ln-fact"><div class="l">Applied</div><div class="v sm"><?= e(date('d M Y', strtotime((string) $loan['applied_at']))) ?><br><span class="ln-muted"><?= e((string) ($loan['created_by_name'] ?? '—')) ?></span></div></div>
            <?php if ($loan['approved_at'] !== null): ?>
                <div class="ln-fact"><div class="l">Approved</div><div class="v sm"><?= e(date('d M Y', strtotime((string) $loan['approved_at']))) ?><br><span class="ln-muted"><?= e((string) ($loan['approved_by_name'] ?? '—')) ?></span></div></div>
            <?php endif; ?>
            <?php if ($loan['disbursed_at'] !== null): ?>
                <div class="ln-fact"><div class="l">Disbursed</div><div class="v sm"><?= e(date('d M Y', strtotime((string) $loan['disbursed_at']))) ?><br><span class="ln-muted"><?= e((string) ($loan['disbursed_by_name'] ?? '—')) ?></span></div></div>
            <?php endif; ?>
            <?php if ($loan['purpose'] !== null && $loan['purpose'] !== ''): ?>
                <div class="ln-fact"><div class="l">Purpose</div><div class="v sm"><?= e((string) $loan['purpose']) ?></div></div>
            <?php endif; ?>
        </div>

        <?php if ($isLive || $status === 'closed'): ?>
            <div style="padding:0 18px 18px;">
                <div style="display:flex;justify-content:space-between;font-size:.78rem;color:var(--h-muted);font-weight:600;">
                    <span>Repayment progress</span>
                    <span><?= e((string) $repaidPct) ?>%</span>
                </div>
                <div class="ln-prog <?= $inArrears ? 'late' : '' ?>"><span style="width:<?= e((string) $repaidPct) ?>%"></span></div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Lifecycle actions -->
    <?php if ($canDecide || $canDisburse): ?>
        <div class="ln-card">
            <div class="ln-card-head">
                <div class="ttl">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                    <h2><?= $canDecide ? 'Credit decision' : 'Disbursement' ?></h2>
                </div>
            </div>

            <?php if ($canDecide): ?>
                <?php if ($isOwnApplication): ?>
                    <div class="ln-blocked">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        <span>You captured this application, so you can't decide it yourself. A different manager must approve or reject it.</span>
                    </div>
                <?php else: ?>
                    <?php if ($approveBlocked): ?>
                        <div class="ln-blocked">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                            <span>The borrower is <strong><?= e((string) $loan['member_status']) ?></strong>. Approval will be refused — reactivate them, or reject the application.</span>
                        </div>
                    <?php endif; ?>
                    <div class="ln-body">
                        <div class="ln-actions">
                            <form method="POST" action="/loans/approve" data-guard-resubmit>
                                <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('loans.approve')) ?>">
                                <input type="hidden" name="uuid" value="<?= e($loan['uuid']) ?>">
                                <button type="submit" class="ln-approve" <?= $approveBlocked ? 'disabled' : '' ?> data-loading-text="Approving…">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                                    Approve loan
                                </button>
                            </form>
                            <form method="POST" action="/loans/reject" class="ln-reject-form" data-guard-resubmit>
                                <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('loans.reject')) ?>">
                                <input type="hidden" name="uuid" value="<?= e($loan['uuid']) ?>">
                                <input type="text" name="reason" maxlength="255" required placeholder="Reason for rejection (required)" autocomplete="off">
                                <button type="submit" class="ln-reject">Reject</button>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($canDisburse): ?>
                <?php if ($disburseBlocked): ?>
                    <div class="ln-blocked">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        <span>
                            <?php if (!$memberActive): ?>
                                The borrower is <strong><?= e((string) $loan['member_status']) ?></strong>, not active. Disbursement will be refused.
                            <?php else: ?>
                                This product requires at least one accepted guarantor before the money can be released.
                            <?php endif; ?>
                        </span>
                    </div>
                <?php endif; ?>
                <div class="ln-body">
                    <p style="margin:0 0 14px;font-size:.86rem;color:var(--h-muted);">
                        Releasing <strong style="color:var(--h-ink);"><?= e($money((int) $loan['principal_minor'])) ?></strong>
                        into <?= e($loan['first_name']) ?>'s savings account, and generating the repayment schedule.
                        This is the point of no return.
                    </p>
                    <form method="POST" action="/loans/disburse" data-guard-resubmit>
                        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('loans.disburse')) ?>">
                        <input type="hidden" name="uuid" value="<?= e($loan['uuid']) ?>">
                        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                        <button type="submit" class="ln-disburse" <?= $disburseBlocked ? 'disabled' : '' ?> data-loading-text="Disbursing…">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="19" x2="12" y2="5"/><polyline points="5 12 12 5 19 12"/></svg>
                            Disburse <?= e($money((int) $loan['principal_minor'])) ?>
                        </button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- Guarantors -->
    <div class="ln-card">
        <div class="ln-card-head">
            <div class="ttl">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/></svg>
                <h2>Guarantors</h2>
            </div>
            <span class="ln-muted">
                <?= e((string) $acceptedGuarantors) ?> accepted<?php if ($guaranteedTotal > 0): ?> · <?= e($money($guaranteedTotal)) ?> guaranteed<?php endif; ?>
                <?php if ($needsGuarantors): ?> · required by this product<?php endif; ?>
            </span>
        </div>

        <?php if ($guarantors === []): ?>
            <div class="ln-empty" style="padding:30px 20px;">
                <p>No guarantors</p>
                <span><?= $needsGuarantors
                    ? 'This product requires at least one before disbursement.'
                    : 'This product does not require guarantors.' ?></span>
            </div>
        <?php else: ?>
            <?php foreach ($guarantors as $g): ?>
                <div class="ln-guarantor">
                    <div>
                        <a class="who ln-link" href="/members/view?uuid=<?= e($g['member_uuid']) ?>">
                            <?= e($g['first_name'] . ' ' . $g['last_name']) ?>
                        </a>
                        <div class="ln-sub">
                            <?= e($g['member_no']) ?>
                            <?php if ($g['status'] === 'accepted' && $g['member_status'] !== 'active'): ?>
                                · <span style="color:#c62828;font-weight:600;">now <?= e((string) $g['member_status']) ?> — security weakened</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div style="display:flex;align-items:center;gap:12px;">
                        <span style="font-weight:700;font-variant-numeric:tabular-nums;"><?= e($money((int) $g['guaranteed_amount_minor'])) ?></span>
                        <span class="lbadge <?= $g['status'] === 'accepted' ? 'ok' : 'mute' ?>"><?= e((string) $g['status']) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($canManageGuarantors): ?>
            <div class="ln-body" style="border-top:1px solid var(--h-line);background:#f8fafb;">
                <form method="POST" action="/loans/add_guarantor" data-guard-resubmit
                      style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;">
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('loans.add_guarantor')) ?>">
                    <input type="hidden" name="loan_uuid" value="<?= e($loan['uuid']) ?>">
                    <div class="hfld" style="flex:1;min-width:170px;margin:0;">
                        <label for="guarantor_member_no">Guarantor member number</label>
                        <input type="text" id="guarantor_member_no" name="guarantor_member_no" required autocomplete="off" placeholder="e.g. KPAS-000002">
                    </div>
                    <div class="hfld" style="flex:1;min-width:150px;margin:0;">
                        <label for="guaranteed_amount">Amount guaranteed (<?= e($currency) ?>)</label>
                        <input type="text" id="guaranteed_amount" name="guaranteed_amount" inputmode="decimal" required autocomplete="off" placeholder="0">
                    </div>
                    <button type="submit" class="hbtn hbtn-csv" style="padding:11px 18px;">Add guarantor</button>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <!-- Schedule -->
    <?php if ($schedule !== []): ?>
        <div class="ln-card">
            <div class="ln-card-head">
                <div class="ttl">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                    <h2>Repayment schedule</h2>
                </div>
                <a class="hbtn hbtn-pdf" href="/loans/schedule_pdf?uuid=<?= e($loan['uuid']) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                    Schedule PDF
                </a>
            </div>

            <?php
            // ONE token for the whole schedule, minted before the loop.
            //
            // Csrf::token() stores a single token per intent and overwrites it on
            // every call. Minting inside the loop therefore leaves only the LAST
            // installment's token valid and quietly breaks "Pay" on every other
            // row with "Security check failed". Mint once, reuse in each form:
            // verify() consumes it, so exactly one repayment lands per page load
            // and the redirect issues a fresh one.
            $repayToken = $canRecordRepayment ? Csrf::token('loans.record_repayment') : '';
            ?>
            <div class="ln-wrap">
                <table class="ln-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Due date</th>
                            <th style="text-align:right">Principal</th>
                            <th style="text-align:right">Interest</th>
                            <th style="text-align:right">Total due</th>
                            <th style="text-align:right">Paid</th>
                            <th>Status</th>
                            <?php if ($canRecordRepayment): ?><th>Record payment</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($schedule as $row): ?>
                            <?php
                            $due = (int) $row['principal_due_minor'] + (int) $row['interest_due_minor'];
                            $paid = (int) $row['principal_paid_minor'] + (int) $row['interest_paid_minor'];
                            $remaining = max(0, $due - $paid);
                            $settled = $row['status'] === 'paid';
                            $late = !$settled && $row['due_date'] < $today;
                            ?>
                            <tr class="<?= $late ? 'overdue' : '' ?>">
                                <td style="font-weight:700;"><?= e((string) $row['installment_no']) ?></td>
                                <td>
                                    <?= e(date('d M Y', strtotime((string) $row['due_date']))) ?>
                                    <?php if ($late): ?>
                                        <div class="ln-sub" style="color:#c62828;font-weight:700;">
                                            <?= e((string) max(1, (int) floor((strtotime($today) - strtotime((string) $row['due_date'])) / 86400))) ?> days late
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="num" style="font-weight:500;"><?= e($money((int) $row['principal_due_minor'])) ?></td>
                                <td class="num" style="font-weight:500;"><?= e($money((int) $row['interest_due_minor'])) ?></td>
                                <td class="num"><?= e($money($due)) ?></td>
                                <td class="num" style="color:<?= $paid > 0 ? '#2e7d32' : 'var(--h-muted)' ?>;"><?= e($money($paid)) ?></td>
                                <td><span class="lbadge <?= $late ? 'overdue' : e((string) $row['status']) ?>"><?= $late ? 'overdue' : e(str_replace('_', ' ', (string) $row['status'])) ?></span></td>
                                <?php if ($canRecordRepayment): ?>
                                    <td>
                                        <?php if (!$settled): ?>
                                            <form method="POST" action="/loans/record_repayment" class="ln-pay" data-guard-resubmit>
                                                <input type="hidden" name="_csrf_token" value="<?= e($repayToken) ?>">
                                                <input type="hidden" name="loan_uuid" value="<?= e($loan['uuid']) ?>">
                                                <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                                                <input type="hidden" name="schedule_id" value="<?= e((string) $row['id']) ?>">
                                                <input type="text" name="amount" inputmode="decimal" required
                                                       placeholder="<?= e(number_format($remaining / (10 ** $decimals), $decimals, '.', '')) ?>"
                                                       aria-label="Repayment amount for installment <?= e((string) $row['installment_no']) ?>">
                                                <select name="source" aria-label="Payment source">
                                                    <option value="cash">Cash</option>
                                                    <option value="savings">Savings</option>
                                                </select>
                                                <button type="submit" data-loading-text="…">Pay</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="ln-muted">Settled</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <!-- Repayments -->
    <?php if ($repayments !== []): ?>
        <div class="ln-card">
            <div class="ln-card-head">
                <div class="ttl">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 1v22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                    <h2>Repayments received</h2>
                </div>
                <span class="ln-muted"><?= e((string) count($repayments)) ?> payment<?= count($repayments) === 1 ? '' : 's' ?> · <?= e($money($totalPaid)) ?></span>
            </div>

            <div class="ln-wrap">
                <table class="ln-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Inst.</th>
                            <th style="text-align:right">Amount</th>
                            <th style="text-align:right">Principal</th>
                            <th style="text-align:right">Interest</th>
                            <th>Source</th>
                            <th>Received by</th>
                            <th style="width:56px">Receipt</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($repayments as $rp): ?>
                            <tr>
                                <td class="ln-muted"><?= e(date('d M Y H:i', strtotime((string) $rp['paid_at']))) ?></td>
                                <td><?= $rp['installment_no'] !== null ? e((string) $rp['installment_no']) : '<span class="ln-muted">—</span>' ?></td>
                                <td class="num"><?= e($money((int) $rp['amount_paid_minor'])) ?></td>
                                <td class="num" style="font-weight:500;"><?= e($money((int) $rp['principal_component_minor'])) ?></td>
                                <td class="num" style="font-weight:500;"><?= e($money((int) $rp['interest_component_minor'])) ?></td>
                                <td><span class="lbadge mute"><?= e((string) $rp['source']) ?></span></td>
                                <td class="ln-muted"><?= e((string) ($rp['received_by_name'] ?? '—')) ?></td>
                                <td>
                                    <a class="ln-ic" href="/loans/receipt_pdf?uuid=<?= e($rp['uuid']) ?>" title="Download receipt" aria-label="Download receipt">
                                        <svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
