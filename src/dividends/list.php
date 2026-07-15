<?php

declare(strict_types=1);

/**
 * src/dividends/list.php (GET /dividends/list)
 *
 * Every dividend declaration, and how much of the SACCO's accumulated earnings is
 * still available to distribute.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Database;
use App\Core\DividendService;
use App\Core\JournalService;
use App\Core\Money;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\YearEndService;

require_login();
require_permission('dividends.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$runs = Database::scoped(
    "SELECT dr.uuid, dr.financial_year, dr.share_rate_bps, dr.savings_rate_bps, dr.destination,
            dr.total_amount_minor, dr.status, dr.created_at, u.full_name AS created_by_name
     FROM dividend_runs dr
     LEFT JOIN users u ON u.id = dr.created_by
     WHERE dr.{tenant_scope}
     ORDER BY dr.financial_year DESC, dr.id DESC"
)->fetchAll();

$canDeclare = RoleChecker::hasPermission((int) SessionManager::roleId(), 'dividends.manage');
$available = DividendService::distributableSurplusMinor($tenant->id());
$reserve = JournalService::accountBalanceByCode($tenant->id(), YearEndService::ACC_STATUTORY_RESERVE);

$pageTitle = 'Dividends';
$activeNavItem = 'dividends';
$successMessage = flash_get('dividends_success');
$errorMessage = flash_get('dividends_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/dividends.css">

<main class="app-content dv" id="main-content">

    <div class="dv-head">
        <div>
            <h1>Dividends</h1>
            <p>A share of what the SACCO has earned and kept, returned to its members.</p>
        </div>
        <div class="dv-pills">
            <div class="dv-pill"><span class="n"><?= e($money($available)) ?></span><span class="l">Available to distribute</span></div>
            <?php if ($canDeclare): ?>
                <a class="dv-cta" href="/dividends/declare">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Declare dividend
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="dv-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="dv-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="dv-avail">
        <div class="dv-availbox">
            <span class="n"><?= e($money($available)) ?></span>
            <span class="l">Retained earnings — distributable</span>
        </div>
        <div class="dv-availbox locked">
            <span class="n"><?= e($money($reserve)) ?></span>
            <span class="l">Statutory reserve — never distributable</span>
        </div>
    </div>

    <div class="dv-card">
        <?php if ($runs === []): ?>
            <div class="dv-empty">
                <p>No dividends declared</p>
                <span>A dividend can only be declared once a financial year has been closed.</span>
            </div>
        <?php else: ?>
            <div class="dv-wrap">
                <table class="dv-table">
                    <thead>
                        <tr>
                            <th style="width:80px">Year</th>
                            <th style="width:150px">Rates</th>
                            <th>Paid as</th>
                            <th style="text-align:right;width:150px">Total</th>
                            <th style="width:130px">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($runs as $r): ?>
                            <tr>
                                <td><a class="dv-link" href="/dividends/view?uuid=<?= e((string) $r['uuid']) ?>"><?= e((string) $r['financial_year']) ?></a></td>
                                <td class="num dv-muted">
                                    <?= e(number_format((int) $r['share_rate_bps'] / 100, 1)) ?>% shares
                                    · <?= e(number_format((int) $r['savings_rate_bps'] / 100, 1)) ?>% savings
                                </td>
                                <td class="dv-muted"><?= $r['destination'] === 'shares' ? 'Capitalised into shares' : 'Credited to savings' ?></td>
                                <td class="num" style="font-weight:700;"><?= e($money((int) $r['total_amount_minor'])) ?></td>
                                <td><span class="dv-badge <?= e((string) $r['status']) ?>"><?= e((string) $r['status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <p class="dv-note">
        A dividend is an <strong>appropriation of retained earnings</strong>, not an expense — it hands members a share
        of what the SACCO already earned and kept. It can only ever be paid out of what the year-end close moved into
        retained earnings, and the close takes the mandatory statutory reserve out first. That reserve is the members'
        own buffer against future losses, and it is never distributable.
    </p>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
