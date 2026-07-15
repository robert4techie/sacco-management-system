<?php

declare(strict_types=1);

/**
 * src/portal/loan_apply.php (GET /portal/loan_apply)
 *
 * Lets a signed-in member apply for a loan from the self-service portal. They
 * pick an active loan product, enter an amount and term (bounded by the
 * product), and a purpose. Submitting creates a 'pending' loan application
 * (request_channel = member_portal, no staff maker) that flows into the normal
 * staff loan-approval queue. The member cannot approve or disburse anything.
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

$products = Database::scoped(
    "SELECT id, name, interest_rate_bps, interest_method, max_amount_minor, max_term_months, requires_guarantors
     FROM loan_products WHERE status = 'active' AND {tenant_scope} ORDER BY name"
)->fetchAll();

$pageTitle = 'Apply for a loan';
$activePortalNav = 'loans';
$error = flash_get('portal_loan_error');
$old = flash_get('old_input') ?? [];

require __DIR__ . '/../../includes/layouts/portal_header.php';
?>
    <h1 class="page-title">Apply for a loan</h1>
    <p class="page-sub">Submit an application for review. You'll be notified once it's been assessed.</p>

    <?php if ($error !== null): ?><div class="alert alert-error" style="max-width: 520px;"><?= e($error) ?></div><?php endif; ?>

    <?php if ($products === []): ?>
        <div class="card"><p style="color: var(--muted); margin: 0;">No loan products are available right now. Please check back later.</p></div>
    <?php else: ?>
        <div class="card" style="max-width: 560px;">
            <form method="POST" action="/portal/loan_apply" novalidate>
                <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('portal.loan_apply')) ?>">

                <div style="margin-bottom: 16px;">
                    <label style="display:block; font-size:13.5px; font-weight:600; margin-bottom:5px;" for="product_id">Loan product</label>
                    <select id="product_id" name="product_id" required style="width:100%; padding:11px 12px; border:1.5px solid var(--border); border-radius:8px; font-size:15px;">
                        <option value="">Choose a product…</option>
                        <?php foreach ($products as $p): ?>
                            <option value="<?= (int) $p['id'] ?>" <?= (string) ($old['product_id'] ?? '') === (string) $p['id'] ? 'selected' : '' ?>>
                                <?= e($p['name']) ?> — <?= e(number_format((int) $p['interest_rate_bps'] / 100, 2)) ?>%,
                                up to <?= e($money((int) $p['max_amount_minor'])) ?> / <?= e((string) $p['max_term_months']) ?> months
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="margin-bottom: 16px;">
                    <label style="display:block; font-size:13.5px; font-weight:600; margin-bottom:5px;" for="amount">Amount (<?= e($currency) ?>)</label>
                    <input type="text" id="amount" name="amount" inputmode="decimal" value="<?= e((string) ($old['amount'] ?? '')) ?>" placeholder="e.g. 500000" required style="width:100%; padding:11px 12px; border:1.5px solid var(--border); border-radius:8px; font-size:15px;">
                </div>

                <div style="margin-bottom: 16px;">
                    <label style="display:block; font-size:13.5px; font-weight:600; margin-bottom:5px;" for="term_months">Term (months)</label>
                    <input type="number" id="term_months" name="term_months" min="1" value="<?= e((string) ($old['term_months'] ?? '')) ?>" required style="width:100%; padding:11px 12px; border:1.5px solid var(--border); border-radius:8px; font-size:15px;">
                </div>

                <div style="margin-bottom: 20px;">
                    <label style="display:block; font-size:13.5px; font-weight:600; margin-bottom:5px;" for="purpose">Purpose <span style="color:var(--muted); font-weight:400;">(optional)</span></label>
                    <input type="text" id="purpose" name="purpose" maxlength="255" value="<?= e((string) ($old['purpose'] ?? '')) ?>" style="width:100%; padding:11px 12px; border:1.5px solid var(--border); border-radius:8px; font-size:15px;">
                </div>

                <button type="submit" style="padding:12px 24px; background:var(--brand); color:#fff; border:none; border-radius:9px; font-size:15px; font-weight:600; cursor:pointer;">Submit application</button>
                <a href="/portal/loans" style="margin-left: 14px; font-size: 14px;">Cancel</a>
            </form>
        </div>
        <p style="font-size: 12.5px; color: var(--muted); margin-top: 14px; max-width: 560px;">Some loans may require guarantors; if so, our team will be in touch after reviewing your application.</p>
    <?php endif; ?>
<?php require __DIR__ . '/../../includes/layouts/portal_footer.php'; ?>
