<?php

declare(strict_types=1);

/**
 * GET /documents/statement?member={uuid}  (staff)
 * GET /portal/statement                     (member — their own)
 *
 * Generates a savings statement PDF for a member: account summary plus the
 * transaction history. Reused by both staff (who pass a member uuid and need
 * documents.view or members.view) and the member portal (which always uses the
 * signed-in member — no uuid needed). The routing wrapper that includes this
 * file sets $statementMemberId and $statementIsPortal.
 *
 * This file is included by two thin entry points rather than routed directly.
 */

use App\Core\Database;
use App\Core\Money;
use App\Core\PdfDocument;
use App\Core\TenantContext;

if (!isset($statementMemberId) || !is_int($statementMemberId)) {
    http_response_code(400);
    exit('Statement context missing.');
}

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = $tenant->setting('currency_code', 'UGX');
$fmt = fn (int $m) => Money::fromMinorUnits($m, $currency, $decimals)->format() . ' ' . $currency;

$member = Database::scoped(
    "SELECT id, member_no, first_name, last_name, phone, email FROM members WHERE id = :id AND {tenant_scope}",
    ['id' => $statementMemberId]
)->fetch();
if ($member === false) {
    http_response_code(404);
    exit('Member not found.');
}

$accounts = Database::scoped(
    "SELECT id, account_no, balance_minor, status FROM savings_accounts
     WHERE member_id = :mid AND {tenant_scope} ORDER BY opened_at",
    ['mid' => $statementMemberId]
)->fetchAll();

$accountIds = array_map(static fn ($a) => (int) $a['id'], $accounts);
$transactions = [];
if ($accountIds !== []) {
    $inList = implode(',', array_map('intval', $accountIds));
    $transactions = Database::scoped(
        "SELECT st.created_at, st.type, st.amount_minor, st.balance_after_minor, st.reference, sa.account_no
         FROM savings_transactions st JOIN savings_accounts sa ON sa.id = st.account_id
         WHERE st.account_id IN ({$inList}) AND st.{tenant_scope}
         ORDER BY st.created_at DESC, st.id DESC
         LIMIT 500"
    )->fetchAll();
}

$totalBalance = 0;
foreach ($accounts as $a) {
    $totalBalance += (int) $a['balance_minor'];
}

$pdf = new PdfDocument($tenant->name(), 'Savings Statement', $tenant->name() . ' — savings statement');
$pdf->AddPage();

$pdf->keyValue('Member', $member['first_name'] . ' ' . $member['last_name']);
$pdf->keyValue('Member No', $member['member_no']);
$pdf->keyValue('Total balance', $fmt($totalBalance));

if ($accounts !== []) {
    $pdf->sectionTitle('Accounts');
    $pdf->tableHeader([['Account', 70, 'L'], ['Status', 50, 'L'], ['Balance', 70, 'R']]);
    foreach ($accounts as $a) {
        $pdf->tableRow([
            [$a['account_no'], 70, 'L'],
            [ucfirst($a['status']), 50, 'L'],
            [$fmt((int) $a['balance_minor']), 70, 'R'],
        ]);
    }
}

$pdf->sectionTitle('Transactions');
if ($transactions === []) {
    $pdf->SetFont('Helvetica', 'I', 10);
    $pdf->Cell(0, 8, 'No transactions on record.', 0, 1, 'L');
} else {
    $pdf->tableHeader([
        ['Date', 38, 'L'], ['Account', 42, 'L'], ['Type', 30, 'L'],
        ['Amount', 40, 'R'], ['Balance', 40, 'R'],
    ]);
    foreach ($transactions as $t) {
        $pdf->tableRow([
            [substr((string) $t['created_at'], 0, 16), 38, 'L'],
            [$t['account_no'], 42, 'L'],
            [ucfirst($t['type']), 30, 'L'],
            [Money::fromMinorUnits((int) $t['amount_minor'], $currency, $decimals)->format(), 40, 'R'],
            [Money::fromMinorUnits((int) $t['balance_after_minor'], $currency, $decimals)->format(), 40, 'R'],
        ]);
    }
}

$filename = 'statement-' . $member['member_no'] . '-' . date('Ymd') . '.pdf';
$pdf->streamDownload($filename);
exit;
