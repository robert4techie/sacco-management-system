<?php

declare(strict_types=1);

/**
 * src/shares/export.php (GET /shares/export?format=csv|pdf&q=&product=)
 *
 * Exports the share register, honouring the filters currently applied on the
 * list page. Not paginated: the export is the whole filtered register, not the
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
require_permission('shares.view');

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
$productId = isset($_GET['product']) && ctype_digit((string) $_GET['product'])
    ? (int) $_GET['product']
    : null;

$conditions = ['ms.shares_held > 0', 'ms.{tenant_scope}'];
$params = [];

if ($search !== '') {
    $conditions[] = '(m.member_no LIKE :q_no OR m.first_name LIKE :q_fn OR m.last_name LIKE :q_ln)';
    $like = '%' . $search . '%';
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_ln'] = $like;
}
if ($productId !== null) {
    $conditions[] = 'ms.product_id = :product_id';
    $params['product_id'] = $productId;
}
$where = implode(' AND ', $conditions);

$rows = Database::scoped(
    "SELECT m.member_no, CONCAT(m.first_name, ' ', m.last_name) AS member_name, m.status AS member_status,
            ms.shares_held, sp.name AS product_name, sp.share_value_minor
     FROM member_shares ms
     JOIN members m ON m.id = ms.member_id
     JOIN share_products sp ON sp.id = ms.product_id
     WHERE {$where}
     ORDER BY (ms.shares_held * sp.share_value_minor) DESC",
    $params
)->fetchAll();

$totalShares = 0;
$totalValue = 0;
foreach ($rows as $r) {
    $totalShares += (int) $r['shares_held'];
    $totalValue += (int) $r['shares_held'] * (int) $r['share_value_minor'];
}

$scopeBits = ['All shareholders'];
if ($productId !== null) {
    $p = Database::scoped(
        'SELECT name FROM share_products WHERE id = :id AND {tenant_scope}',
        ['id' => $productId]
    )->fetch();
    if ($p !== false) {
        $scopeBits = ['Product: ' . $p['name']];
    }
}
if ($search !== '') {
    $scopeBits[] = 'matching "' . $search . '"';
}
$scope = implode(' · ', $scopeBits);

$stamp = date('Ymd-His');

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="share-register-' . $tenant->slug() . '-' . $stamp . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');

    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8 names correctly

    fputcsv($out, ['Member No', 'Member', 'Product', 'Shares Held', 'Price/Share (' . $currency . ')',
        'Value (' . $currency . ')', 'Member Status']);

    foreach ($rows as $r) {
        $shares = (int) $r['shares_held'];
        $unit = (int) $r['share_value_minor'];
        fputcsv($out, [
            $r['member_no'],
            $r['member_name'],
            $r['product_name'],
            $shares,
            $money($unit),
            $money($shares * $unit),
            ucfirst((string) $r['member_status']),
        ]);
    }

    fputcsv($out, []);
    fputcsv($out, ['', 'TOTAL', '', $totalShares, '', $money($totalValue), '']);
    fclose($out);
    exit;
}

// ── PDF ────────────────────────────────────────────────────────────────
$pdf = new PdfDocument($tenant->name(), 'Share Register', $tenant->name() . ' — share register');
$pdf->AddPage('L');

$pdf->keyValue('Filter', $scope);
$pdf->keyValue('Shareholders', (string) count($rows));
$pdf->keyValue('Shares issued', number_format($totalShares));
$pdf->keyValue('Total value', $money($totalValue));

$pdf->sectionTitle('Shareholders');

if ($rows === []) {
    $pdf->SetFont('Helvetica', 'I', 10);
    $pdf->Cell(0, 8, 'No share holdings match this filter.', 0, 1, 'L');
} else {
    $pdf->tableHeader([
        ['Member No', 34, 'L'], ['Member', 62, 'L'], ['Product', 46, 'L'],
        ['Shares', 26, 'R'], ['Price/Share', 38, 'R'], ['Value', 44, 'R'],
    ]);

    foreach ($rows as $r) {
        $shares = (int) $r['shares_held'];
        $unit = (int) $r['share_value_minor'];
        $pdf->tableRow([
            [(string) $r['member_no'], 34, 'L'],
            [(string) $r['member_name'], 62, 'L'],
            [(string) $r['product_name'], 46, 'L'],
            [number_format($shares), 26, 'R'],
            [$money($unit), 38, 'R'],
            [$money($shares * $unit), 44, 'R'],
        ]);
    }

    $pdf->tableRow([
        ['', 34, 'L'], ['', 62, 'L'], ['TOTAL', 46, 'R'],
        [number_format($totalShares), 26, 'R'], ['', 38, 'R'], [$money($totalValue), 44, 'R'],
    ], true);
}

$pdf->streamDownload('share-register-' . $tenant->slug() . '-' . $stamp . '.pdf');
exit;
