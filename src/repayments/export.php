<?php

declare(strict_types=1);

/**
 * src/repayments/export.php (GET /repayments/export?format=csv|pdf&q=&from=&to=&source=)
 *
 * Exports the consolidated repayments stream, honouring the same filters as the
 * hub. Not paginated — the export is the whole filtered set, not the 25 rows that
 * happened to be on screen.
 *
 * WHY THIS IS A GET, and not the POST it replaced:
 * the old export was a POST behind a one-time CSRF token. A file download never
 * reloads the page, so the token rendered on screen was already spent — the
 * button worked exactly once, and every click after that failed (silently, since
 * the hub never rendered the error flash it set). An export reads data and
 * changes nothing; it is not a state-changing request and needs no CSRF token.
 * It is still gated on repayments.view and tenant-scoped, which is what actually
 * protects it.
 *
 * Cash and savings are split out, because a repayments total that mixes physical
 * cash with internal savings transfers cannot be reconciled against a till.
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
require_permission('repayments.view');

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$format = strtolower((string) ($_GET['format'] ?? 'csv'));
if (!in_array($format, ['csv', 'pdf'], true)) {
    http_response_code(400);
    exit('Unsupported export format.');
}

$validDate = static function (mixed $v): ?string {
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return null;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $v));
    return checkdate($m, $d, $y) ? $v : null;
};

$from = $validDate($_GET['from'] ?? null);
$to = $validDate($_GET['to'] ?? null);
if ($from !== null && $to !== null && $from > $to) {
    [$from, $to] = [$to, $from];
}

$source = $_GET['source'] ?? '';
$source = in_array($source, ['cash', 'savings'], true) ? $source : null;
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$conditions = ['lr.{tenant_scope}'];
$params = [];

if ($from !== null) {
    $conditions[] = 'lr.paid_at >= :from';
    $params['from'] = $from . ' 00:00:00';
}
if ($to !== null) {
    $conditions[] = 'lr.paid_at <= :to';
    $params['to'] = $to . ' 23:59:59';
}
if ($source !== null) {
    $conditions[] = 'lr.source = :source';
    $params['source'] = $source;
}
if ($search !== '') {
    $conditions[] = '(l.loan_no LIKE :q_ln OR m.member_no LIKE :q_no OR m.first_name LIKE :q_fn'
        . ' OR m.last_name LIKE :q_lastn OR lr.reference LIKE :q_ref)';
    $like = '%' . $search . '%';
    $params['q_ln'] = $like;
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_lastn'] = $like;
    $params['q_ref'] = $like;
}
$where = implode(' AND ', $conditions);

$rows = Database::scoped(
    "SELECT lr.paid_at, lr.amount_paid_minor, lr.principal_component_minor,
            lr.interest_component_minor, lr.penalty_component_minor,
            lr.source, lr.reference,
            l.loan_no,
            m.member_no, CONCAT(m.first_name, ' ', m.last_name) AS member_name,
            u.full_name AS received_by_name
     FROM loan_repayments lr
     JOIN loans l ON l.id = lr.loan_id
     JOIN members m ON m.id = l.member_id
     LEFT JOIN users u ON u.id = lr.received_by
     WHERE {$where}
     ORDER BY lr.paid_at DESC, lr.id DESC",
    $params
)->fetchAll();

$total = 0;
$principal = 0;
$interest = 0;
$penalty = 0;
$cash = 0;
$savings = 0;
foreach ($rows as $r) {
    $total += (int) $r['amount_paid_minor'];
    $principal += (int) $r['principal_component_minor'];
    $interest += (int) $r['interest_component_minor'];
    $penalty += (int) $r['penalty_component_minor'];
    if ($r['source'] === 'cash') {
        $cash += (int) $r['amount_paid_minor'];
    } else {
        $savings += (int) $r['amount_paid_minor'];
    }
}

$scopeParts = [];
if ($from !== null || $to !== null) {
    $scopeParts[] = ($from ?? 'start') . ' to ' . ($to ?? 'today');
}
if ($source !== null) {
    $scopeParts[] = ucfirst($source) . ' only';
}
if ($search !== '') {
    $scopeParts[] = 'matching "' . $search . '"';
}
$scope = $scopeParts === [] ? 'All repayments' : implode(' · ', $scopeParts);

$stamp = date('Ymd-His');

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="repayments-' . $tenant->slug() . '-' . $stamp . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');

    $out = fopen('php://output', 'wb');
    // BOM, or Excel mangles any non-ASCII character in a member's name.
    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, ['Date', 'Member No', 'Member', 'Loan No',
        'Amount (' . $currency . ')', 'Principal', 'Interest', 'Penalty',
        'Source', 'Reference', 'Received by']);

    foreach ($rows as $r) {
        fputcsv($out, [
            date('Y-m-d H:i', strtotime((string) $r['paid_at'])),
            $r['member_no'],
            $r['member_name'],
            $r['loan_no'],
            $money((int) $r['amount_paid_minor']),
            $money((int) $r['principal_component_minor']),
            $money((int) $r['interest_component_minor']),
            $money((int) $r['penalty_component_minor']),
            ucfirst((string) $r['source']),
            $r['reference'] ?? '',
            $r['received_by_name'] ?? '',
        ]);
    }

    fputcsv($out, []);
    fputcsv($out, ['', '', 'TOTAL', count($rows) . ' payments',
        $money($total), $money($principal), $money($interest), $money($penalty), '', '', '']);
    fputcsv($out, ['', '', 'CASH (balance to till)', '', $money($cash), '', '', '', '', '', '']);
    fputcsv($out, ['', '', 'FROM SAVINGS (internal)', '', $money($savings), '', '', '', '', '', '']);
    fclose($out);
    exit;
}

// ── PDF ────────────────────────────────────────────────────────────────
$pdf = new PdfDocument($tenant->name(), 'Repayments', $tenant->name() . ' — repayments');
$pdf->AddPage('L');

$pdf->keyValue('Filter', $scope);
$pdf->keyValue('Payments', (string) count($rows));
$pdf->keyValue('Total collected', $money($total));
$pdf->keyValue('Cash (balance to till)', $money($cash));
$pdf->keyValue('From savings (internal)', $money($savings));
$pdf->keyValue('Principal / Interest', $money($principal) . ' / ' . $money($interest));

$pdf->sectionTitle('Repayments');

if ($rows === []) {
    $pdf->SetFont('Helvetica', 'I', 10);
    $pdf->Cell(0, 8, 'No repayments match this filter.', 0, 1, 'L');
} else {
    $pdf->tableHeader([
        ['Date', 26, 'L'], ['Member', 50, 'L'], ['Loan No', 32, 'L'],
        ['Amount', 34, 'R'], ['Principal', 32, 'R'], ['Interest', 30, 'R'],
        ['Source', 22, 'L'], ['Received by', 34, 'L'],
    ]);

    foreach ($rows as $r) {
        $pdf->tableRow([
            [date('d/m/y', strtotime((string) $r['paid_at'])), 26, 'L'],
            [(string) $r['member_name'], 50, 'L'],
            [(string) $r['loan_no'], 32, 'L'],
            [$money((int) $r['amount_paid_minor']), 34, 'R'],
            [$money((int) $r['principal_component_minor']), 32, 'R'],
            [$money((int) $r['interest_component_minor']), 30, 'R'],
            [ucfirst((string) $r['source']), 22, 'L'],
            [(string) ($r['received_by_name'] ?? '-'), 34, 'L'],
        ]);
    }

    $pdf->tableRow([
        ['', 26, 'L'], ['', 50, 'L'], ['TOTAL', 32, 'R'],
        [$money($total), 34, 'R'], [$money($principal), 32, 'R'], [$money($interest), 30, 'R'],
        ['', 22, 'L'], ['', 34, 'L'],
    ], true);
}

$pdf->streamDownload('repayments-' . $tenant->slug() . '-' . $stamp . '.pdf');
exit;
