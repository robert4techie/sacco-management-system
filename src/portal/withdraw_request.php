<?php

declare(strict_types=1);

/**
 * src/portal/withdraw_request.php (GET /portal/withdraw_request)
 *
 * Lets a member request a withdrawal from one of their own savings accounts.
 * The request is always routed for staff approval (it never posts money
 * directly from the portal): submitting creates a pending_withdrawal that a
 * manager approves or rejects. The member picks one of their own accounts and
 * an amount within its balance.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\Csrf;
use App\Core\Database;
use App\Core\Money;
use App\Core\TenantContext;

require_member_login();

$tenant = TenantContext::current();
$member = load_current_member();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');
$money = fn (int $m) => Money::fromMinorUnits($m, $currency, $decimals)->format();

$accounts = Database::scoped(
    "SELECT id, account_no, balance_minor FROM savings_accounts
     WHERE member_id = :mid AND status = 'active' AND {tenant_scope} ORDER BY opened_at",
    ['mid' => (int) $member['id']]
)->fetchAll();

$pageTitle = 'Request a withdrawal';
$activePortalNav = 'savings';
$error = flash_get('portal_wd_error');
$old = flash_get('old_input') ?? [];

require __DIR__ . '/../../includes/layouts/portal_header.php';
?>
    <h1 class="page-title">Request a withdrawal</h1>
    <p class="page-sub">Your request will be reviewed by staff before any funds are released.</p>

    <?php if ($error !== null): ?><div class="alert alert-error" style="max-width: 520px;"><?= e($error) ?></div><?php endif; ?>

    <?php if ($accounts === []): ?>
        <div class="card"><p style="color: var(--muted); margin: 0;">You don't have an active savings account to withdraw from.</p></div>
    <?php else: ?>
        <div class="card" style="max-width: 520px;">
            <form method="POST" action="/portal/withdraw_request" novalidate>
                <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('portal.withdraw_request')) ?>">

                <div style="margin-bottom: 16px;">
                    <label style="display:block; font-size:13.5px; font-weight:600; margin-bottom:5px;" for="account_id">From account</label>
                    <select id="account_id" name="account_id" required style="width:100%; padding:11px 12px; border:1.5px solid var(--border); border-radius:8px; font-size:15px;">
                        <?php foreach ($accounts as $a): ?>
                            <option value="<?= (int) $a['id'] ?>" <?= (string) ($old['account_id'] ?? '') === (string) $a['id'] ? 'selected' : '' ?>>
                                <?= e($a['account_no']) ?> — balance <?= e($money((int) $a['balance_minor'])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="margin-bottom: 16px;">
                    <label style="display:block; font-size:13.5px; font-weight:600; margin-bottom:5px;" for="amount">Amount (<?= e($currency) ?>)</label>
                    <input type="text" id="amount" name="amount" inputmode="decimal" value="<?= e((string) ($old['amount'] ?? '')) ?>" placeholder="e.g. 100000" required style="width:100%; padding:11px 12px; border:1.5px solid var(--border); border-radius:8px; font-size:15px;">
                </div>

                <div style="margin-bottom: 20px;">
                    <label style="display:block; font-size:13.5px; font-weight:600; margin-bottom:5px;" for="note">Note <span style="color:var(--muted); font-weight:400;">(optional)</span></label>
                    <input type="text" id="note" name="note" maxlength="255" value="<?= e((string) ($old['note'] ?? '')) ?>" style="width:100%; padding:11px 12px; border:1.5px solid var(--border); border-radius:8px; font-size:15px;">
                </div>

                <button type="submit" style="padding:12px 24px; background:var(--brand); color:#fff; border:none; border-radius:9px; font-size:15px; font-weight:600; cursor:pointer;">Submit request</button>
                <a href="/portal/savings" style="margin-left: 14px; font-size: 14px;">Cancel</a>
            </form>
        </div>
    <?php endif; ?>
<?php require __DIR__ . '/../../includes/layouts/portal_footer.php'; ?>
