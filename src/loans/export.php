<?php

declare(strict_types=1);

/**
 * src/loans/export.php (GET /loans/export?format=csv|pdf&q=&status=)
 *
 * Exports the loan book, honouring whatever search/status filter is applied on
 * the list. Not paginated — the export is the whole filtered book, not the 20
 * rows that happened to be on screen.
 *
 * Includes an arrears column, because a loan book export that doesn't tell you
 * which loans are late isn't much of a loan book.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\PdfDocument;
use App\Core\TenantContext;

require_login();
require_permission('loans.view');

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$format = strtolower((string) ($_GET['format'] ?? 'csv'));
if (!in_array($format, ['csv', 'pdf'], true)) {
    http_response_code(400);
    exit('Unsupported export format.');
}

$validStatuses = ['pending', 'approved', 'rejected', 'disbursed', 'active', 'closed', 'defaulted', 'restructured'];
$statusFilter = $_GET['status'] ?? '';
$statusFilter = in_array($statusFilter, $validStatuses, true) ? $statusFilter : null;
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$conditions = ['l.{tenant_scope}'];
$params = [];

if ($statusFilter !== null) {
    $conditions[] = 'l.status = :status';
    $params['status'] = $statusFilter;
}
if ($search !== '') {
    $conditions[] = '(l.loan_no LIKE :q_ln OR m.member_no LIKE :q_no OR m.first_name LIKE :q_fn OR m.last_name LIKE :q_lastn)';
    $like = '%' . $search . '%';
    $params['q_ln'] = $like;
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_lastn'] = $like;
}
$where = implode(' AND ', $conditions);

$rows = Database::scoped(
    "SELECT l.loan_no, l.principal_minor, l.outstanding_minor, l.term_months, l.status, l.applied_at,
            l.interest_rate_bps,
            m.member_no, CONCAT(m.first_name, ' ', m.last_name) AS member_name,
            lp.name AS product_name,
            (SELECT COUNT(*) FROM loan_schedules ls
              WHERE ls.loan_id = l.id AND ls.status <> 'paid' AND ls.due_date < CURDATE()) AS overdue_count
     FROM loans l
     JOIN members m ON m.id = l.member_id
     JOIN loan_products lp ON lp.id = l.product_id
     WHERE {$where}
     ORDER BY l.applied_at DESC",
    $params
)->fetchAll();

$liveStatuses = ['disbursed', 'active', 'defaulted'];
$totalPrincipal = 0;
$totalOutstanding = 0;
$arrearsCount = 0;
foreach ($rows as $r) {
    $totalPrincipal += (int) $r['principal_minor'];
    if (in_array($r['status'], $liveStatuses, true)) {
        $totalOutstanding += (int) $r['outstanding_minor'];
        if ((int) $r['overdue_count'] > 0) {
            $arrearsCount++;
        }
    }
}

$scope = $statusFilter !== null ? 'Status: ' . ucfirst($statusFilter) : 'All loans';
if ($search !== '') {
    $scope .= ' · matching "' . $search . '"';
}

$stamp = date('Ymd-His');

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="loan-book-' . $tenant->slug() . '-' . $stamp . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');

    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, ['Loan No', 'Member No', 'Member', 'Product', 'Applied',
        'Principal (' . $currency . ')', 'Outstanding (' . $currency . ')',
        'Rate %', 'Term (months)', 'Status', 'Overdue Installments']);

    foreach ($rows as $r) {
        $isLive = in_array($r['status'], $liveStatuses, true);
        fputcsv($out, [
            $r['loan_no'],
            $r['member_no'],
            $r['member_name'],
            $r['product_name'],
            date('Y-m-d', strtotime((string) $r['applied_at'])),
            $money((int) $r['principal_minor']),
            $isLive ? $money((int) $r['outstanding_minor']) : '',
            number_format((int) $r['interest_rate_bps'] / 100, 2),
            (int) $r['term_months'],
            ucfirst((string) $r['status']),
            $isLive ? (int) $r['overdue_count'] : '',
        ]);
    }

    fputcsv($out, []);
    fputcsv($out, ['', '', 'TOTAL', '', '', $money($totalPrincipal), $money($totalOutstanding), '', '', '', $arrearsCount . ' loans in arrears']);
    fclose($out);
    exit;
}

// ── PDF ────────────────────────────────────────────────────────────────
$pdf = new PdfDocument($tenant->name(), 'Loan Book', $tenant->name() . ' — loan book');
$pdf->AddPage('L');

$pdf->keyValue('Filter', $scope);
$pdf->keyValue('Loans', (string) count($rows));
$pdf->keyValue('Total principal', $money($totalPrincipal));
$pdf->keyValue('Outstanding (live loans)', $money($totalOutstanding));
$pdf->keyValue('Loans in arrears', (string) $arrearsCount);

$pdf->sectionTitle('Loans');

if ($rows === []) {
    $pdf->SetFont('Helvetica', 'I', 10);
    $pdf->Cell(0, 8, 'No loans match this filter.', 0, 1, 'L');
} else {
    $pdf->tableHeader([
        ['Loan No', 30, 'L'], ['Member', 54, 'L'], ['Product', 40, 'L'],
        ['Principal', 38, 'R'], ['Outstanding', 38, 'R'], ['Status', 26, 'L'], ['Late', 14, 'R'],
    ]);

    foreach ($rows as $r) {
        $isLive = in_array($r['status'], $liveStatuses, true);
        $pdf->tableRow([
            [(string) $r['loan_no'], 30, 'L'],
            [(string) $r['member_name'], 54, 'L'],
            [(string) $r['product_name'], 40, 'L'],
            [$money((int) $r['principal_minor']), 38, 'R'],
            [$isLive ? $money((int) $r['outstanding_minor']) : '-', 38, 'R'],
            [ucfirst((string) $r['status']), 26, 'L'],
            [$isLive && (int) $r['overdue_count'] > 0 ? (string) (int) $r['overdue_count'] : '-', 14, 'R'],
        ]);
    }

    $pdf->tableRow([
        ['', 30, 'L'], ['', 54, 'L'], ['TOTAL', 40, 'R'],
        [$money($totalPrincipal), 38, 'R'], [$money($totalOutstanding), 38, 'R'], ['', 26, 'L'], ['', 14, 'R'],
    ], true);
}

$pdf->streamDownload('loan-book-' . $tenant->slug() . '-' . $stamp . '.pdf');
exit;
