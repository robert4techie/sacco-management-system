<?php

declare(strict_types=1);

/**
 * src/savings/view.php (GET /savings/view?uuid={account_uuid})
 *
 * A single savings account: balance, statement, and — for staff with the right
 * permission — deposit and withdrawal forms.
 *
 * Transacting is only offered when the account is ACTIVE. A dormant or closed
 * account shows a banner explaining why the forms are gone, and (for a manager)
 * a Reactivate button. Hiding the forms is a courtesy, not the control: the
 * server refuses these movements in SavingsService regardless of what the page
 * renders.
 *
 * The withdrawal form warns that large or overdrawing withdrawals go to a
 * manager. The real decision is made server-side against a row-locked balance
 * in withdraw_action.php — this is only to set expectations.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\Database;
use App\Core\Money;
use App\Core\Paginator;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\Uuid;

require_login();
require_permission('savings.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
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
    "SELECT sa.id, sa.uuid, sa.account_no, sa.balance_minor, sa.status, sa.opened_at,
            m.first_name, m.last_name, m.member_no, m.uuid AS member_uuid,
            sp.name AS product_name, sp.withdrawal_approval_threshold_minor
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

$accountId = (int) $account['id'];
$balance = (int) $account['balance_minor'];
$status = (string) $account['status'];
$isActive = $status === 'active';
$isDormant = $status === 'dormant';
$isClosed = $status === 'closed';

$roleId = (int) SessionManager::roleId();
$canDeposit = RoleChecker::hasPermission($roleId, 'savings.deposit');
$canWithdraw = RoleChecker::hasPermission($roleId, 'savings.withdraw.request');
$canReactivate = RoleChecker::hasPermission($roleId, 'savings.reactivate');
$canSeeMember = RoleChecker::hasPermission($roleId, 'members.view');

$threshold = $account['withdrawal_approval_threshold_minor'] !== null
    ? (int) $account['withdrawal_approval_threshold_minor']
    : null;

// Is a withdrawal on this account already waiting on a manager? Worth showing —
// otherwise a cashier re-requests and wonders why nothing happens.
$pendingHere = Database::scoped(
    "SELECT amount_minor, reason_code, created_at
     FROM pending_withdrawals
     WHERE account_id = :aid AND status = 'pending' AND {tenant_scope}
     ORDER BY created_at ASC",
    ['aid' => $accountId]
)->fetchAll();

// Lifetime totals — cheap, and they make the statement legible at a glance.
$totals = Database::scoped(
    "SELECT
        COALESCE(SUM(CASE WHEN type IN ('deposit','interest') THEN amount_minor ELSE 0 END), 0) AS credits,
        COALESCE(SUM(CASE WHEN type IN ('withdrawal','fee')   THEN amount_minor ELSE 0 END), 0) AS debits,
        COUNT(*) AS txns
     FROM savings_transactions
     WHERE account_id = :aid AND {tenant_scope}",
    ['aid' => $accountId]
)->fetch();

$txnCount = (int) ($totals['txns'] ?? 0);
$paginator = Paginator::fromRequest($txnCount, 15);

// performed_by is NOT NULL in schema, so an INNER JOIN here cannot hide rows.
$transactions = Database::scoped(
    "SELECT t.uuid, t.type, t.amount_minor, t.balance_after_minor, t.reference, t.created_at,
            u.full_name AS performed_by_name
     FROM savings_transactions t
     JOIN users u ON u.id = t.performed_by
     WHERE t.account_id = :aid AND t.{tenant_scope}
     ORDER BY t.created_at DESC, t.id DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    ['aid' => $accountId]
)->fetchAll();

$reasonLabels = [
    'over_threshold' => 'Exceeds approval threshold',
    'would_overdraw' => 'Would overdraw the account',
    'both' => 'Over threshold & would overdraw',
];

$pageTitle = 'Account ' . $account['account_no'];
$activeNavItem = 'savings';
$successMessage = flash_get('savings_success');
$errorMessage = flash_get('savings_error');
$pendingInfo = flash_get('savings_pending');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<style>
.sv { --g900:#1b5e20; --g800:#2e7d32; --g700:#388e3c; --g600:#43a047; --g100:#e8f5e9;
      --v-line:#e2e8f0; --v-muted:#64748b; --v-ink:#0f172a;
      --v-radius:14px; --v-shadow:0 1px 2px rgba(15,23,42,.04),0 4px 16px rgba(15,23,42,.06); }
.sv-back { display:inline-flex; align-items:center; gap:6px; color:var(--v-muted); text-decoration:none; font-size:.83rem; margin-bottom:14px; }
.sv-back:hover { color:var(--g800); }
.sv-back svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }

.sv-hero { background:linear-gradient(135deg,var(--g900) 0%,var(--g700) 100%); border-radius:var(--v-radius);
           padding:26px 28px; margin-bottom:16px; box-shadow:0 6px 22px rgba(27,94,32,.22);
           display:flex; align-items:center; justify-content:space-between; gap:20px; flex-wrap:wrap; }
.sv-hero.dormant { background:linear-gradient(135deg,#7a5c00 0%,#a67c00 100%); box-shadow:0 6px 22px rgba(122,92,0,.22); }
.sv-hero.closed  { background:linear-gradient(135deg,#37474f 0%,#546e7a 100%); box-shadow:0 6px 22px rgba(55,71,79,.22); }
.sv-hid h1 { color:#fff; font-size:1.5rem; font-weight:800; margin:0 0 4px; font-variant-numeric:tabular-nums; }
.sv-hid .sub { color:rgba(255,255,255,.82); font-size:.88rem; }
.sv-hid .sub a { color:#fff; text-decoration:underline; }
.sv-hid .chips { margin-top:9px; display:flex; gap:6px; flex-wrap:wrap; }
.sv-bal { text-align:right; }
.sv-bal .l { color:rgba(255,255,255,.75); font-size:.68rem; text-transform:uppercase; letter-spacing:.7px; font-weight:700; }
.sv-bal .v { color:#fff; font-size:2rem; font-weight:800; font-variant-numeric:tabular-nums; letter-spacing:-.5px; line-height:1.2; }

.chip { display:inline-block; padding:4px 11px; border-radius:20px; font-size:.66rem; font-weight:800; text-transform:uppercase; letter-spacing:.4px;
        background:rgba(255,255,255,.18); color:#fff; }

.sv-banner { border-radius:12px; padding:14px 17px; margin-bottom:16px; display:flex; align-items:center; gap:13px; flex-wrap:wrap; }
.sv-banner svg { width:19px; height:19px; flex-shrink:0; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.sv-banner .txt { flex:1; min-width:220px; font-size:.87rem; }
.sv-banner .txt strong { display:block; margin-bottom:2px; }
.sv-banner.dorm { background:#fff8e1; border:1px solid #ffe082; color:#7a5c00; }
.sv-banner.clsd { background:#eceff1; border:1px solid #cfd8dc; color:#37474f; }

.sv-react { display:inline-flex; align-items:center; gap:7px; padding:9px 16px; border:none; border-radius:9px; background:var(--g800); color:#fff;
            font-size:.83rem; font-weight:700; font-family:inherit; cursor:pointer; transition:all .16s; }
.sv-react:hover { background:var(--g900); transform:translateY(-1px); }
.sv-react svg { width:14px; height:14px; }

.sv-alert { border-radius:10px; padding:12px 15px; font-size:.86rem; margin-bottom:14px; }
.sv-alert.ok { background:#e8f5e9; border:1px solid #a5d6a7; color:#1b5e20; }
.sv-alert.err { background:#ffebee; border:1px solid #ef9a9a; color:#b71c1c; }
.sv-alert.info { background:#e3f2fd; border:1px solid #90caf9; color:#0d47a1; }

.sv-snap { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:13px; margin-bottom:16px; }
.sn { background:#fff; border:1px solid var(--v-line); border-radius:var(--v-radius); padding:15px 17px; box-shadow:var(--v-shadow); position:relative; overflow:hidden; }
.sn::before { content:""; position:absolute; left:0; top:0; bottom:0; width:3px; background:var(--g600); }
.sn.out::before { background:#e53935; }
.sn .l { font-size:11.5px; font-weight:700; color:var(--v-muted); text-transform:uppercase; letter-spacing:.5px; }
.sn .v { font-size:18px; font-weight:800; color:var(--v-ink); margin-top:6px; font-variant-numeric:tabular-nums; letter-spacing:-.3px; }

.sv-forms { display:grid; grid-template-columns:repeat(auto-fit,minmax(290px,1fr)); gap:14px; margin-bottom:18px; }
.sv-form { background:#fff; border:1px solid var(--v-line); border-radius:var(--v-radius); box-shadow:var(--v-shadow); overflow:hidden; }
.sv-form-head { display:flex; align-items:center; gap:9px; padding:14px 18px; border-bottom:1px solid var(--v-line); background:#f8fafb; }
.sv-form-head svg { width:16px; height:16px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.sv-form-head h2 { margin:0; font-size:.92rem; font-weight:700; color:var(--v-ink); }
.sv-form.dep .sv-form-head svg { color:var(--g700); }
.sv-form.wdr .sv-form-head svg { color:#e65100; }
.sv-form-body { padding:17px 18px; }
.fld { margin-bottom:13px; }
.fld label { display:block; font-size:.78rem; font-weight:700; color:#475569; margin-bottom:5px; }
.fld input { width:100%; padding:10px 12px; border:1.5px solid #d7e0d8; border-radius:9px; font-size:.9rem; font-family:inherit; }
.fld input:focus { outline:none; border-color:var(--g600); box-shadow:0 0 0 3px rgba(67,160,71,.13); }
.fld .amt { font-size:1.05rem; font-weight:700; font-variant-numeric:tabular-nums; }
.sv-submit { width:100%; padding:11px; border:none; border-radius:9px; font-size:.88rem; font-weight:700; font-family:inherit; cursor:pointer; color:#fff; transition:all .16s; }
.sv-submit.dep { background:var(--g800); } .sv-submit.dep:hover { background:var(--g900); }
.sv-submit.wdr { background:#ef6c00; } .sv-submit.wdr:hover { background:#e65100; }
.sv-note { font-size:.74rem; color:var(--v-muted); margin:9px 0 0; line-height:1.45; }

.sv-card { background:#fff; border:1px solid var(--v-line); border-radius:var(--v-radius); box-shadow:var(--v-shadow); overflow:hidden; }
.sv-card-head { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; padding:14px 18px; border-bottom:1px solid var(--v-line); background:#f8fafb; }
.sv-card-head .ttl { display:flex; align-items:center; gap:9px; }
.sv-card-head svg { width:16px; height:16px; color:var(--g700); fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.sv-card-head h2 { margin:0; font-size:.92rem; font-weight:700; color:var(--v-ink); }
.sv-exports { display:flex; gap:8px; flex-wrap:wrap; }
.xbtn { display:inline-flex; align-items:center; gap:6px; padding:7px 13px; border-radius:8px; font-size:.78rem; font-weight:600; text-decoration:none; transition:all .16s; }
.xbtn svg { width:13px; height:13px; }
.xbtn.csv { background:var(--g800); color:#fff; } .xbtn.csv:hover { background:var(--g900); }
.xbtn.pdf { background:#c62828; color:#fff; } .xbtn.pdf:hover { background:#a52020; }

.sv-wrap { overflow-x:auto; }
.sv-table { width:100%; border-collapse:collapse; }
.sv-table th { text-align:left; padding:11px 16px; font-size:.72rem; font-weight:700; color:var(--v-muted); text-transform:uppercase;
               letter-spacing:.5px; background:#f8fafb; border-bottom:1px solid var(--v-line); white-space:nowrap; }
.sv-table td { padding:11px 16px; font-size:.86rem; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
.sv-table tbody tr:last-child td { border-bottom:none; }
.sv-table tbody tr:hover { background:#f8fbf9; }
.sv-table .num { text-align:right; font-variant-numeric:tabular-nums; font-weight:700; }
.cr { color:var(--g800); } .dr { color:#c62828; }
.tb { display:inline-block; padding:3px 9px; border-radius:20px; font-size:.66rem; font-weight:800; text-transform:uppercase; letter-spacing:.3px; }
.tb.deposit { background:#e8f5e9; color:#2e7d32; }
.tb.withdrawal { background:#ffebee; color:#c62828; }
.tb.interest { background:#e3f2fd; color:#1565c0; }
.tb.fee { background:#fff3e0; color:#e65100; }
.sv-muted { color:var(--v-muted); font-size:.78rem; }

.sv-pager { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; padding:14px 18px; border-top:1px solid var(--v-line); }
.sv-pager-info { font-size:.8rem; color:var(--v-muted); }
.sv-pages { display:flex; gap:5px; }
.sv-page { min-width:32px; height:32px; padding:0 8px; border:1.5px solid #d7e0d8; border-radius:7px; background:#fff; font-size:.82rem;
           font-weight:600; color:#475569; display:inline-flex; align-items:center; justify-content:center; text-decoration:none; transition:all .16s; }
.sv-page:hover { border-color:var(--g600); background:var(--g100); color:var(--g800); }
.sv-page.active { background:var(--g700); border-color:var(--g700); color:#fff; }
.sv-page.disabled { opacity:.38; pointer-events:none; }
.sv-empty { padding:46px 20px; text-align:center; color:var(--v-muted); }
.sv-empty p { margin:0 0 4px; font-size:.95rem; font-weight:600; color:#475569; }
.pw-row { display:flex; align-items:center; gap:10px; padding:9px 0; border-bottom:1px dashed #ffe082; font-size:.84rem; }
.pw-row:last-child { border-bottom:none; }
@media (max-width:760px){ .sv-hero{flex-direction:column;align-items:flex-start;} .sv-bal{text-align:left;} }
</style>

<main class="app-content sv" id="main-content">

    <a href="/savings/accounts" class="sv-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to accounts
    </a>

    <div class="sv-hero <?= $isDormant ? 'dormant' : ($isClosed ? 'closed' : '') ?>">
        <div class="sv-hid">
            <h1><?= e($account['account_no']) ?></h1>
            <div class="sub">
                <?php if ($canSeeMember): ?>
                    <a href="/members/view?uuid=<?= e($account['member_uuid']) ?>"><?= e($account['first_name'] . ' ' . $account['last_name']) ?></a>
                <?php else: ?>
                    <?= e($account['first_name'] . ' ' . $account['last_name']) ?>
                <?php endif; ?>
                (<?= e($account['member_no']) ?>) · <?= e($account['product_name']) ?>
            </div>
            <div class="chips">
                <span class="chip"><?= e(ucfirst($status)) ?></span>
                <span class="chip">Opened <?= e(date('M Y', strtotime((string) $account['opened_at']))) ?></span>
            </div>
        </div>
        <div class="sv-bal">
            <div class="l">Current balance</div>
            <div class="v"><?= e($money($balance)) ?></div>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="sv-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($pendingInfo !== null): ?><div class="sv-alert info"><?= e($pendingInfo) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="sv-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <!-- Why can't I transact? -->
    <?php if ($isDormant): ?>
        <div class="sv-banner dorm">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            <div class="txt">
                <strong>This account is dormant</strong>
                Deposits and withdrawals are blocked until a manager reactivates it. The balance and statement below are unaffected, and interest still accrues.
            </div>
            <?php if ($canReactivate): ?>
                <form method="POST" action="/savings/reactivate">
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('savings.reactivate')) ?>">
                    <input type="hidden" name="account_uuid" value="<?= e($account['uuid']) ?>">
                    <button type="submit" class="sv-react">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                        Reactivate account
                    </button>
                </form>
            <?php else: ?>
                <span class="sv-muted">A manager must reactivate it.</span>
            <?php endif; ?>
        </div>
    <?php elseif ($isClosed): ?>
        <div class="sv-banner clsd">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
            <div class="txt">
                <strong>This account is closed</strong>
                No further transactions can be recorded. The statement below is kept for the record.
            </div>
        </div>
    <?php endif; ?>

    <!-- Withdrawals already waiting on a manager -->
    <?php if ($pendingHere !== []): ?>
        <div class="sv-banner dorm">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            <div class="txt">
                <strong><?= e((string) count($pendingHere)) ?> withdrawal<?= count($pendingHere) === 1 ? '' : 's' ?> awaiting manager approval</strong>
                <?php foreach ($pendingHere as $pw): ?>
                    <div class="pw-row">
                        <strong><?= e($money((int) $pw['amount_minor'])) ?></strong>
                        <span><?= e($reasonLabels[$pw['reason_code']] ?? (string) $pw['reason_code']) ?></span>
                        <span class="sv-muted">· <?= e(date('d M Y H:i', strtotime((string) $pw['created_at']))) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Snapshot -->
    <div class="sv-snap">
        <div class="sn"><div class="l">Total in</div><div class="v"><?= e($money((int) $totals['credits'])) ?></div></div>
        <div class="sn out"><div class="l">Total out</div><div class="v"><?= e($money((int) $totals['debits'])) ?></div></div>
        <div class="sn"><div class="l">Transactions</div><div class="v"><?= e((string) $txnCount) ?></div></div>
        <?php if ($threshold !== null): ?>
            <div class="sn"><div class="l">Approval above</div><div class="v"><?= e($money($threshold)) ?></div></div>
        <?php endif; ?>
    </div>

    <!-- Transact: only when the account is genuinely open for business. -->
    <?php if ($isActive && ($canDeposit || $canWithdraw)): ?>
        <div class="sv-forms">
            <?php if ($canDeposit): ?>
                <div class="sv-form dep">
                    <div class="sv-form-head">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><polyline points="19 12 12 19 5 12"/></svg>
                        <h2>Record deposit</h2>
                    </div>
                    <div class="sv-form-body">
                        <form method="POST" action="/savings/deposit" data-guard-resubmit>
                            <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('savings.deposit')) ?>">
                            <input type="hidden" name="account_uuid" value="<?= e($account['uuid']) ?>">
                            <!-- One key per rendered form: a double-submit replays the same key and
                                 is refused, while a genuine retry after a failure gets a fresh page. -->
                            <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                            <div class="fld">
                                <label for="dep-amt">Amount (<?= e($currency) ?>)</label>
                                <input class="amt" type="text" id="dep-amt" name="amount" inputmode="decimal" placeholder="0.00" required autocomplete="off">
                            </div>
                            <div class="fld">
                                <label for="dep-ref">Reference (optional)</label>
                                <input type="text" id="dep-ref" name="reference" maxlength="100" placeholder="Receipt no, cash, etc." autocomplete="off">
                            </div>
                            <button type="submit" class="sv-submit dep" data-loading-text="Posting…">Deposit</button>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($canWithdraw): ?>
                <div class="sv-form wdr">
                    <div class="sv-form-head">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="19" x2="12" y2="5"/><polyline points="5 12 12 5 19 12"/></svg>
                        <h2>Record withdrawal</h2>
                    </div>
                    <div class="sv-form-body">
                        <form method="POST" action="/savings/withdraw" data-guard-resubmit>
                            <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('savings.withdraw')) ?>">
                            <input type="hidden" name="account_uuid" value="<?= e($account['uuid']) ?>">
                            <input type="hidden" name="idempotency_key" value="<?= e(Uuid::v4()) ?>">
                            <div class="fld">
                                <label for="wdr-amt">Amount (<?= e($currency) ?>)</label>
                                <input class="amt" type="text" id="wdr-amt" name="amount" inputmode="decimal" placeholder="0.00" required autocomplete="off">
                            </div>
                            <div class="fld">
                                <label for="wdr-note">Reason / note (optional)</label>
                                <input type="text" id="wdr-note" name="note" maxlength="255" autocomplete="off">
                            </div>
                            <button type="submit" class="sv-submit wdr" data-loading-text="Processing…">Withdraw</button>
                            <p class="sv-note">
                                Withdrawals above <?= $threshold !== null ? e($money($threshold)) : 'the product threshold' ?>,
                                or any that would take the balance below zero, are sent to a manager for approval instead of paying out.
                            </p>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- Statement -->
    <div class="sv-card">
        <div class="sv-card-head">
            <div class="ttl">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="16" y2="17"/></svg>
                <h2>Statement</h2>
            </div>
            <?php if ($txnCount > 0): ?>
                <div class="sv-exports">
                    <a class="xbtn csv" href="/savings/statement_export?uuid=<?= e($account['uuid']) ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        CSV
                    </a>
                    <?php if ($canSeeMember): ?>
                        <a class="xbtn pdf" href="/documents/statement?member=<?= e($account['member_uuid']) ?>">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                            PDF
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($transactions === []): ?>
            <div class="sv-empty">
                <p>No transactions yet</p>
                <span>Deposits and withdrawals will appear here.</span>
            </div>
        <?php else: ?>
            <div class="sv-wrap">
                <table class="sv-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Reference</th>
                            <th style="text-align:right">Amount</th>
                            <th style="text-align:right">Balance after</th>
                            <th>Recorded by</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transactions as $t): ?>
                            <?php $isCredit = in_array($t['type'], ['deposit', 'interest'], true); ?>
                            <tr>
                                <td class="sv-muted"><?= e(date('d M Y H:i', strtotime((string) $t['created_at']))) ?></td>
                                <td><span class="tb <?= e((string) $t['type']) ?>"><?= e((string) $t['type']) ?></span></td>
                                <td class="sv-muted"><?= e($t['reference'] ?? '—') ?></td>
                                <td class="num <?= $isCredit ? 'cr' : 'dr' ?>">
                                    <?= $isCredit ? '+' : '−' ?><?= e($money((int) $t['amount_minor'])) ?>
                                </td>
                                <td class="num" style="font-weight:600;"><?= e($money((int) $t['balance_after_minor'])) ?></td>
                                <td class="sv-muted"><?= e((string) $t['performed_by_name']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($paginator->totalPages() > 1): ?>
                <div class="sv-pager">
                    <span class="sv-pager-info">
                        Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?>
                        · <?= e((string) $txnCount) ?> transaction<?= $txnCount === 1 ? '' : 's' ?>
                    </span>
                    <div class="sv-pages">
                        <?php
                        $cur = $paginator->currentPage();
                        $last = $paginator->totalPages();
                        $base = '?uuid=' . urlencode((string) $account['uuid']) . '&page=';
                        ?>
                        <a class="sv-page <?= $paginator->hasPrevious() ? '' : 'disabled' ?>"
                           href="<?= e($base . max(1, $cur - 1)) ?>" aria-label="Previous page">&lsaquo;</a>
                        <?php
                        $from = max(1, $cur - 2);
                        $to = min($last, $from + 4);
                        $from = max(1, $to - 4);
                        for ($p = $from; $p <= $to; $p++):
                        ?>
                            <a class="sv-page <?= $p === $cur ? 'active' : '' ?>" href="<?= e($base . $p) ?>"><?= e((string) $p) ?></a>
                        <?php endfor; ?>
                        <a class="sv-page <?= $paginator->hasNext() ? '' : 'disabled' ?>"
                           href="<?= e($base . min($last, $cur + 1)) ?>" aria-label="Next page">&rsaquo;</a>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
