<?php

declare(strict_types=1);

/**
 * includes/pdf/loan_schedule.php
 *
 * Builds a loan repayment-schedule PDF: loan summary plus the installment
 * table (due date, principal, interest, penalty, status). Included by thin
 * entry points that set $scheduleLoanId (int). Callers are responsible for
 * authorising access to that loan before including this file.
 */

use App\Core\Database;
use App\Core\Money;
use App\Core\PdfDocument;
use App\Core\TenantContext;

if (!isset($scheduleLoanId) || !is_int($scheduleLoanId)) {
    http_response_code(400);
    exit('Schedule context missing.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');
$fmt = fn (int $m) => Money::fromMinorUnits($m, $currency, $decimals)->format();

$loan = Database::scoped(
    "SELECT l.id, l.loan_no, l.principal_minor, l.outstanding_minor, l.term_months,
            l.interest_rate_bps, l.status, l.disbursed_at,
            CONCAT(m.first_name,' ',m.last_name) AS member_name, m.member_no
     FROM loans l JOIN members m ON m.id = l.member_id
     WHERE l.id = :id AND l.{tenant_scope}",
    ['id' => $scheduleLoanId]
)->fetch();
if ($loan === false) {
    http_response_code(404);
    exit('Loan not found.');
}

$schedule = Database::scoped(
    "SELECT installment_no, due_date, principal_due_minor, interest_due_minor, penalty_due_minor, status
     FROM loan_schedules WHERE loan_id = :id AND {tenant_scope} ORDER BY installment_no",
    ['id' => $scheduleLoanId]
)->fetchAll();

$pdf = new PdfDocument($tenant->name(), 'Loan Repayment Schedule', $tenant->name() . ' — loan schedule');
$pdf->AddPage();

$pdf->keyValue('Loan No', $loan['loan_no']);
$pdf->keyValue('Member', $loan['member_name'] . ' (' . $loan['member_no'] . ')');
$pdf->keyValue('Principal', $fmt((int) $loan['principal_minor']) . ' ' . $currency);
$pdf->keyValue('Outstanding', $fmt((int) $loan['outstanding_minor']) . ' ' . $currency);
$pdf->keyValue('Term', $loan['term_months'] . ' months at ' . number_format((int) $loan['interest_rate_bps'] / 100, 2) . '%');
$pdf->keyValue('Status', ucfirst((string) $loan['status']));

$pdf->sectionTitle('Repayment schedule');
if ($schedule === []) {
    $pdf->SetFont('Helvetica', 'I', 10);
    $pdf->Cell(0, 8, 'No schedule generated yet (loan not disbursed).', 0, 1, 'L');
} else {
    $pdf->tableHeader([
        ['#', 12, 'L'], ['Due date', 34, 'L'], ['Principal', 38, 'R'],
        ['Interest', 38, 'R'], ['Penalty', 34, 'R'], ['Status', 34, 'L'],
    ]);
    $totP = $totI = $totPen = 0;
    foreach ($schedule as $s) {
        $totP += (int) $s['principal_due_minor'];
        $totI += (int) $s['interest_due_minor'];
        $totPen += (int) $s['penalty_due_minor'];
        $pdf->tableRow([
            [(string) $s['installment_no'], 12, 'L'],
            [(string) $s['due_date'], 34, 'L'],
            [$fmt((int) $s['principal_due_minor']), 38, 'R'],
            [$fmt((int) $s['interest_due_minor']), 38, 'R'],
            [$fmt((int) $s['penalty_due_minor']), 34, 'R'],
            [ucfirst(str_replace('_', ' ', (string) $s['status'])), 34, 'L'],
        ]);
    }
    $pdf->tableRow([
        ['', 12, 'L'], ['Totals', 34, 'L'],
        [$fmt($totP), 38, 'R'], [$fmt($totI), 38, 'R'], [$fmt($totPen), 34, 'R'], ['', 34, 'L'],
    ], true);
}

$filename = 'loan-schedule-' . $loan['loan_no'] . '.pdf';
$pdf->streamDownload($filename);
exit;
