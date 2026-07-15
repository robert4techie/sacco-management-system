<?php

declare(strict_types=1);

/**
 * src/guarantors/export.php (GET /guarantors/export?format=csv|pdf&q=&risk=)
 *
 * Exports the guarantor exposure summary, honouring whatever filters the list
 * page is currently showing — "export" should mean "what I'm looking at".
 *
 * Uses status = 'accepted' (the value add_guarantor_action.php actually writes);
 * the old export filtered on a non-existent 'active' status and so always
 * produced an empty file.
 *
 * The savings/coverage columns are only included when the caller holds
 * savings.view — an export must not become a side channel for figures the user
 * cannot see in the UI.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\PdfDocument;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();
require_permission('guarantors.view');

const GUARANTOR_CONCENTRATION_THRESHOLD = 3;

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$canSeeSavings = RoleChecker::hasPermission((int) SessionManager::roleId(), 'savings.view');

$format = strtolower((string) ($_GET['format'] ?? 'csv'));
if (!in_array($format, ['csv', 'pdf'], true)) {
    http_response_code(400);
    exit('Unsupported export format.');
}

$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$validRisk = ['under_covered', 'concentrated'];
$riskFilter = $_GET['risk'] ?? '';
$riskFilter = in_array($riskFilter, $validRisk, true) ? $riskFilter : null;

$conditions = ["lg.status = 'accepted'", "l.status IN ('disbursed','active')", 'lg.{tenant_scope}'];
$params = [];
if ($search !== '') {
    $conditions[] = '(m.member_no LIKE :q_no OR m.first_name LIKE :q_fn OR m.last_name LIKE :q_ln)';
    $like = '%' . $search . '%';
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_ln'] = $like;
}
$where = implode(' AND ', $conditions);

$savingsExpr = "COALESCE((SELECT SUM(sa.balance_minor) FROM savings_accounts sa
                          WHERE sa.member_id = m.id AND sa.tenant_id = lg.tenant_id), 0)";

$having = '';
if ($riskFilter === 'under_covered') {
    $having = 'HAVING total_exposure_minor > savings_minor';
} elseif ($riskFilter === 'concentrated') {
    $having = 'HAVING loans_guaranteed >= ' . GUARANTOR_CONCENTRATION_THRESHOLD;
}

$rows = Database::scoped(
    "SELECT m.member_no,
            CONCAT(m.first_name, ' ', m.last_name) AS member_name,
            COUNT(*) AS loans_guaranteed,
            SUM(lg.guaranteed_amount_minor) AS total_exposure_minor,
            {$savingsExpr} AS savings_minor
     FROM loan_guarantors lg
     JOIN loans l ON l.id = lg.loan_id
     JOIN members m ON m.id = lg.guarantor_member_id
     WHERE {$where}
     GROUP BY m.id, m.member_no, member_name
     {$having}
     ORDER BY total_exposure_minor DESC",
    $params
)->fetchAll();

$scope = $riskFilter === 'under_covered'
    ? 'Under-covered guarantors'
    : ($riskFilter === 'concentrated'
        ? 'Guaranteeing ' . GUARANTOR_CONCENTRATION_THRESHOLD . '+ loans'
        : 'All guarantors with live exposure');
if ($search !== '') {
    $scope .= ' · matching "' . $search . '"';
}

$stamp = date('Ymd-His');

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="guarantor-exposure-' . $tenant->slug() . '-' . $stamp . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');

    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8 names correctly

    $header = ['Member No', 'Guarantor', 'Loans Guaranteed', 'Exposure (' . $currency . ')'];
    if ($canSeeSavings) {
        $header[] = 'Own Savings (' . $currency . ')';
        $header[] = 'Cover %';
        $header[] = 'Risk';
    }
    fputcsv($out, $header);

    foreach ($rows as $r) {
        $exposure = (int) $r['total_exposure_minor'];
        $savings = (int) $r['savings_minor'];
        $count = (int) $r['loans_guaranteed'];

        $line = [$r['member_no'], $r['member_name'], $count, $money($exposure)];

        if ($canSeeSavings) {
            $pct = $savings > 0 ? (string) ((int) round($exposure / $savings * 100)) . '%' : 'No savings';
            $flags = [];
            if ($exposure > $savings) {
                $flags[] = 'Under-covered';
            }
            if ($count >= GUARANTOR_CONCENTRATION_THRESHOLD) {
                $flags[] = 'Concentrated';
            }
            $line[] = $money($savings);
            $line[] = $pct;
            $line[] = $flags === [] ? 'OK' : implode(' + ', $flags);
        }
        fputcsv($out, $line);
    }
    fclose($out);
    exit;
}

// ── PDF ────────────────────────────────────────────────────────────────
$pdf = new PdfDocument($tenant->name(), 'Guarantor Exposure', $tenant->name() . ' — guarantor exposure');
$pdf->AddPage('L');

$pdf->keyValue('Filter', $scope);
$pdf->keyValue('Guarantors', (string) count($rows));

$totalExposure = 0;
foreach ($rows as $r) {
    $totalExposure += (int) $r['total_exposure_minor'];
}
$pdf->keyValue('Total live exposure', $money($totalExposure));

$pdf->sectionTitle('Exposure by guarantor');

if ($rows === []) {
    $pdf->SetFont('Helvetica', 'I', 10);
    $pdf->Cell(0, 8, 'No guarantor exposure matches this filter.', 0, 1, 'L');
} else {
    if ($canSeeSavings) {
        $pdf->tableHeader([
            ['Member No', 34, 'L'], ['Guarantor', 58, 'L'], ['Loans', 18, 'C'],
            ['Exposure', 42, 'R'], ['Own savings', 42, 'R'], ['Cover', 24, 'R'], ['Risk', 40, 'L'],
        ]);
    } else {
        $pdf->tableHeader([
            ['Member No', 44, 'L'], ['Guarantor', 92, 'L'], ['Loans', 26, 'C'], ['Exposure', 56, 'R'],
        ]);
    }

    foreach ($rows as $r) {
        $exposure = (int) $r['total_exposure_minor'];
        $savings = (int) $r['savings_minor'];
        $count = (int) $r['loans_guaranteed'];

        if ($canSeeSavings) {
            $pct = $savings > 0 ? (string) ((int) round($exposure / $savings * 100)) . '%' : 'n/a';
            $flags = [];
            if ($exposure > $savings) {
                $flags[] = 'Under-covered';
            }
            if ($count >= GUARANTOR_CONCENTRATION_THRESHOLD) {
                $flags[] = 'Concentrated';
            }
            $pdf->tableRow([
                [(string) $r['member_no'], 34, 'L'],
                [(string) $r['member_name'], 58, 'L'],
                [(string) $count, 18, 'C'],
                [$money($exposure), 42, 'R'],
                [$money($savings), 42, 'R'],
                [$pct, 24, 'R'],
                [$flags === [] ? 'OK' : implode(', ', $flags), 40, 'L'],
            ]);
        } else {
            $pdf->tableRow([
                [(string) $r['member_no'], 44, 'L'],
                [(string) $r['member_name'], 92, 'L'],
                [(string) $count, 26, 'C'],
                [$money($exposure), 56, 'R'],
            ]);
        }
    }
}

$pdf->streamDownload('guarantor-exposure-' . $tenant->slug() . '-' . $stamp . '.pdf');
exit;
