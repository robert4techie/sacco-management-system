<?php

declare(strict_types=1);

/**
 * src/accounting/export.php
 * (GET /accounting/export?report=trial_balance|balance_sheet|income_statement|ledger
 *                        &format=csv|pdf&as_at=&from=&to=&account=)
 *
 * Every financial statement, exportable, in one place — so the four reports can
 * never drift apart on paper the way they would if each grew its own exporter.
 *
 * WHY THIS IS A GET. The old trial-balance export was a POST behind a one-time
 * CSRF token. A download never reloads the page, so the token on screen was spent
 * the moment the first file came back: the button worked exactly once and then
 * failed. An export reads and changes nothing — it is not a state-changing request
 * and needs no token. It remains gated on reports.financial and tenant-scoped,
 * which is what actually protects it.
 *
 * Every figure here comes from LedgerReport, the same engine the on-screen
 * statements use. An export that disagrees with the screen is how an auditor loses
 * faith in a whole system.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\FinancialPeriod;
use App\Core\JournalService;
use App\Core\LedgerReport;
use App\Core\Money;
use App\Core\PdfDocument;
use App\Core\TenantContext;

require_login();
require_permission('reports.financial');

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$report = (string) ($_GET['report'] ?? '');
if (!in_array($report, ['trial_balance', 'balance_sheet', 'income_statement', 'ledger'], true)) {
    http_response_code(400);
    exit('Unknown report.');
}

$format = strtolower((string) ($_GET['format'] ?? 'csv'));
if (!in_array($format, ['csv', 'pdf'], true)) {
    http_response_code(400);
    exit('Unsupported export format.');
}

$asAt = FinancialPeriod::asAt($_GET['as_at'] ?? null);
[$from, $to] = FinancialPeriod::range($tenant, $_GET['from'] ?? null, $_GET['to'] ?? null);

$stamp = date('Ymd-His');
$titles = [
    'trial_balance' => 'Trial Balance',
    'balance_sheet' => 'Statement of Financial Position',
    'income_statement' => 'Statement of Comprehensive Income',
    'ledger' => 'General Ledger',
];
$title = $titles[$report];

/** @var list<array{0:string,1:string,2:string}> $rows  [label, amount, note] */
$rows = [];
$period = '';

// ── Build the rows for whichever statement was asked for ───────────────
if ($report === 'trial_balance') {
    $period = 'As at ' . date('j F Y', strtotime($asAt));
    $totalDebit = 0;
    $totalCredit = 0;

    foreach (LedgerReport::balances($tenant->id(), null, $asAt) as $r) {
        $net = $r['debits'] - $r['credits'];
        if ($net === 0) {
            continue;
        }
        $debit = $net > 0 ? $net : 0;
        $credit = $net < 0 ? -$net : 0;
        $totalDebit += $debit;
        $totalCredit += $credit;
        $rows[] = [$r['code'] . ' · ' . $r['name'], $debit > 0 ? $money($debit) : '', $credit > 0 ? $money($credit) : ''];
    }
    $rows[] = ['TOTAL', $money($totalDebit), $money($totalCredit)];
    $rows[] = [$totalDebit === $totalCredit ? 'IN BALANCE' : 'OUT OF BALANCE by ' . $money(abs($totalDebit - $totalCredit)), '', ''];
    $headers = ['Account', 'Debit (' . $currency . ')', 'Credit (' . $currency . ')'];

} elseif ($report === 'balance_sheet') {
    $period = 'As at ' . date('j F Y', strtotime($asAt));
    $yearStart = FinancialPeriod::yearStart($tenant, $asAt);

    $all = LedgerReport::balances($tenant->id(), null, $asAt);
    $periodRows = LedgerReport::balances($tenant->id(), $yearStart, $asAt);

    $currentSurplus = 0;
    foreach ($periodRows as $r) {
        if ($r['account_type'] === 'income') {
            $currentSurplus += LedgerReport::normalBalance('income', $r['debits'], $r['credits']);
        } elseif ($r['account_type'] === 'expense') {
            $currentSurplus -= LedgerReport::normalBalance('expense', $r['debits'], $r['credits']);
        }
    }

    $totals = ['asset' => 0, 'liability' => 0, 'equity' => 0];
    $lifetimeSurplus = 0;
    $sections = ['asset' => [], 'liability' => [], 'equity' => []];

    foreach ($all as $r) {
        $normal = LedgerReport::normalBalance($r['account_type'], $r['debits'], $r['credits']);
        if (in_array($r['account_type'], ['asset', 'liability', 'equity'], true)) {
            if ($normal !== 0) {
                $sections[$r['account_type']][] = [$r['code'] . ' · ' . $r['name'], $money($normal), ''];
                $totals[$r['account_type']] += $normal;
            }
        } elseif ($r['account_type'] === 'income') {
            $lifetimeSurplus += $normal;
        } elseif ($r['account_type'] === 'expense') {
            $lifetimeSurplus -= $normal;
        }
    }

    $accumulated = $lifetimeSurplus - $currentSurplus;
    $totalEquity = $totals['equity'] + $accumulated + $currentSurplus;
    $liabPlusEquity = $totals['liability'] + $totalEquity;

    $rows[] = ['ASSETS', '', ''];
    $rows = array_merge($rows, $sections['asset']);
    $rows[] = ['Total assets', $money($totals['asset']), ''];
    $rows[] = ['', '', ''];
    $rows[] = ['LIABILITIES', '', ''];
    $rows = array_merge($rows, $sections['liability']);
    $rows[] = ['Total liabilities', $money($totals['liability']), ''];
    $rows[] = ['', '', ''];
    $rows[] = ['EQUITY', '', ''];
    $rows = array_merge($rows, $sections['equity']);
    if ($accumulated !== 0) {
        $rows[] = ['Accumulated surplus (earlier years)', $money($accumulated), ''];
    }
    $rows[] = ['Surplus for the period', $money($currentSurplus), ''];
    $rows[] = ['Total equity', $money($totalEquity), ''];
    $rows[] = ['', '', ''];
    $rows[] = ['LIABILITIES + EQUITY', $money($liabPlusEquity), ''];
    $rows[] = [
        $totals['asset'] === $liabPlusEquity
            ? 'BALANCED — assets equal liabilities plus equity'
            : 'OUT OF BALANCE by ' . $money(abs($totals['asset'] - $liabPlusEquity)),
        '', '',
    ];
    $headers = ['', 'Amount (' . $currency . ')', ''];

} elseif ($report === 'income_statement') {
    $period = 'For the period ' . date('j F Y', strtotime($from)) . ' to ' . date('j F Y', strtotime($to));

    $totalIncome = 0;
    $totalExpense = 0;
    $inc = [];
    $exp = [];

    foreach (LedgerReport::balances($tenant->id(), $from, $to) as $r) {
        if ($r['account_type'] === 'income') {
            $bal = LedgerReport::normalBalance('income', $r['debits'], $r['credits']);
            if ($bal !== 0) {
                $inc[] = [$r['code'] . ' · ' . $r['name'], $money($bal), ''];
                $totalIncome += $bal;
            }
        } elseif ($r['account_type'] === 'expense') {
            $bal = LedgerReport::normalBalance('expense', $r['debits'], $r['credits']);
            if ($bal !== 0) {
                $exp[] = [$r['code'] . ' · ' . $r['name'], $money($bal), ''];
                $totalExpense += $bal;
            }
        }
    }

    $net = $totalIncome - $totalExpense;

    $rows[] = ['INCOME', '', ''];
    $rows = array_merge($rows, $inc);
    $rows[] = ['Total income', $money($totalIncome), ''];
    $rows[] = ['', '', ''];
    $rows[] = ['EXPENSES', '', ''];
    $rows = array_merge($rows, $exp);
    $rows[] = ['Total expenses', $money($totalExpense), ''];
    $rows[] = ['', '', ''];
    $rows[] = [$net >= 0 ? 'SURPLUS FOR THE PERIOD' : 'DEFICIT FOR THE PERIOD', $money(abs($net)), ''];
    $headers = ['', 'Amount (' . $currency . ')', ''];

} else { // ledger
    $code = (string) ($_GET['account'] ?? '');
    $account = Database::scoped(
        'SELECT id, code, name, account_type FROM chart_of_accounts
         WHERE code = :code AND {tenant_scope}',
        ['code' => $code]
    )->fetch();

    if ($account === false) {
        http_response_code(404);
        exit('Account not found.');
    }

    $type = (string) $account['account_type'];
    $debitNormal = JournalService::isDebitNormal($type);
    $title = 'General Ledger — ' . $account['code'] . ' · ' . $account['name'];
    $period = date('j F Y', strtotime($from)) . ' to ' . date('j F Y', strtotime($to));

    $opening = LedgerReport::openingBalance($tenant->id(), (int) $account['id'], $type, $from);
    $lines = LedgerReport::accountLines($tenant->id(), (int) $account['id'], $from, $to);

    $running = $opening;
    $rows[] = ['Balance brought forward', '', '', '', $money($opening)];

    foreach ($lines as $l) {
        $d = (int) $l['debit_minor'];
        $c = (int) $l['credit_minor'];
        $running += $debitNormal ? ($d - $c) : ($c - $d);
        $rows[] = [
            date('Y-m-d', strtotime((string) $l['entry_date'])),
            (string) ($l['memo'] ?? ''),
            $d > 0 ? $money($d) : '',
            $c > 0 ? $money($c) : '',
            $money($running),
        ];
    }

    $rows[] = ['Closing balance', '', '', '', $money($running)];
    $headers = ['Date', 'Memo', 'Debit (' . $currency . ')', 'Credit (' . $currency . ')', 'Balance'];
}

$filename = str_replace('_', '-', $report) . '-' . $tenant->slug() . '-' . $stamp;

// ── CSV ────────────────────────────────────────────────────────────────
if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');

    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF"); // BOM, or Excel mangles the names

    fputcsv($out, [$tenant->name()]);
    fputcsv($out, [$title]);
    fputcsv($out, [$period]);
    fputcsv($out, []);
    fputcsv($out, $headers);

    foreach ($rows as $r) {
        fputcsv($out, $r);
    }

    fclose($out);
    exit;
}

// ── PDF ────────────────────────────────────────────────────────────────
$pdf = new PdfDocument($tenant->name(), $title, $tenant->name() . ' — ' . $title);
$pdf->AddPage($report === 'ledger' ? 'L' : 'P');
$pdf->keyValue('Period', $period);
$pdf->sectionTitle($title);

if ($report === 'ledger') {
    $pdf->tableHeader([
        ['Date', 30, 'L'], ['Memo', 110, 'L'],
        ['Debit', 38, 'R'], ['Credit', 38, 'R'], ['Balance', 42, 'R'],
    ]);
    foreach ($rows as $r) {
        $bold = ($r[0] === 'Closing balance' || $r[0] === 'Balance brought forward');
        $pdf->tableRow([
            [(string) $r[0], 30, 'L'], [(string) $r[1], 110, 'L'],
            [(string) $r[2], 38, 'R'], [(string) $r[3], 38, 'R'], [(string) $r[4], 42, 'R'],
        ], $bold);
    }
} else {
    $pdf->tableHeader([['Account', 118, 'L'], [$headers[1], 36, 'R'], [$headers[2] ?? '', 36, 'R']]);
    foreach ($rows as $r) {
        $label = (string) $r[0];
        $bold = $label !== '' && $label === strtoupper($label);
        $pdf->tableRow([
            [$label, 118, 'L'],
            [(string) ($r[1] ?? ''), 36, 'R'],
            [(string) ($r[2] ?? ''), 36, 'R'],
        ], $bold);
    }
}

$pdf->streamDownload($filename . '.pdf');
exit;
