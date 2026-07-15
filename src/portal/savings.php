<?php

declare(strict_types=1);

/**
 * src/portal/savings.php (GET /portal/savings)
 *
 * The member's savings accounts and full transaction history. Scoped to this
 * member's id and tenant — read-only.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\Paginator;
use App\Core\TenantContext;

require_member_login();

$tenant = TenantContext::current();
$member = load_current_member();
$memberId = (int) $member['id'];
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');
$money = fn (int $m) => Money::fromMinorUnits($m, $currency, $decimals)->format();

$accounts = Database::scoped(
    "SELECT id, account_no, balance_minor, status, opened_at FROM savings_accounts
     WHERE member_id = :mid AND {tenant_scope} ORDER BY opened_at",
    ['mid' => $memberId]
)->fetchAll();

$accountIds = array_map(static fn ($a) => (int) $a['id'], $accounts);

$transactions = [];
$paginator = null;
if ($accountIds !== []) {
    $inList = implode(',', array_map('intval', $accountIds));
    $totalCount = (int) Database::scoped(
        "SELECT COUNT(*) c FROM savings_transactions WHERE account_id IN ({$inList}) AND {tenant_scope}"
    )->fetch()['c'];
    $paginator = Paginator::fromRequest($totalCount, 25);
    $transactions = Database::scoped(
        "SELECT st.type, st.amount_minor, st.balance_after_minor, st.reference, st.created_at, sa.account_no
         FROM savings_transactions st JOIN savings_accounts sa ON sa.id = st.account_id
         WHERE st.account_id IN ({$inList}) AND st.{tenant_scope}
         ORDER BY st.created_at DESC, st.id DESC
         LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset()
    )->fetchAll();
}

$pageTitle = 'Savings';
$activePortalNav = 'savings';

require __DIR__ . '/../../includes/layouts/portal_header.php';
?>
    <h1 class="page-title">Savings</h1>
    <p class="page-sub">Your savings accounts and transaction history.</p>

    <?php $portalFlash = flash_get('portal_flash'); if ($portalFlash !== null): ?>
        <div class="alert alert-info" style="max-width: 720px;"><?= e($portalFlash) ?></div>
    <?php endif; ?>

    <?php if ($accounts !== []): ?>
        <div style="margin-bottom: 20px;">
            <a href="/portal/withdraw_request" style="display:inline-block; padding:10px 18px; background:var(--brand); color:#fff; border-radius:9px; text-decoration:none; font-weight:600; font-size:14px;">Request a withdrawal</a>
        </div>
    <?php endif; ?>

    <?php if ($accounts === []): ?>
        <div class="card"><p style="color: var(--muted); margin: 0;">You don't have a savings account yet.</p></div>
    <?php else: ?>
        <div class="grid" style="grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); margin-bottom: 26px;">
            <?php foreach ($accounts as $a): ?>
                <div class="card">
                    <div style="font-size: 13px; color: var(--muted); margin-bottom: 4px;">Account <?= e($a['account_no']) ?></div>
                    <div style="font-size: 22px; font-weight: 700;" class="num"><?= e($money((int) $a['balance_minor'])) ?></div>
                    <div style="font-size: 12.5px; color: var(--muted); margin-top: 6px; text-transform: capitalize;"><?= e($a['status']) ?> · opened <?= e($a['opened_at']) ?></div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="card">
            <h2 style="font-size: 16px; margin: 0 0 10px;">Transactions</h2>
            <?php if ($transactions === []): ?>
                <p style="color: var(--muted); font-size: 14px;">No transactions yet.</p>
            <?php else: ?>
                <table class="data">
                    <thead><tr><th>Date</th><th>Account</th><th>Type</th><th>Reference</th><th class="num">Amount</th><th class="num">Balance</th></tr></thead>
                    <tbody>
                        <?php foreach ($transactions as $t): ?>
                            <tr>
                                <td style="color: var(--muted); white-space: nowrap;"><?= e($t['created_at']) ?></td>
                                <td><?= e($t['account_no']) ?></td>
                                <td style="text-transform: capitalize;"><?= e($t['type']) ?></td>
                                <td style="color: var(--muted);"><?= e($t['reference'] ?: '—') ?></td>
                                <td class="num"><?= e($money((int) $t['amount_minor'])) ?></td>
                                <td class="num"><?= e($money((int) $t['balance_after_minor'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if ($paginator !== null && $paginator->totalPages() > 1): ?>
                    <div style="margin-top: 14px; display: flex; gap: 12px; align-items: center; font-size: 13.5px;">
                        <?php if ($paginator->hasPrevious()): ?><a href="?page=<?= $paginator->currentPage() - 1 ?>">&larr; Previous</a><?php endif; ?>
                        <span style="color: var(--muted);">Page <?= $paginator->currentPage() ?> of <?= $paginator->totalPages() ?></span>
                        <?php if ($paginator->hasNext()): ?><a href="?page=<?= $paginator->currentPage() + 1 ?>">Next &rarr;</a><?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>
<?php require __DIR__ . '/../../includes/layouts/portal_footer.php'; ?>
