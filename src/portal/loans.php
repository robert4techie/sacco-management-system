<?php

declare(strict_types=1);

/**
 * src/portal/loans.php (GET /portal/loans)
 *
 * The member's loans with their repayment schedules. Scoped to this member —
 * read-only. Each loan shows principal, outstanding balance, status, and the
 * installment schedule with what's paid vs due.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\TenantContext;

require_member_login();

$tenant = TenantContext::current();
$member = load_current_member();
$memberId = (int) $member['id'];
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');
$money = fn (int $m) => Money::fromMinorUnits($m, $currency, $decimals)->format();

$loans = Database::scoped(
    "SELECT id, uuid, loan_no, principal_minor, outstanding_minor, term_months, interest_rate_bps, status, disbursed_at, applied_at
     FROM loans WHERE member_id = :mid AND {tenant_scope} ORDER BY applied_at DESC",
    ['mid' => $memberId]
)->fetchAll();

// Pull schedules for all of the member's loans in one query.
$schedulesByLoan = [];
if ($loans !== []) {
    $loanIds = implode(',', array_map(static fn ($l) => (int) $l['id'], $loans));
    $rows = Database::scoped(
        "SELECT loan_id, installment_no, due_date, principal_due_minor, interest_due_minor, penalty_due_minor, status
         FROM loan_schedules WHERE loan_id IN ({$loanIds}) AND {tenant_scope}
         ORDER BY loan_id, installment_no"
    )->fetchAll();
    foreach ($rows as $r) {
        $schedulesByLoan[(int) $r['loan_id']][] = $r;
    }
}

$statusColors = [
    'active' => ['#e6f4ea', '#0b7a44'], 'disbursed' => ['#e6f4ea', '#0b7a44'],
    'pending' => ['#fdf6e6', '#9a7b1d'], 'approved' => ['#e6f0fd', '#1d5bb5'],
    'closed' => ['#eef0ee', '#555'], 'rejected' => ['#fde6e6', '#b51d1d'],
];

$pageTitle = 'Loans';
$activePortalNav = 'loans';

require __DIR__ . '/../../includes/layouts/portal_header.php';
?>
    <h1 class="page-title">Loans</h1>
    <p class="page-sub">Your loans and repayment schedules.</p>

    <?php $portalFlash = flash_get('portal_flash'); if ($portalFlash !== null): ?>
        <div class="alert alert-info" style="max-width: 720px;"><?= e($portalFlash) ?></div>
    <?php endif; ?>

    <div style="margin-bottom: 20px;">
        <a href="/portal/loan_apply" style="display:inline-block; padding:10px 18px; background:var(--brand); color:#fff; border-radius:9px; text-decoration:none; font-weight:600; font-size:14px;">Apply for a loan</a>
    </div>

    <?php if ($loans === []): ?>
        <div class="card"><p style="color: var(--muted); margin: 0;">You don't have any loans on record.</p></div>
    <?php else: ?>
        <?php foreach ($loans as $loan): ?>
            <?php [$bg, $fg] = $statusColors[$loan['status']] ?? ['#eee', '#666']; ?>
            <div class="card" style="margin-bottom: 20px;">
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px;">
                    <div>
                        <div style="font-weight: 700; font-size: 16px;">Loan <?= e($loan['loan_no']) ?></div>
                        <div style="font-size: 12.5px; color: var(--muted);"><?= e((string) $loan['term_months']) ?> months · <?= e(number_format((int) $loan['interest_rate_bps'] / 100, 2)) ?>% interest</div>
                    </div>
                    <span class="pill" style="background: <?= $bg ?>; color: <?= $fg ?>;"><?= e($loan['status']) ?></span>
                </div>
                <div class="grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); margin-bottom: 4px;">
                    <div><div style="font-size: 12.5px; color: var(--muted);">Principal</div><div class="num" style="font-weight: 600;"><?= e($money((int) $loan['principal_minor'])) ?></div></div>
                    <div><div style="font-size: 12.5px; color: var(--muted);">Outstanding</div><div class="num" style="font-weight: 600;"><?= e($money((int) $loan['outstanding_minor'])) ?></div></div>
                    <div><div style="font-size: 12.5px; color: var(--muted);">Disbursed</div><div style="font-weight: 600;"><?= e($loan['disbursed_at'] ?: '—') ?></div></div>
                </div>

                <?php $sched = $schedulesByLoan[(int) $loan['id']] ?? []; ?>
                <?php if ($sched !== []): ?>
                    <details style="margin-top: 12px;">
                        <summary style="cursor: pointer; font-size: 13.5px; color: var(--brand-dark); font-weight: 600;">Repayment schedule (<?= e((string) count($sched)) ?> installments)</summary>
                        <table class="data" style="margin-top: 10px;">
                            <thead><tr><th>#</th><th>Due date</th><th class="num">Principal</th><th class="num">Interest</th><th class="num">Penalty</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($sched as $s): ?>
                                    <tr>
                                        <td><?= e((string) $s['installment_no']) ?></td>
                                        <td style="color: var(--muted);"><?= e($s['due_date']) ?></td>
                                        <td class="num"><?= e($money((int) $s['principal_due_minor'])) ?></td>
                                        <td class="num"><?= e($money((int) $s['interest_due_minor'])) ?></td>
                                        <td class="num"><?= e($money((int) $s['penalty_due_minor'])) ?></td>
                                        <td style="text-transform: capitalize;"><?= e(str_replace('_', ' ', $s['status'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </details>
                    <?php if ($sched !== []): ?>
                        <div style="margin-top: 10px;">
                            <a href="/portal/loan_schedule_pdf?uuid=<?= e($loan['uuid']) ?>" style="font-size: 13px; font-weight: 600; text-decoration: none;">Download schedule (PDF) &rarr;</a>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
<?php require __DIR__ . '/../../includes/layouts/portal_footer.php'; ?>
