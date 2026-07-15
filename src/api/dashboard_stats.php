<?php

declare(strict_types=1);

/**
 * src/api/dashboard_stats.php  (GET /api/dashboard_stats)
 *
 * Returns the signed-in user's dashboard payload as JSON: headline stats,
 * pending-work counts, and the datasets for the four charts. The dashboard page
 * paints skeletons immediately and then fills them from this endpoint, so a
 * slow aggregate query never blocks first paint.
 *
 * The payload is shaped by ROLE — a cashier gets today's till activity, a loan
 * officer gets the lending pipeline, an accountant gets the financial position,
 * and admin/manager get the full overview. Every figure is additionally gated
 * by the caller's permissions, so this endpoint can never leak a number the
 * user isn't allowed to see elsewhere in the app.
 *
 * All money is returned BOTH as minor units (for maths) and as a formatted
 * string (for display), so the client never has to know about currency scale.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$roleId = (int) SessionManager::roleId();
$roleName = (string) ($currentUser['role_name'] ?? '');

$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');

/** Format minor units for display. */
$fmt = static fn (int $minor): string => Money::fromMinorUnits($minor, $currency, $decimals)->format();

/** Shorthand: can the caller see this? */
$can = static fn (string $perm): bool => RoleChecker::hasPermission($roleId, $perm);

/** Money stat helper — returns both raw and formatted. */
$moneyStat = static fn (int $minor): array => ['minor' => $minor, 'display' => $fmt($minor)];

/** Single scalar from a scoped query. */
$scalar = static function (string $sql, array $params = []): int {
    $row = Database::scoped($sql, $params)->fetch();
    if ($row === false) {
        return 0;
    }
    $value = reset($row);
    return (int) $value;
};

try {
    $stats = [];
    $charts = [];
    $queues = [];

    // ── Headline stats (permission-gated) ──────────────────────────────
    if ($can('members.view')) {
        $stats['members_total'] = ['label' => 'Total members', 'value' => $scalar(
            'SELECT COUNT(*) FROM members WHERE {tenant_scope}'
        ), 'icon' => 'users'];
        $stats['members_active'] = ['label' => 'Active members', 'value' => $scalar(
            "SELECT COUNT(*) FROM members WHERE status = 'active' AND {tenant_scope}"
        ), 'icon' => 'users'];
    }

    if ($can('savings.view')) {
        $stats['savings_balance'] = [
            'label' => 'Total savings',
            'money' => $moneyStat($scalar(
                'SELECT COALESCE(SUM(balance_minor),0) FROM savings_accounts WHERE {tenant_scope}'
            )),
            'icon' => 'piggy',
        ];
    }

    if ($can('loans.view')) {
        $stats['loans_active'] = ['label' => 'Active loans', 'value' => $scalar(
            "SELECT COUNT(*) FROM loans WHERE status IN ('active','disbursed') AND {tenant_scope}"
        ), 'icon' => 'loan'];
        $stats['loans_outstanding'] = [
            'label' => 'Loan portfolio',
            'money' => $moneyStat($scalar(
                "SELECT COALESCE(SUM(outstanding_minor),0) FROM loans
                 WHERE status IN ('active','disbursed') AND {tenant_scope}"
            )),
            'icon' => 'chart',
        ];
    }

    // ── Role-flavoured stats ───────────────────────────────────────────
    // Cashier: today's till activity.
    if ($roleName === 'cashier' || $can('savings.deposit')) {
        $stats['today_deposits'] = [
            'label' => "Today's deposits",
            'money' => $moneyStat($scalar(
                "SELECT COALESCE(SUM(amount_minor),0) FROM savings_transactions
                 WHERE type = 'deposit' AND DATE(created_at) = CURDATE() AND {tenant_scope}"
            )),
            'icon' => 'income',
        ];
        $stats['today_withdrawals'] = [
            'label' => "Today's withdrawals",
            'money' => $moneyStat($scalar(
                "SELECT COALESCE(SUM(amount_minor),0) FROM savings_transactions
                 WHERE type = 'withdrawal' AND DATE(created_at) = CURDATE() AND {tenant_scope}"
            )),
            'icon' => 'transfer',
        ];
    }

    // Repayments collected this month (loan officers, managers, accountants).
    if ($can('repayments.view') || $can('loans.view')) {
        $stats['repayments_month'] = [
            'label' => 'Repayments this month',
            'money' => $moneyStat($scalar(
                "SELECT COALESCE(SUM(amount_paid_minor),0) FROM loan_repayments
                 WHERE YEAR(paid_at) = YEAR(CURDATE()) AND MONTH(paid_at) = MONTH(CURDATE())
                   AND {tenant_scope}"
            )),
            'icon' => 'transfer',
        ];
    }

    // Accountant: expenses this month.
    if ($can('expenses.view')) {
        $stats['expenses_month'] = [
            'label' => 'Expenses this month',
            'money' => $moneyStat($scalar(
                "SELECT COALESCE(SUM(amount_minor),0) FROM expenses
                 WHERE status = 'approved'
                   AND YEAR(incurred_on) = YEAR(CURDATE()) AND MONTH(incurred_on) = MONTH(CURDATE())
                   AND {tenant_scope}"
            )),
            'icon' => 'receipt',
        ];
    }

    // ── Pending work queues (actionable — this is what people log in for) ──
    if ($can('members.approve') || $can('members.view')) {
        $n = $scalar("SELECT COUNT(*) FROM members WHERE status = 'pending_approval' AND {tenant_scope}");
        if ($n > 0) {
            $queues[] = ['label' => 'Members awaiting approval', 'count' => $n, 'href' => '/members/list?status=pending_approval'];
        }
    }
    if ($can('loans.view')) {
        $n = $scalar("SELECT COUNT(*) FROM loans WHERE status = 'pending' AND {tenant_scope}");
        if ($n > 0) {
            $queues[] = ['label' => 'Loan applications pending', 'count' => $n, 'href' => '/loans/list?status=pending'];
        }
        $n = $scalar("SELECT COUNT(*) FROM loans WHERE status = 'approved' AND {tenant_scope}");
        if ($n > 0) {
            $queues[] = ['label' => 'Loans awaiting disbursement', 'count' => $n, 'href' => '/loans/list?status=approved'];
        }
    }
    if ($can('savings.approve') || $can('savings.view')) {
        $n = $scalar("SELECT COUNT(*) FROM pending_withdrawals WHERE status = 'pending' AND {tenant_scope}");
        if ($n > 0) {
            $queues[] = ['label' => 'Withdrawals to approve', 'count' => $n, 'href' => '/savings/pending_withdrawals'];
        }
    }
    if ($can('expenses.view')) {
        $n = $scalar("SELECT COUNT(*) FROM expenses WHERE status = 'pending' AND {tenant_scope}");
        if ($n > 0) {
            $queues[] = ['label' => 'Expenses to approve', 'count' => $n, 'href' => '/expenses/list?status=pending'];
        }
    }

    // ── Chart 1: savings deposits vs withdrawals, last 30 days ─────────
    if ($can('savings.view')) {
        $rows = Database::scoped(
            "SELECT DATE(created_at) AS d,
                    COALESCE(SUM(CASE WHEN type = 'deposit'    THEN amount_minor ELSE 0 END),0) AS dep,
                    COALESCE(SUM(CASE WHEN type = 'withdrawal' THEN amount_minor ELSE 0 END),0) AS wdr
             FROM savings_transactions
             WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) AND {tenant_scope}
             GROUP BY DATE(created_at) ORDER BY d"
        )->fetchAll();

        $byDate = [];
        foreach ($rows as $r) {
            $byDate[(string) $r['d']] = ['dep' => (int) $r['dep'], 'wdr' => (int) $r['wdr']];
        }
        $series = [];
        for ($i = 29; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-{$i} days"));
            $series[] = [
                'date' => $day,
                'label' => date('j M', strtotime($day)),
                'deposits' => (int) ($byDate[$day]['dep'] ?? 0),
                'withdrawals' => (int) ($byDate[$day]['wdr'] ?? 0),
            ];
        }
        $charts['savings_trend'] = ['scale' => 10 ** $decimals, 'currency' => $currency, 'points' => $series];
    }

    // ── Chart 2: loan portfolio by status (donut) ──────────────────────
    if ($can('loans.view')) {
        $rows = Database::scoped(
            'SELECT status, COUNT(*) AS n FROM loans WHERE {tenant_scope} GROUP BY status'
        )->fetchAll();
        $slices = [];
        foreach ($rows as $r) {
            $slices[] = [
                'label' => ucfirst(str_replace('_', ' ', (string) $r['status'])),
                'status' => (string) $r['status'],
                'count' => (int) $r['n'],
            ];
        }
        $charts['loan_status'] = ['slices' => $slices];
    }

    // ── Chart 3: repayments collected, last 6 months (bars) ────────────
    if ($can('repayments.view') || $can('loans.view')) {
        $rows = Database::scoped(
            "SELECT DATE_FORMAT(paid_at, '%Y-%m') AS m, COALESCE(SUM(amount_paid_minor),0) AS total
             FROM loan_repayments
             WHERE paid_at >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 5 MONTH)
               AND {tenant_scope}
             GROUP BY m ORDER BY m"
        )->fetchAll();
        $byMonth = [];
        foreach ($rows as $r) {
            $byMonth[(string) $r['m']] = (int) $r['total'];
        }
        $bars = [];
        for ($i = 5; $i >= 0; $i--) {
            $key = date('Y-m', strtotime("first day of -{$i} month"));
            $bars[] = [
                'month' => $key,
                'label' => date('M', strtotime($key . '-01')),
                'total' => (int) ($byMonth[$key] ?? 0),
            ];
        }
        $charts['repayments'] = ['scale' => 10 ** $decimals, 'currency' => $currency, 'bars' => $bars];
    }

    // ── Chart 4: member growth, cumulative, last 6 months ──────────────
    if ($can('members.view')) {
        $startKey = date('Y-m-01', strtotime('first day of -5 month'));
        $before = $scalar(
            'SELECT COUNT(*) FROM members WHERE created_at < :start AND {tenant_scope}',
            ['start' => $startKey]
        );
        $rows = Database::scoped(
            "SELECT DATE_FORMAT(created_at, '%Y-%m') AS m, COUNT(*) AS n
             FROM members
             WHERE created_at >= :start AND {tenant_scope}
             GROUP BY m ORDER BY m",
            ['start' => $startKey]
        )->fetchAll();
        $byMonth = [];
        foreach ($rows as $r) {
            $byMonth[(string) $r['m']] = (int) $r['n'];
        }
        $points = [];
        $running = $before;
        for ($i = 5; $i >= 0; $i--) {
            $key = date('Y-m', strtotime("first day of -{$i} month"));
            $running += (int) ($byMonth[$key] ?? 0);
            $points[] = [
                'month' => $key,
                'label' => date('M', strtotime($key . '-01')),
                'total' => $running,
            ];
        }
        $charts['member_growth'] = ['points' => $points];
    }

    echo json_encode([
        'ok' => true,
        'role' => $roleName,
        'currency' => $currency,
        'stats' => $stats,
        'queues' => $queues,
        'charts' => $charts,
        'generated_at' => date('c'),
    ], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    \App\Core\Logger::exception($e, ['context' => 'api.dashboard_stats']);
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load dashboard data.']);
}
