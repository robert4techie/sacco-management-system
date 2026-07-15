<?php

declare(strict_types=1);

/**
 * src/savings/export.php (GET /savings/export?format=csv|pdf&q=&status=&product=)
 *
 * Exports the savings accounts list, honouring whatever filters the list page is
 * currently showing — "export" should mean "what I'm looking at".
 *
 * Deliberately NOT paginated: the export is the whole filtered set, not the
 * 20 rows that happened to be on screen.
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
require_permission('savings.view');

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$format = strtolower((string) ($_GET['format'] ?? 'csv'));
if (!in_array($format, ['csv', 'pdf'], true)) {
    http_response_code(400);
    exit('Unsupported export format.');
}

$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$validStatus = ['active', 'dormant', 'closed'];
$status = $_GET['status'] ?? '';
$status = in_array($status, $validStatus, true) ? $status : null;

$productId = isset($_GET['product']) && ctype_digit((string) $_GET['product'])
    ? (int) $_GET['product']
    : null;

$conditions = ['sa.{tenant_scope}'];
$params = [];

if ($search !== '') {
    $conditions[] = '(sa.account_no LIKE :q_acc OR m.member_no LIKE :q_no
                      OR m.first_name LIKE :q_fn OR m.last_name LIKE :q_ln)';
    $like = '%' . $search . '%';
    $params['q_acc'] = $like;
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_ln'] = $like;
}
if ($status !== null) {
    $conditions[] = 'sa.status = :status';
    $params['status'] = $status;
}
if ($productId !== null) {
    $conditions[] = 'sa.product_id = :product_id';
    $params['product_id'] = $productId;
}
$where = implode(' AND ', $conditions);

$rows = Database::scoped(
    "SELECT sa.account_no, sa.balance_minor, sa.status, sa.opened_at,
            m.member_no, CONCAT(m.first_name, ' ', m.last_name) AS member_name,
            sp.name AS product_name
     FROM savings_accounts sa
     JOIN members m ON m.id = sa.member_id
     JOIN savings_products sp ON sp.id = sa.product_id
     WHERE {$where}
     ORDER BY sa.opened_at DESC, sa.id DESC",
    $params
)->fetchAll();

$totalBalance = 0;
foreach ($rows as $r) {
    $totalBalance += (int) $r['balance_minor'];
}

$scopeBits = [];
$scopeBits[] = $status !== null ? ucfirst($status) . ' accounts' : 'All accounts';
if ($productId !== null) {
    $productName = Database::scoped(
        'SELECT name FROM savings_products WHERE id = :id AND {tenant_scope}',
        ['id' => $productId]
    )->fetch();
    if ($productName !== false) {
        $scopeBits[] = 'product: ' . $productName['name'];
    }
}
if ($search !== '') {
    $scopeBits[] = 'matching "' . $search . '"';
}
$scope = implode(' · ', $scopeBits);

$stamp = date('Ymd-His');

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="savings-accounts-' . $tenant->slug() . '-' . $stamp . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');

    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8 names correctly

    fputcsv($out, ['Account No', 'Member No', 'Member', 'Product', 'Balance (' . $currency . ')', 'Status', 'Opened']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['account_no'],
            $r['member_no'],
            $r['member_name'],
            $r['product_name'],
            $money((int) $r['balance_minor']),
            ucfirst((string) $r['status']),
            date('Y-m-d', strtotime((string) $r['opened_at'])),
        ]);
    }
    fputcsv($out, []);
    fputcsv($out, ['', '', '', 'TOTAL', $money($totalBalance), '', '']);
    fclose($out);
    exit;
}

// ── PDF ────────────────────────────────────────────────────────────────
$pdf = new PdfDocument($tenant->name(), 'Savings Accounts', $tenant->name() . ' — savings accounts');
$pdf->AddPage('L');

$pdf->keyValue('Filter', $scope);
$pdf->keyValue('Accounts', (string) count($rows));
$pdf->keyValue('Total held', $money($totalBalance));

$pdf->sectionTitle('Accounts');

if ($rows === []) {
    $pdf->SetFont('Helvetica', 'I', 10);
    $pdf->Cell(0, 8, 'No savings accounts match this filter.', 0, 1, 'L');
} else {
    $pdf->tableHeader([
        ['Account No', 40, 'L'], ['Member No', 32, 'L'], ['Member', 60, 'L'],
        ['Product', 48, 'L'], ['Balance', 44, 'R'], ['Status', 26, 'L'],
    ]);

    foreach ($rows as $r) {
        $pdf->tableRow([
            [(string) $r['account_no'], 40, 'L'],
            [(string) $r['member_no'], 32, 'L'],
            [(string) $r['member_name'], 60, 'L'],
            [(string) $r['product_name'], 48, 'L'],
            [$money((int) $r['balance_minor']), 44, 'R'],
            [ucfirst((string) $r['status']), 26, 'L'],
        ]);
    }

    $pdf->tableRow([
        ['', 40, 'L'], ['', 32, 'L'], ['', 60, 'L'],
        ['TOTAL', 48, 'R'], [$money($totalBalance), 44, 'R'], ['', 26, 'L'],
    ], true);
}

$pdf->streamDownload('savings-accounts-' . $tenant->slug() . '-' . $stamp . '.pdf');
exit;
