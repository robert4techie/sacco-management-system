<?php

declare(strict_types=1);

/**
 * src/dividends/view.php (GET /dividends/view?uuid=…)
 *
 * One dividend declaration: the rates, the total, every member's allocation, and the
 * approve / reject / distribute controls the current state allows.
 *
 * DISTRIBUTION REQUIRES THE REGISTRAR'S WRITTEN CONSENT. Uganda requires a SACCO to
 * obtain the Registrar's prior written consent before distributing a dividend, and
 * the AGM must have resolved on it. The reference is captured here so the SACCO can
 * evidence it afterwards — to the Registrar, to an auditor, and to its own members.
 *
 * Consent is a governance control, not a financial one: it authorises a distribution
 * out of a surplus that exists. It is never an override for an over-declaration —
 * that is refused at declaration and stays refused.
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
require_permission('dividends.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$uuid = (string) ($_GET['uuid'] ?? '');
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$run = Database::scoped(
    "SELECT dr.*, creator.full_name AS created_by_name, approver.full_name AS approved_by_name,
            rejecter.full_name AS rejected_by_name, distributor.full_name AS distributed_by_name
     FROM dividend_runs dr
     LEFT JOIN users creator ON creator.id = dr.created_by
     LEFT JOIN users approver ON approver.id = dr.approved_by
     LEFT JOIN users rejecter ON rejecter.id = dr.rejected_by
     LEFT JOIN users distributor ON distributor.id = dr.distributed_by
     WHERE dr.uuid = :uuid AND dr.{tenant_scope}",
    ['uuid' => $uuid]
)->fetch();

if ($run === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$allocations = Database::scoped(
    "SELECT dp.share_capital_minor, dp.savings_balance_minor, dp.share_dividend_minor,
            dp.savings_interest_minor, dp.amount_minor, dp.shares_awarded, dp.remainder_to_savings_minor,
            m.first_name, m.last_name, m.member_no
     FROM dividend_payments dp
     JOIN members m ON m.id = dp.member_id
     WHERE dp.dividend_run_id = :run AND dp.{tenant_scope}
     ORDER BY dp.amount_minor DESC",
    ['run' => (int) $run['id']]
)->fetchAll();

$roleId = (int) SessionManager::roleId();
$userId = (int) SessionManager::userId();

// Maker-checker: whoever declared it cannot be the one who approves it.
$isDeclarer = (int) $run['created_by'] === $userId;
$canDecide = RoleChecker::hasPermission($roleId, 'dividends.approve')
    && $run['status'] === 'declared'
    && !$isDeclarer;
$canDistribute = RoleChecker::hasPermission($roleId, 'dividends.distribute')
    && $run['status'] === 'approved';

$isDistributed = $run['status'] === 'distributed';

$pageTitle = 'Dividend FY ' . $run['financial_year'];
$activeNavItem = 'dividends';
$successMessage = flash_get('dividends_success');
$errorMessage = flash_get('dividends_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/dividends.css">

<main class="app-content dv" id="main-content">

    <a href="/dividends/list" class="dv-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to dividends
    </a>

    <div class="dv-head">
        <div>
            <h1>Dividend — FY <?= e((string) $run['financial_year']) ?></h1>
            <p><?= e((string) count($allocations)) ?> members · declared by <?= e((string) ($run['created_by_name'] ?? '—')) ?></p>
        </div>
        <div class="dv-pills">
            <div class="dv-pill"><span class="n"><?= e($money((int) $run['total_amount_minor'])) ?></span><span class="l">Total</span></div>
            <span class="dv-badge <?= e((string) $run['status']) ?>" style="font-size:.75rem;padding:7px 15px;"><?= e((string) $run['status']) ?></span>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="dv-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="dv-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="dv-card">
        <table class="dv-kv">
            <tr><td>Rate on shares</td><td><?= e(number_format((int) $run['share_rate_bps'] / 100, 2)) ?>%</td></tr>
            <tr><td>Rate on savings</td><td><?= e(number_format((int) $run['savings_rate_bps'] / 100, 2)) ?>%</td></tr>
            <tr><td>Members receive it as</td><td><?= $run['destination'] === 'shares' ? 'Capitalised into shares' : "Credited to savings" ?></td></tr>
            <tr><td>Total</td><td><strong><?= e($money((int) $run['total_amount_minor'])) ?></strong></td></tr>
            <?php if (in_array($run['status'], ['approved', 'distributed'], true)): ?>
                <tr><td>Approved by</td><td><?= e((string) ($run['approved_by_name'] ?? '—')) ?><?= $run['approved_at'] ? ' on ' . e(date('j M Y', strtotime((string) $run['approved_at']))) : '' ?></td></tr>
            <?php endif; ?>
            <?php if ($run['status'] === 'rejected'): ?>
                <tr><td>Rejected by</td><td><?= e((string) ($run['rejected_by_name'] ?? '—')) ?></td></tr>
                <tr><td>Reason</td><td><?= e((string) ($run['rejection_reason'] ?? '—')) ?></td></tr>
            <?php endif; ?>
            <?php if ($isDistributed): ?>
                <tr><td>Distributed by</td><td><?= e((string) ($run['distributed_by_name'] ?? '—')) ?><?= $run['distributed_at'] ? ' on ' . e(date('j M Y', strtotime((string) $run['distributed_at']))) : '' ?></td></tr>
                <tr><td>AGM resolution</td><td><?= $run['agm_resolution_date'] ? e(date('j M Y', strtotime((string) $run['agm_resolution_date']))) : '—' ?></td></tr>
                <tr><td>Registrar's consent</td><td><strong><?= e((string) ($run['registrar_consent_ref'] ?? '—')) ?></strong><?= $run['registrar_consent_date'] ? ' · ' . e(date('j M Y', strtotime((string) $run['registrar_consent_date']))) : '' ?></td></tr>
            <?php endif; ?>
        </table>
    </div>

    <?php if ($run['status'] === 'declared' && $isDeclarer): ?>
        <div class="dv-warn">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <span>You declared this dividend, so you cannot also approve it. Someone else with approval rights must review it — that separation is the point of the control.</span>
        </div>
    <?php endif; ?>

    <?php if ($canDecide): ?>
        <div class="dv-card">
            <div class="dv-card-head"><div class="ttl"><h2>Approval decision</h2></div></div>
            <div class="dv-body">
                <p class="dv-post" style="margin-bottom:16px;">
                    Approving posts <code>Dr Retained Earnings</code><code>Cr Dividends Payable</code> —
                    recognising what the SACCO now owes its members. No money moves to anyone yet.
                </p>
                <div style="display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap;">
                    <form method="POST" action="/dividends/approve" data-guard-resubmit>
                        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('dividends.approve')) ?>">
                        <input type="hidden" name="uuid" value="<?= e((string) $run['uuid']) ?>">
                        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                        <button type="submit" class="hbtn hbtn-primary" data-loading-text="Approving…">Approve</button>
                    </form>
                    <form method="POST" action="/dividends/reject" style="flex:1;min-width:280px;">
                        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('dividends.reject')) ?>">
                        <input type="hidden" name="uuid" value="<?= e((string) $run['uuid']) ?>">
                        <div style="display:flex;gap:8px;">
                            <input type="text" name="reason" placeholder="Reason for rejection" required maxlength="255"
                                   style="flex:1;padding:10px 12px;border:1.5px solid var(--h-line);border-radius:9px;font-family:inherit;">
                            <button type="submit" class="hbtn hbtn-outline" style="color:#c62828;border-color:#ef9a9a;">Reject</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($canDistribute): ?>
        <div class="dv-card">
            <div class="dv-card-head"><div class="ttl"><h2>Distribute</h2></div></div>
            <div class="dv-body">
                <div class="dv-warn">
                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <span>
                        <strong>Uganda requires the Registrar's prior written consent before a SACCO distributes a
                        dividend</strong>, and the AGM must have resolved on it. Record both below. This is not a
                        formality: it is what the SACCO shows the Registrar, an auditor, or a member who asks by what
                        authority their money was paid out. This step cannot be undone.
                    </span>
                </div>

                <form method="POST" action="/dividends/distribute" data-guard-resubmit novalidate>
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('dividends.distribute')) ?>">
                    <input type="hidden" name="uuid" value="<?= e((string) $run['uuid']) ?>">
                    <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">

                    <div class="dv-grid-2">
                        <div class="hfld">
                            <label for="agm_resolution_date">AGM resolution date</label>
                            <input type="date" id="agm_resolution_date" name="agm_resolution_date"
                                   value="<?= e(old('agm_resolution_date')) ?>" max="<?= e(date('Y-m-d')) ?>" required>
                        </div>
                        <div class="hfld">
                            <label for="registrar_consent_date">Registrar's consent date</label>
                            <input type="date" id="registrar_consent_date" name="registrar_consent_date"
                                   value="<?= e(old('registrar_consent_date')) ?>" max="<?= e(date('Y-m-d')) ?>" required>
                        </div>
                    </div>

                    <div class="hfld">
                        <label for="registrar_consent_ref">Registrar's written consent reference</label>
                        <input type="text" id="registrar_consent_ref" name="registrar_consent_ref"
                               value="<?= e(old('registrar_consent_ref')) ?>" maxlength="120" required
                               autocomplete="off" placeholder="e.g. UMRA/SACCO/2025/0142">
                        <div class="hint">The reference on the Registrar's letter. Required — no consent, no distribution.</div>
                    </div>

                    <p class="dv-post" style="margin:14px 0 16px;">
                        <strong>This posts:</strong>
                        <code>Dr Dividends Payable</code>
                        <code>Cr <?= $run['destination'] === 'shares' ? 'Member Share Capital' : "Member Savings" ?></code>
                        — settling the liability by moving each member's amount into their
                        <?= $run['destination'] === 'shares' ? 'shares' : 'savings' ?>.
                    </p>

                    <button type="submit" class="hsubmit" style="max-width:300px;" data-loading-text="Distributing…">
                        Distribute <?= e($money((int) $run['total_amount_minor'])) ?>
                    </button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <div class="dv-card">
        <div class="dv-card-head">
            <div class="ttl"><h2>Member allocations</h2></div>
            <span class="dv-muted"><?= e((string) count($allocations)) ?> members</span>
        </div>
        <div class="dv-wrap">
            <table class="dv-table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th style="text-align:right;width:130px">On shares</th>
                        <th style="text-align:right;width:130px">On savings</th>
                        <th style="text-align:right;width:140px">Total</th>
                        <?php if ($isDistributed && $run['destination'] === 'shares'): ?>
                            <th style="text-align:right;width:90px">Shares</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($allocations as $a): ?>
                        <tr>
                            <td>
                                <?= e($a['first_name'] . ' ' . $a['last_name']) ?>
                                <div class="dv-sub"><?= e((string) $a['member_no']) ?></div>
                            </td>
                            <td class="num dv-muted"><?= e($money((int) $a['share_dividend_minor'])) ?></td>
                            <td class="num dv-muted"><?= e($money((int) $a['savings_interest_minor'])) ?></td>
                            <td class="num" style="font-weight:700;"><?= e($money((int) $a['amount_minor'])) ?></td>
                            <?php if ($isDistributed && $run['destination'] === 'shares'): ?>
                                <td class="num"><?= e((string) $a['shares_awarded']) ?></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($allocations === []): ?>
                        <tr><td colspan="5" class="dv-muted">No allocations.</td></tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="cl">
                        <td colspan="3" style="font-weight:800;">Total</td>
                        <td class="num" style="font-weight:800;"><?= e($money((int) $run['total_amount_minor'])) ?></td>
                        <?php if ($isDistributed && $run['destination'] === 'shares'): ?><td></td><?php endif; ?>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
