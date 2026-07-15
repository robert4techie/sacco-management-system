<?php

declare(strict_types=1);

/**
 * src/loans/apply.php (GET /loans/apply)
 *
 * Loan application form — the maker step. Submitting creates a loan in 'pending'
 * status; a manager must approve, and only then can it be disbursed.
 *
 * The form shows the officer, live: who the member is, whether they're active,
 * what they hold in savings, what they still owe on existing loans, and whether
 * they're in arrears — plus a full repayment preview (monthly instalment, total
 * interest, total repayable) computed with the same arithmetic the server uses
 * to build the real schedule.
 *
 * All of that is INDICATIVE. The authoritative schedule is generated server-side
 * at disbursement (LoanService), against the rate copied onto the loan at
 * application time, so the member is held to the rate they applied under even if
 * the product's rate changes while the loan is in the queue.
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
require_permission('loans.create');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$products = Database::scoped(
    "SELECT id, name, interest_rate_bps, interest_method, max_amount_minor, max_term_months, requires_guarantors
     FROM loan_products WHERE status = 'active' AND {tenant_scope} ORDER BY name"
)->fetchAll();

// Hand the product terms to the preview as data attributes rather than a second
// round-trip: they're already public to anyone who can open this form.
$productJson = [];
foreach ($products as $p) {
    $productJson[(string) $p['id']] = [
        'name' => $p['name'],
        'rate_bps' => (int) $p['interest_rate_bps'],
        'method' => $p['interest_method'],
        'max_amount_minor' => (int) $p['max_amount_minor'],
        'max_term_months' => (int) $p['max_term_months'],
        'requires_guarantors' => (int) $p['requires_guarantors'] === 1,
    ];
}

$pageTitle = 'New loan application';
$activeNavItem = 'loans';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/loans.css">

<main class="app-content ln" id="main-content">

    <a href="/loans/list" class="ln-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to loan book
    </a>

    <div class="ln-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                New loan application
            </h1>
            <p>Captured now, approved by a manager, disbursed after that.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="ln-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <?php if ($products === []): ?>
        <div class="ln-card">
            <div class="ln-empty">
                <p>No active loan products</p>
                <span>Configure a loan product before capturing applications.</span>
            </div>
        </div>
    <?php else: ?>
        <div class="ln-grid">

            <div class="ln-card">
                <div class="ln-card-head">
                    <div class="ttl">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                        <h2>Application</h2>
                    </div>
                </div>

                <div class="ln-body">
                    <form method="POST" action="/loans/apply" data-guard-resubmit novalidate
                          id="loan-form"
                          data-lookup-url="/api/loan_member_lookup"
                          data-products='<?= e(json_encode($productJson, JSON_HEX_APOS | JSON_HEX_QUOT)) ?>'
                          data-currency="<?= e($currency) ?>"
                          data-decimals="<?= e((string) $decimals) ?>">

                        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('loans.apply')) ?>">
                        <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">

                        <div class="hfld <?= validation_error('member_no') !== '' ? 'invalid' : '' ?>" data-field="member_no">
                            <label for="member_no">Member number</label>
                            <input type="text" id="member_no" name="member_no" value="<?= old('member_no') ?>"
                                   placeholder="e.g. KPAS-000001" autocomplete="off" required>
                            <div class="err"><?= validation_error('member_no') !== '' ? validation_error('member_no') : 'Enter a member number.' ?></div>
                        </div>

                        <!-- Filled live by loan-apply.js; the server re-checks all of it. -->
                        <div class="lk hidden" id="lk-member"></div>

                        <div class="hfld">
                            <label for="product_id">Loan product</label>
                            <select id="product_id" name="product_id" required>
                                <?php foreach ($products as $p): ?>
                                    <option value="<?= e((string) $p['id']) ?>" <?= old('product_id') === (string) $p['id'] ? 'selected' : '' ?>>
                                        <?= e($p['name']) ?>
                                        — <?= e(number_format((int) $p['interest_rate_bps'] / 100, 2)) ?>%
                                        <?= e(str_replace('_', ' ', (string) $p['interest_method'])) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="hint" id="product-hint"></div>
                        </div>

                        <div class="ln-grid-2">
                            <div class="hfld <?= validation_error('amount') !== '' ? 'invalid' : '' ?>" data-field="amount">
                                <label for="amount">Amount (<?= e($currency) ?>)</label>
                                <input class="big" type="text" id="amount" name="amount" inputmode="decimal"
                                       value="<?= old('amount') ?>" placeholder="0" autocomplete="off" required>
                                <div class="err"><?= validation_error('amount') !== '' ? validation_error('amount') : 'Enter a valid amount.' ?></div>
                            </div>

                            <div class="hfld <?= validation_error('term_months') !== '' ? 'invalid' : '' ?>" data-field="term_months">
                                <label for="term_months">Term (months)</label>
                                <input class="big" type="text" id="term_months" name="term_months" inputmode="numeric"
                                       value="<?= old('term_months') ?>" placeholder="0" autocomplete="off" required>
                                <div class="err"><?= validation_error('term_months') !== '' ? validation_error('term_months') : 'Enter a whole number of months.' ?></div>
                            </div>
                        </div>

                        <div class="hfld">
                            <label for="purpose">Purpose (optional)</label>
                            <input type="text" id="purpose" name="purpose" maxlength="255" value="<?= old('purpose') ?>" autocomplete="off">
                        </div>

                        <button type="submit" class="hsubmit" id="loan-submit" data-loading-text="Submitting…">
                            Submit application
                        </button>
                    </form>
                </div>
            </div>

            <!-- Live repayment preview -->
            <div class="ln-card ln-preview">
                <div class="ln-card-head">
                    <div class="ttl">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/></svg>
                        <h2>Repayment preview</h2>
                    </div>
                </div>
                <div class="ln-body">
                    <div class="pv-row">
                        <span class="l">Interest method</span>
                        <span class="v" id="pv-method">—</span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Interest rate</span>
                        <span class="v" id="pv-rate">—</span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Principal</span>
                        <span class="v" id="pv-principal">—</span>
                    </div>
                    <div class="pv-row">
                        <span class="l">Total interest</span>
                        <span class="v" id="pv-interest">—</span>
                    </div>
                    <div class="pv-row">
                        <span class="l">First instalment</span>
                        <span class="v" id="pv-installment">—</span>
                    </div>

                    <div class="pv-total">
                        <span class="l">Total repayable</span>
                        <span class="v" id="pv-total">—</span>
                    </div>

                    <p class="pv-note">
                        Indicative. The binding schedule is generated when the loan is disbursed, using the rate
                        locked onto the loan today — so a later change to the product's rate can't move the goalposts
                        on an application already in the queue.
                    </p>
                </div>
            </div>
        </div>
    <?php endif; ?>
</main>

<script src="/js/loan-apply.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
