<?php

declare(strict_types=1);

/**
 * src/loans/receipt_pdf.php (GET /loans/receipt_pdf?uuid={repayment_uuid})
 *
 * Generates a repayment receipt PDF for a single recorded repayment. Requires
 * repayments.view (or loans.view). The receipt shows what was paid, how it was
 * split (principal/interest/penalty), the loan it applied to, and who received
 * it — a document the member can be given as proof of payment.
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
use App\Core\Uuid;

require_login();

$roleId = (int) SessionManager::roleId();
if (!RoleChecker::hasPermission($roleId, 'repayments.view')
    && !RoleChecker::hasPermission($roleId, 'loans.view')) {
    http_response_code(403);
    require __DIR__ . '/../../errors/403.php';
    exit;
}

$uuid = $_GET['uuid'] ?? '';
if (!Uuid::isValid($uuid)) {
    http_response_code(404);
    exit('Not found.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');
$fmt = fn (int $m) => Money::fromMinorUnits($m, $currency, $decimals)->format() . ' ' . $currency;

$r = Database::scoped(
    "SELECT lr.uuid, lr.amount_paid_minor, lr.principal_component_minor, lr.interest_component_minor,
            lr.penalty_component_minor, lr.reference, lr.paid_at,
            l.loan_no, l.outstanding_minor,
            CONCAT(m.first_name,' ',m.last_name) AS member_name, m.member_no,
            u.full_name AS received_by
     FROM loan_repayments lr
     JOIN loans l ON l.id = lr.loan_id
     JOIN members m ON m.id = l.member_id
     LEFT JOIN users u ON u.id = lr.received_by
     WHERE lr.uuid = :uuid AND lr.{tenant_scope}",
    ['uuid' => $uuid]
)->fetch();
if ($r === false) {
    http_response_code(404);
    exit('Receipt not found.');
}

$pdf = new PdfDocument($tenant->name(), 'Repayment Receipt', $tenant->name() . ' — official receipt');
$pdf->AddPage();

$pdf->keyValue('Receipt No', strtoupper(substr((string) $r['uuid'], 0, 8)));
$pdf->keyValue('Date', (string) $r['paid_at']);
$pdf->keyValue('Member', $r['member_name'] . ' (' . $r['member_no'] . ')');
$pdf->keyValue('Loan No', $r['loan_no']);
if (!empty($r['reference'])) {
    $pdf->keyValue('Reference', (string) $r['reference']);
}

$pdf->sectionTitle('Payment');
$pdf->tableHeader([['Description', 120, 'L'], ['Amount', 70, 'R']]);
$pdf->tableRow([['Principal', 120, 'L'], [$fmt((int) $r['principal_component_minor']), 70, 'R']]);
$pdf->tableRow([['Interest', 120, 'L'], [$fmt((int) $r['interest_component_minor']), 70, 'R']]);
$pdf->tableRow([['Penalty', 120, 'L'], [$fmt((int) $r['penalty_component_minor']), 70, 'R']]);
$pdf->tableRow([['Total paid', 120, 'L'], [$fmt((int) $r['amount_paid_minor']), 70, 'R']], true);

$pdf->Ln(3);
$pdf->keyValue('Loan balance after', $fmt((int) $r['outstanding_minor']));
$pdf->keyValue('Received by', $r['received_by'] ?? '—');

$filename = 'receipt-' . strtoupper(substr((string) $r['uuid'], 0, 8)) . '.pdf';
$pdf->streamDownload($filename);
exit;
