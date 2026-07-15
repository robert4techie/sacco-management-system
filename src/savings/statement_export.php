<?php

declare(strict_types=1);

/**
 * src/savings/statement_export.php (GET /savings/statement_export?uuid={account_uuid})
 *
 * Downloads ONE account's full statement as CSV — every transaction, not just
 * the page currently on screen, because a statement that stops at row 15 isn't
 * a statement.
 *
 * A branded PDF statement already exists at /documents/statement?member={uuid};
 * this is the spreadsheet-friendly counterpart for reconciliation work, so we
 * don't duplicate the PDF builder here.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('savings.view');

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$accountUuid = $_GET['uuid'] ?? '';
if (!Uuid::isValid($accountUuid)) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

$account = Database::scoped(
    "SELECT sa.id, sa.account_no, sa.balance_minor, sa.status,
            m.member_no, CONCAT(m.first_name, ' ', m.last_name) AS member_name,
            sp.name AS product_name
     FROM savings_accounts sa
     JOIN members m ON m.id = sa.member_id
     JOIN savings_products sp ON sp.id = sa.product_id
     WHERE sa.uuid = :uuid AND sa.{tenant_scope}",
    ['uuid' => $accountUuid]
)->fetch();

if ($account === false) {
    http_response_code(404);
    require __DIR__ . '/../errors/404.php';
    exit;
}

// Oldest first: a statement reads forward in time, so the running balance makes
// sense as you go down the page.
$transactions = Database::scoped(
    "SELECT t.type, t.amount_minor, t.balance_after_minor, t.reference, t.created_at,
            u.full_name AS performed_by_name
     FROM savings_transactions t
     JOIN users u ON u.id = t.performed_by
     WHERE t.account_id = :account_id AND t.{tenant_scope}
     ORDER BY t.created_at ASC, t.id ASC",
    ['account_id' => (int) $account['id']]
)->fetchAll();

$stamp = date('Ymd-His');

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="statement-' . $account['account_no'] . '-' . $stamp . '.csv"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

$out = fopen('php://output', 'wb');
fwrite($out, "\xEF\xBB\xBF");

fputcsv($out, ['Statement', $account['account_no']]);
fputcsv($out, ['Member', $account['member_name'] . ' (' . $account['member_no'] . ')']);
fputcsv($out, ['Product', $account['product_name']]);
fputcsv($out, ['Status', ucfirst((string) $account['status'])]);
fputcsv($out, ['Current balance', $money((int) $account['balance_minor'])]);
fputcsv($out, ['Generated', date('Y-m-d H:i')]);
fputcsv($out, []);

fputcsv($out, ['Date', 'Type', 'Reference', 'Money in (' . $currency . ')', 'Money out (' . $currency . ')', 'Balance', 'Recorded by']);

foreach ($transactions as $t) {
    $isCredit = in_array($t['type'], ['deposit', 'interest'], true);
    $amount = $money((int) $t['amount_minor']);

    fputcsv($out, [
        date('Y-m-d H:i', strtotime((string) $t['created_at'])),
        ucfirst((string) $t['type']),
        $t['reference'] ?? '',
        $isCredit ? $amount : '',
        $isCredit ? '' : $amount,
        $money((int) $t['balance_after_minor']),
        $t['performed_by_name'],
    ]);
}

if ($transactions === []) {
    fputcsv($out, ['No transactions on this account yet.']);
}

fclose($out);
exit;
