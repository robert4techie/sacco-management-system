<?php

declare(strict_types=1);

/**
 * src/portal/dashboard.php (GET /portal/dashboard)
 *
 * Member's at-a-glance overview: total savings, active loan balance, and
 * shareholding value, plus their most recent savings activity. All queries
 * are scoped to THIS member's id (from the portal session) as well as the
 * tenant, so a member can only ever see their own figures.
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

$savingsTotal = (int) (Database::scoped(
    "SELECT COALESCE(SUM(balance_minor),0) s FROM savings_accounts WHERE member_id = :mid AND {tenant_scope}",
    ['mid' => $memberId]
)->fetch()['s']);

$loanOutstanding = (int) (Database::scoped(
    "SELECT COALESCE(SUM(outstanding_minor),0) s FROM loans WHERE member_id = :mid AND status IN ('disbursed','active') AND {tenant_scope}",
    ['mid' => $memberId]
)->fetch()['s']);

$shares = Database::scoped(
    "SELECT COALESCE(SUM(ms.shares_held),0) AS total_shares,
            COALESCE(SUM(ms.shares_held * sp.share_value_minor),0) AS value_minor
     FROM member_shares ms JOIN share_products sp ON sp.id = ms.product_id
     WHERE ms.member_id = :mid AND ms.{tenant_scope}",
    ['mid' => $memberId]
)->fetch();

$recent = Database::scoped(
    "SELECT st.type, st.amount_minor, st.balance_after_minor, st.created_at, sa.account_no
     FROM savings_transactions st
     JOIN savings_accounts sa ON sa.id = st.account_id
     WHERE sa.member_id = :mid AND st.{tenant_scope}
     ORDER BY st.created_at DESC, st.id DESC
     LIMIT 5",
    ['mid' => $memberId]
)->fetchAll();

$pageTitle = 'Overview';
$activePortalNav = 'dashboard';

require __DIR__ . '/../../includes/layouts/portal_header.php';
?>
    <h1 class="page-title">Welcome back, <?= e($member['first_name']) ?></h1>
    <p class="page-sub">Member <?= e($member['member_no']) ?></p>

    <div class="grid" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); margin-bottom: 28px;">
        <div class="card">
            <div style="font-size: 13px; color: var(--muted); margin-bottom: 6px;">Total savings</div>
            <div style="font-size: 24px; font-weight: 700;" class="num"><?= e($money($savingsTotal)) ?></div>
        </div>
        <div class="card">
            <div style="font-size: 13px; color: var(--muted); margin-bottom: 6px;">Loan balance</div>
            <div style="font-size: 24px; font-weight: 700;" class="num"><?= e($money($loanOutstanding)) ?></div>
        </div>
        <div class="card">
            <div style="font-size: 13px; color: var(--muted); margin-bottom: 6px;">Shares (<?= e((string) (int) $shares['total_shares']) ?>)</div>
            <div style="font-size: 24px; font-weight: 700;" class="num"><?= e($money((int) $shares['value_minor'])) ?></div>
        </div>
    </div>

    <div class="card">
        <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 6px;">
            <h2 style="font-size: 16px; margin: 0;">Recent savings activity</h2>
            <a href="/portal/savings" style="font-size: 13.5px; text-decoration: none;">View all &rarr;</a>
        </div>
        <?php if ($recent === []): ?>
            <p style="color: var(--muted); font-size: 14px; margin: 12px 0 0;">No transactions yet.</p>
        <?php else: ?>
            <table class="data" style="margin-top: 8px;">
                <thead><tr><th>Date</th><th>Account</th><th>Type</th><th class="num">Amount</th><th class="num">Balance</th></tr></thead>
                <tbody>
                    <?php foreach ($recent as $t): ?>
                        <tr>
                            <td style="color: var(--muted);"><?= e($t['created_at']) ?></td>
                            <td><?= e($t['account_no']) ?></td>
                            <td style="text-transform: capitalize;"><?= e($t['type']) ?></td>
                            <td class="num"><?= e($money((int) $t['amount_minor'])) ?></td>
                            <td class="num"><?= e($money((int) $t['balance_after_minor'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php require __DIR__ . '/../../includes/layouts/portal_footer.php'; ?>
