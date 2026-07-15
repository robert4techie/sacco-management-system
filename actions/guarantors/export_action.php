<?php

declare(strict_types=1);

/**
 * POST /guarantors/export — export the guarantor exposure summary as CSV: one
 * row per member currently guaranteeing active loans, with their count and
 * total exposure. Gated on guarantors.view.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\TenantContext;

require_login();
require_permission('guarantors.view');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'guarantors.export');
} catch (\RuntimeException $e) {
    flash_set('guarantors_error', $e->getMessage());
    redirect_to('/guarantors/list');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');
$fmt = fn (int $m) => Money::fromMinorUnits($m, $currency, $decimals)->format();

$rows = Database::scoped(
    "SELECT m.member_no, CONCAT(m.first_name,' ',m.last_name) AS member_name,
            COUNT(*) AS loans_guaranteed, SUM(lg.guaranteed_amount_minor) AS total_exposure_minor
     FROM loan_guarantors lg
     JOIN loans l ON l.id = lg.loan_id
     JOIN members m ON m.id = lg.guarantor_member_id
     WHERE lg.status = 'active' AND l.status IN ('disbursed','active') AND lg.{tenant_scope}
     GROUP BY m.member_no, member_name
     ORDER BY total_exposure_minor DESC"
)->fetchAll();

$filename = 'guarantor-exposure-' . date('Y-m-d') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, no-store');

$out = fopen('php://output', 'w');
fputcsv($out, ['Member No', 'Guarantor', 'Loans Guaranteed', 'Total Exposure (' . $currency . ')']);
foreach ($rows as $r) {
    fputcsv($out, [$r['member_no'], $r['member_name'], $r['loans_guaranteed'], $fmt((int) $r['total_exposure_minor'])]);
}
fclose($out);
exit;
