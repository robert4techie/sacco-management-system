<?php

declare(strict_types=1);

/**
 * src/members/export.php  (GET /members/export?format=csv|pdf&status=…&q=…)
 *
 * Exports the member registry, honouring the SAME filters the list page is
 * showing, so "export" always means "what I'm looking at" rather than "the
 * whole table". Two formats:
 *
 *   csv  — streamed with fputcsv (no memory blow-up on a large registry)
 *   pdf  — rendered through the shared branded PdfDocument (FPDF)
 *
 * Tenant-scoped and permission-gated exactly like the list page: this is the
 * same data the user can already see, just in a portable form. There is no
 * LIMIT here (an export of page 3 of 12 would be useless), which is fine —
 * the query is indexed and tenant-scoped.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\PdfDocument;
use App\Core\TenantContext;

require_login();
require_permission('members.view');

$tenant = TenantContext::current();

$format = strtolower((string) ($_GET['format'] ?? 'csv'));
if (!in_array($format, ['csv', 'pdf'], true)) {
    http_response_code(400);
    exit('Unsupported export format.');
}

// Same filter contract as list.php — allowlisted, never interpolated raw.
$validStatuses = ['pending_approval', 'active', 'inactive', 'suspended', 'rejected'];
$statusFilter = $_GET['status'] ?? '';
$statusFilter = in_array($statusFilter, $validStatuses, true) ? $statusFilter : null;

$search = trim((string) ($_GET['q'] ?? ''));
$search = mb_substr($search, 0, 100);

$conditions = ['{tenant_scope}'];
$params = [];
if ($statusFilter !== null) {
    $conditions[] = 'status = :status';
    $params['status'] = $statusFilter;
}
if ($search !== '') {
    // PDO/MySQL can't bind one named placeholder to several positions in the
    // same statement (SQLSTATE[HY093]) — give each LIKE its own placeholder.
    $conditions[] = '(member_no LIKE :q_no OR first_name LIKE :q_fn OR last_name LIKE :q_ln OR phone LIKE :q_ph)';
    $like = '%' . $search . '%';
    $params['q_no'] = $like;
    $params['q_fn'] = $like;
    $params['q_ln'] = $like;
    $params['q_ph'] = $like;
}
$where = implode(' AND ', $conditions);

$members = Database::scoped(
    "SELECT member_no, first_name, last_name, national_id, phone, email, status, created_at
     FROM members
     WHERE {$where}
     ORDER BY created_at DESC",
    $params
)->fetchAll();

$stamp = date('Ymd-His');
$scopeNote = $statusFilter !== null ? ucwords(str_replace('_', ' ', $statusFilter)) : 'All statuses';
if ($search !== '') {
    $scopeNote .= ' · matching "' . $search . '"';
}

if ($format === 'csv') {
    $filename = 'members-' . $tenant->slug() . '-' . $stamp . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'wb');
    // BOM so Excel opens UTF-8 names (e.g. accented characters) correctly.
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Member No', 'First name', 'Last name', 'National ID', 'Phone', 'Email', 'Status', 'Registered']);
    foreach ($members as $m) {
        fputcsv($out, [
            $m['member_no'],
            $m['first_name'],
            $m['last_name'],
            $m['national_id'],
            $m['phone'],
            $m['email'] ?? '',
            ucwords(str_replace('_', ' ', (string) $m['status'])),
            $m['created_at'],
        ]);
    }
    fclose($out);
    exit;
}

// ── PDF ────────────────────────────────────────────────────────────────
$pdf = new PdfDocument($tenant->name(), 'Member Registry', $tenant->name() . ' — member registry');
$pdf->AddPage('L'); // landscape: the registry is wide

$pdf->keyValue('Filter', $scopeNote);
$pdf->keyValue('Members', (string) count($members));

$pdf->sectionTitle('Members');
if ($members === []) {
    $pdf->SetFont('Helvetica', 'I', 10);
    $pdf->Cell(0, 8, 'No members match this filter.', 0, 1, 'L');
} else {
    $pdf->tableHeader([
        ['Member No', 38, 'L'], ['Name', 62, 'L'], ['National ID', 40, 'L'],
        ['Phone', 38, 'L'], ['Status', 34, 'L'], ['Registered', 42, 'L'],
    ]);
    foreach ($members as $m) {
        $pdf->tableRow([
            [(string) $m['member_no'], 38, 'L'],
            [$m['first_name'] . ' ' . $m['last_name'], 62, 'L'],
            [(string) $m['national_id'], 40, 'L'],
            [(string) $m['phone'], 38, 'L'],
            [ucwords(str_replace('_', ' ', (string) $m['status'])), 34, 'L'],
            [substr((string) $m['created_at'], 0, 10), 42, 'L'],
        ]);
    }
}

$pdf->streamDownload('members-' . $tenant->slug() . '-' . $stamp . '.pdf');
exit;
