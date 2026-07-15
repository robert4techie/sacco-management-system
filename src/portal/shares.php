<?php

declare(strict_types=1);

/**
 * src/portal/shares.php (GET /portal/shares)
 *
 * The member's shareholding by product, with per-product and total value.
 * Scoped to this member — read-only.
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

$holdings = Database::scoped(
    "SELECT sp.name, sp.share_value_minor, ms.shares_held
     FROM member_shares ms JOIN share_products sp ON sp.id = ms.product_id
     WHERE ms.member_id = :mid AND ms.{tenant_scope} AND ms.shares_held > 0
     ORDER BY sp.name",
    ['mid' => $memberId]
)->fetchAll();

$totalValue = 0;
foreach ($holdings as $h) {
    $totalValue += (int) $h['shares_held'] * (int) $h['share_value_minor'];
}

$pageTitle = 'Shares';
$activePortalNav = 'shares';

require __DIR__ . '/../../includes/layouts/portal_header.php';
?>
    <h1 class="page-title">Shares</h1>
    <p class="page-sub">Your shareholding in <?= e($tenant->name()) ?>.</p>

    <?php if ($holdings === []): ?>
        <div class="card"><p style="color: var(--muted); margin: 0;">You don't hold any shares yet.</p></div>
    <?php else: ?>
        <div class="card" style="margin-bottom: 20px;">
            <div style="font-size: 13px; color: var(--muted); margin-bottom: 4px;">Total share value</div>
            <div style="font-size: 26px; font-weight: 700;" class="num"><?= e($money($totalValue)) ?></div>
        </div>
        <div class="card">
            <table class="data">
                <thead><tr><th>Share product</th><th class="num">Shares held</th><th class="num">Unit value</th><th class="num">Value</th></tr></thead>
                <tbody>
                    <?php foreach ($holdings as $h): ?>
                        <tr>
                            <td style="font-weight: 600;"><?= e($h['name']) ?></td>
                            <td class="num"><?= e(number_format((int) $h['shares_held'])) ?></td>
                            <td class="num"><?= e($money((int) $h['share_value_minor'])) ?></td>
                            <td class="num" style="font-weight: 600;"><?= e($money((int) $h['shares_held'] * (int) $h['share_value_minor'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
<?php require __DIR__ . '/../../includes/layouts/portal_footer.php'; ?>
