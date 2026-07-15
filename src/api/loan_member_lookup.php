<?php

declare(strict_types=1);

/**
 * src/api/loan_member_lookup.php
 * (GET /api/loan_member_lookup?member_no=X)
 *
 * Backs the live member lookup on the loan application form: type a member
 * number and immediately see who it is, whether they're active, what they hold
 * in savings, and — the part that actually matters to a loan officer — whether
 * they already have loans running and how much is still outstanding on them.
 *
 * That last figure is the whole point. Lending a second loan to someone already
 * carrying arrears is the classic way a SACCO loses money, and the officer
 * should see it BEFORE they capture the application, not after a manager
 * rejects it.
 *
 * A CONVENIENCE, NOT A CONTROL. Everything here is re-established server-side
 * when the application is submitted, again at approval, and again at
 * disbursement. Skipping this endpoint gains an attacker nothing.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\TenantContext;

require_login();
require_permission('loans.create');

header('Content-Type: application/json');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

$tenant = TenantContext::current();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$memberNo = trim((string) ($_GET['member_no'] ?? ''));
if ($memberNo === '') {
    echo json_encode(['found' => false]);
    exit;
}

$member = Database::scoped(
    "SELECT id, member_no, first_name, last_name, status
     FROM members WHERE member_no = :no AND {tenant_scope}",
    ['no' => $memberNo]
)->fetch();

if ($member === false) {
    echo json_encode(['found' => false]);
    exit;
}

$memberId = (int) $member['id'];

// Savings across all their accounts — a rough capacity signal.
$savings = (int) (Database::scoped(
    'SELECT COALESCE(SUM(balance_minor), 0) AS b FROM savings_accounts
     WHERE member_id = :m AND {tenant_scope}',
    ['m' => $memberId]
)->fetch()['b'] ?? 0);

// Loans still running, and what's still owed on them.
$live = Database::scoped(
    "SELECT COUNT(*) AS c, COALESCE(SUM(outstanding_minor), 0) AS o
     FROM loans
     WHERE member_id = :m AND status IN ('disbursed','active','defaulted') AND {tenant_scope}",
    ['m' => $memberId]
)->fetch();

// Applications already in the pipeline — so the officer doesn't capture a
// duplicate of a loan that's already waiting for a manager.
$inFlight = (int) (Database::scoped(
    "SELECT COUNT(*) AS c FROM loans
     WHERE member_id = :m AND status IN ('pending','approved') AND {tenant_scope}",
    ['m' => $memberId]
)->fetch()['c'] ?? 0);

// Any overdue installment on a live loan is the single most important thing to
// show someone about to lend this person more money.
$arrears = Database::scoped(
    "SELECT COUNT(*) AS c,
            COALESCE(SUM((ls.principal_due_minor - ls.principal_paid_minor)
                       + (ls.interest_due_minor - ls.interest_paid_minor)), 0) AS amt
     FROM loan_schedules ls
     JOIN loans l ON l.id = ls.loan_id
     WHERE l.member_id = :m
       AND l.status IN ('disbursed','active','defaulted')
       AND ls.status <> 'paid'
       AND ls.due_date < CURDATE()
       AND ls.{tenant_scope}",
    ['m' => $memberId]
)->fetch();

$arrearsCount = (int) ($arrears['c'] ?? 0);
$arrearsMinor = (int) ($arrears['amt'] ?? 0);

echo json_encode([
    'found' => true,
    'name' => $member['first_name'] . ' ' . $member['last_name'],
    'member_no' => $member['member_no'],
    'status' => $member['status'],
    'is_active' => $member['status'] === 'active',
    'savings' => $money($savings),
    'live_loans' => (int) ($live['c'] ?? 0),
    'outstanding' => $money((int) ($live['o'] ?? 0)),
    'outstanding_minor' => (int) ($live['o'] ?? 0),
    'in_flight' => $inFlight,
    'arrears_count' => $arrearsCount,
    'arrears' => $money($arrearsMinor),
    'has_arrears' => $arrearsCount > 0,
]);
