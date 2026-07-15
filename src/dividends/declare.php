<?php

declare(strict_types=1);

/**
 * src/dividends/declare.php (GET /dividends/declare)
 *
 * Declare a dividend.
 *
 * A dividend is an APPROPRIATION OF RETAINED EARNINGS — the SACCO's accumulated,
 * undistributed earnings. It is not an expense: it does not make the SACCO poorer at
 * a trading level, it hands members a share of what the SACCO already kept.
 *
 * Which means the only money it can come out of is what the YEAR-END CLOSE put into
 * retained earnings — and the close has already taken the mandatory 10% statutory
 * reserve out on the way. What is shown below as available is therefore what is
 * genuinely, legally distributable. There is no override: a SACCO cannot distribute
 * money it has not earned, because the shortfall would come out of members' savings.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\DividendService;
use App\Core\JournalService;
use App\Core\Money;
use App\Core\TenantContext;
use App\Core\Uuid;
use App\Core\YearEndService;

require_login();
require_permission('dividends.manage');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$available = DividendService::distributableSurplusMinor($tenant->id());
$reserveBalance = JournalService::accountBalanceByCode($tenant->id(), YearEndService::ACC_STATUTORY_RESERVE);

// Only a CLOSED year can be paid out of.
$closedYears = [];
foreach (YearEndService::years($tenant->id()) as $y) {
    if ($y['closed']) {
        $closedYears[] = $y['year'];
    }
}
rsort($closedYears);

$pageTitle = 'Declare dividend';
$activeNavItem = 'dividends';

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
            <h1>Declare a dividend</h1>
            <p>A share of what the SACCO has actually earned and kept. It goes for approval before any money moves.</p>
        </div>
    </div>

    <?php if (validation_error('general') !== ''): ?>
        <div class="dv-alert err"><?= validation_error('general') ?></div>
    <?php endif; ?>

    <div class="dv-avail">
        <div class="dv-availbox">
            <span class="n"><?= e($money($available)) ?></span>
            <span class="l">Available to distribute (retained earnings)</span>
        </div>
        <div class="dv-availbox locked">
            <span class="n"><?= e($money($reserveBalance)) ?></span>
            <span class="l">Statutory reserve — not distributable</span>
        </div>
    </div>

    <?php if ($closedYears === []): ?>
        <div class="dv-warn stop">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <span>
                <strong>No financial year has been closed yet, so no dividend can be declared.</strong>
                A dividend is paid out of <em>retained earnings</em>, and retained earnings only come into existence
                when a year is closed — that is the step that moves the surplus across and sets the statutory reserve
                aside. Until then there is nothing to pay out of, whatever the bank balance says.
                <br><br>
                <a href="/accounting/year_end" style="color:inherit;font-weight:700;text-decoration:underline;">Close a financial year first &rarr;</a>
            </span>
        </div>
    <?php else: ?>
        <div class="dv-warn">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <span>
                The <?= e($money($available)) ?> above is what is left in retained earnings <strong>after</strong> the
                mandatory statutory reserve was set aside at year-end. A declaration exceeding it will be
                <strong>refused</strong> — there is no override, because a SACCO cannot distribute money it has not
                earned. The shortfall would come out of members' savings.
            </span>
        </div>

        <form method="POST" action="/dividends/declare" data-guard-resubmit novalidate>
            <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('dividends.declare')) ?>">
            <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">

            <div class="dv-card">
                <div class="dv-body">
                    <div class="hfld">
                        <label for="financial_year">Financial year</label>
                        <select id="financial_year" name="financial_year" required>
                            <?php foreach ($closedYears as $y): ?>
                                <option value="<?= e((string) $y) ?>" <?= old('financial_year') === (string) $y ? 'selected' : '' ?>>
                                    <?= e((string) $y) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="hint">Only closed years appear. A dividend for an open year would be paid out of a surplus nobody has finalised — and one the SACCO could still lose before December.</div>
                    </div>

                    <div class="dv-grid-2">
                        <div class="hfld">
                            <label for="share_rate">Dividend rate on shares (%)</label>
                            <input type="text" id="share_rate" name="share_rate" inputmode="decimal"
                                   value="<?= old('share_rate') ?>" placeholder="e.g. 12" autocomplete="off">
                            <div class="hint">Paid on each member's share capital — their stake in the SACCO.</div>
                        </div>
                        <div class="hfld">
                            <label for="savings_rate">Interest rate on savings (%)</label>
                            <input type="text" id="savings_rate" name="savings_rate" inputmode="decimal"
                                   value="<?= old('savings_rate') ?>" placeholder="e.g. 7" autocomplete="off">
                            <div class="hint">Paid on each member's savings balance. Either rate may be zero, but not both.</div>
                        </div>
                    </div>

                    <div class="hfld">
                        <label for="destination">How members receive it</label>
                        <select id="destination" name="destination" required>
                            <option value="savings" <?= old('destination') === 'savings' ? 'selected' : '' ?>>Credit to their savings</option>
                            <option value="shares" <?= old('destination') === 'shares' ? 'selected' : '' ?>>Capitalise into shares (remainder to savings)</option>
                        </select>
                        <div class="hint">Capitalising keeps the money inside the SACCO as members' equity, which strengthens its capital base rather than draining cash.</div>
                    </div>
                </div>

                <div class="dv-body" style="border-top:1px solid var(--h-line);background:#f8fafb;">
                    <p class="dv-post" style="margin:0;">
                        <strong>On approval this posts:</strong>
                        <code>Dr Retained Earnings</code><code>Cr Dividends Payable</code>
                        — recognising what the SACCO now owes its members. It is an appropriation of accumulated
                        earnings, <em>not</em> an expense: it does not reduce the year's surplus, it distributes what
                        was left of it.
                    </p>
                </div>
            </div>

            <button type="submit" class="hsubmit" style="max-width:240px;" data-loading-text="Declaring…">
                Declare dividend
            </button>
        </form>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
