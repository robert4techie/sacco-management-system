<?php

declare(strict_types=1);

/**
 * src/savings/pending_withdrawals.php (GET /savings/pending_withdrawals)
 *
 * The manager's approval queue: withdrawals that were NOT paid out because they
 * exceeded the product threshold, or would have overdrawn the account. No money
 * has moved for any of these — the pending row is a request, not a transaction.
 *
 * Kept as CARDS rather than a table on purpose: each row is a decision, and a
 * decision needs room for the context (who, how much, against what balance, and
 * why it stopped here) plus a rejection reason. Cramming a required text input
 * and two buttons into a table cell makes the most consequential screen in the
 * module the hardest one to use.
 *
 * The balance shown is the balance NOW, not when the request was made — that's
 * the number that matters when deciding, and it's also why an approval can still
 * overdraw: approving is a conscious authorisation to do so (see
 * approve_withdrawal_action.php, which passes allowOverdraw = true).
 *
 * Requires savings.withdraw.approve. The approver may not be the person who
 * requested it; that maker≠checker rule is enforced server-side in the actions,
 * not here.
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
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();
require_permission('savings.withdraw.approve');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

$myUserId = (int) SessionManager::userId();

// LEFT JOIN on users: a member-initiated request (self-service portal) has a
// NULL requested_by, and an INNER JOIN would silently hide those rows from the
// queue — the withdrawals most in need of review would be the ones nobody sees.
$pending = Database::scoped(
    "SELECT pw.uuid, pw.amount_minor, pw.reason_code, pw.note, pw.created_at, pw.requested_by,
            pw.requested_by_member_id,
            sa.account_no, sa.balance_minor, sa.status AS account_status, sa.uuid AS account_uuid,
            m.first_name, m.last_name, m.member_no,
            u.full_name AS requested_by_name
     FROM pending_withdrawals pw
     JOIN savings_accounts sa ON sa.id = pw.account_id
     JOIN members m ON m.id = sa.member_id
     LEFT JOIN users u ON u.id = pw.requested_by
     WHERE pw.status = 'pending' AND pw.{tenant_scope}
     ORDER BY pw.created_at ASC",
    []
)->fetchAll();

$totalPending = 0;
foreach ($pending as $p) {
    $totalPending += (int) $p['amount_minor'];
}

$reasonLabels = [
    'over_threshold' => 'Exceeds approval threshold',
    'would_overdraw' => 'Would overdraw the account',
    'both' => 'Over threshold & would overdraw',
];

$pageTitle = 'Withdrawal approvals';
$activeNavItem = 'savings';
$successMessage = flash_get('savings_success');
$errorMessage = flash_get('savings_error');

// One token per intent per page load, reused across every card: Csrf::token()
// overwrites per intent, so generating inside the loop would leave only the LAST
// card's token valid and every other row would fail the security check.
$approveToken = Csrf::token('savings.approve_withdrawal');
$rejectToken = Csrf::token('savings.reject_withdrawal');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<style>
.pwq { --g900:#1b5e20; --g800:#2e7d32; --g700:#388e3c; --g600:#43a047;
       --p-line:#e2e8f0; --p-muted:#64748b; --p-ink:#0f172a;
       --p-radius:14px; --p-shadow:0 1px 2px rgba(15,23,42,.04),0 4px 16px rgba(15,23,42,.06); }
.pwq-back { display:inline-flex; align-items:center; gap:6px; color:var(--p-muted); text-decoration:none; font-size:.83rem; margin-bottom:14px; }
.pwq-back:hover { color:var(--g800); }
.pwq-back svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }

.pwq-head { background:linear-gradient(135deg,#e65100 0%,#ef6c00 100%); border-radius:var(--p-radius);
            padding:24px 28px; display:flex; align-items:center; justify-content:space-between;
            flex-wrap:wrap; gap:20px; margin-bottom:18px; box-shadow:0 6px 22px rgba(230,81,0,.22); }
.pwq-head h1 { color:#fff; font-size:1.5rem; font-weight:800; margin:0; display:flex; align-items:center; gap:10px; }
.pwq-head h1 svg { width:21px; height:21px; opacity:.9; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.pwq-head p { color:rgba(255,255,255,.85); font-size:.88rem; margin:5px 0 0; }
.pwq-pills { display:flex; gap:10px; flex-wrap:wrap; }
.pwq-pill { background:rgba(255,255,255,.16); border:1px solid rgba(255,255,255,.2); border-radius:11px; padding:9px 16px; text-align:center; min-width:88px; }
.pwq-pill .n { display:block; color:#fff; font-size:1.15rem; font-weight:800; line-height:1.15; }
.pwq-pill .l { display:block; color:rgba(255,255,255,.78); font-size:.66rem; text-transform:uppercase; letter-spacing:.6px; margin-top:3px; }

.pwq-alert { border-radius:10px; padding:12px 15px; font-size:.86rem; margin-bottom:14px; }
.pwq-alert.ok { background:#e8f5e9; border:1px solid #a5d6a7; color:#1b5e20; }
.pwq-alert.err { background:#ffebee; border:1px solid #ef9a9a; color:#b71c1c; }

.pw-card { background:#fff; border:1px solid var(--p-line); border-radius:var(--p-radius); box-shadow:var(--p-shadow); margin-bottom:14px; overflow:hidden; }
.pw-top { display:flex; align-items:flex-start; justify-content:space-between; gap:16px; flex-wrap:wrap; padding:18px 20px; }
.pw-amt { font-size:1.65rem; font-weight:800; color:var(--p-ink); font-variant-numeric:tabular-nums; letter-spacing:-.5px; line-height:1.15; }
.pw-who { font-size:.9rem; color:var(--p-ink); margin-top:6px; font-weight:600; }
.pw-who a { color:var(--g800); text-decoration:none; }
.pw-who a:hover { text-decoration:underline; }
.pw-meta { font-size:.78rem; color:var(--p-muted); margin-top:5px; line-height:1.65; }
.pw-note { margin-top:9px; font-size:.83rem; background:#f8fafb; border-left:3px solid var(--p-line); padding:8px 12px; border-radius:0 7px 7px 0; }

.pw-flags { display:flex; flex-direction:column; align-items:flex-end; gap:7px; }
.rsn { display:inline-block; padding:5px 12px; border-radius:20px; font-size:.68rem; font-weight:800; text-transform:uppercase; letter-spacing:.4px; white-space:nowrap; }
.rsn.over { background:#fff3e0; color:#e65100; }
.rsn.draw { background:#ffebee; color:#c62828; }
.rsn.both { background:#fce4ec; color:#ad1457; }
.src { display:inline-block; padding:4px 10px; border-radius:20px; font-size:.66rem; font-weight:700; background:#e3f2fd; color:#1565c0; white-space:nowrap; }

/* The balance-after preview is the single most decision-relevant number here. */
.pw-impact { display:flex; gap:0; border-top:1px solid var(--p-line); border-bottom:1px solid var(--p-line); background:#f8fafb; }
.imp { flex:1; padding:12px 20px; border-right:1px solid var(--p-line); }
.imp:last-child { border-right:none; }
.imp .l { font-size:.66rem; font-weight:700; color:var(--p-muted); text-transform:uppercase; letter-spacing:.5px; }
.imp .v { font-size:1rem; font-weight:800; color:var(--p-ink); margin-top:4px; font-variant-numeric:tabular-nums; }
.imp .v.neg { color:#c62828; }
.imp .v.ok { color:var(--g800); }
.imp .h { font-size:.68rem; color:var(--p-muted); margin-top:2px; }

.pw-actions { display:flex; gap:11px; align-items:flex-start; flex-wrap:wrap; padding:15px 20px; }
.pw-approve { display:inline-flex; align-items:center; gap:7px; padding:11px 20px; border:none; border-radius:9px; background:var(--g800); color:#fff;
              font-size:.86rem; font-weight:700; font-family:inherit; cursor:pointer; transition:all .16s; white-space:nowrap; }
.pw-approve:hover { background:var(--g900); transform:translateY(-1px); }
.pw-approve svg { width:15px; height:15px; fill:none; stroke:currentColor; stroke-width:2.5; stroke-linecap:round; stroke-linejoin:round; }
.pw-reject-form { flex:1; min-width:260px; display:flex; gap:8px; }
.pw-reject-form input { flex:1; padding:11px 12px; border:1.5px solid #d7e0d8; border-radius:9px; font-size:.86rem; font-family:inherit; }
.pw-reject-form input:focus { outline:none; border-color:#ef9a9a; box-shadow:0 0 0 3px rgba(198,40,40,.1); }
.pw-reject { padding:11px 18px; border:1.5px solid #ef9a9a; border-radius:9px; background:#fff; color:#c62828;
             font-size:.86rem; font-weight:700; font-family:inherit; cursor:pointer; transition:all .16s; white-space:nowrap; }
.pw-reject:hover { background:#ffebee; }

.pw-self { padding:13px 20px; background:#fff8e1; border-top:1px solid #ffe082; font-size:.83rem; color:#7a5c00; display:flex; align-items:center; gap:9px; }
.pw-self svg { width:16px; height:16px; flex-shrink:0; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }

.pwq-empty { background:#fff; border:1px solid var(--p-line); border-radius:var(--p-radius); box-shadow:var(--p-shadow); padding:60px 20px; text-align:center; color:var(--p-muted); }
.pwq-empty svg { width:44px; height:44px; opacity:.3; margin-bottom:13px; fill:none; stroke:currentColor; stroke-width:1.5; }
.pwq-empty p { margin:0 0 4px; font-size:1rem; font-weight:700; color:#475569; }
@media (max-width:760px){ .pwq-head{flex-direction:column;align-items:flex-start;} .pw-impact{flex-direction:column;} .imp{border-right:none;border-bottom:1px solid var(--p-line);} }
</style>

<main class="app-content pwq" id="main-content">

    <a href="/savings/accounts" class="pwq-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to accounts
    </a>

    <div class="pwq-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                Withdrawal approvals
            </h1>
            <p>No money has moved on any of these. It moves only when you approve.</p>
        </div>
        <div class="pwq-pills">
            <div class="pwq-pill"><span class="n"><?= e((string) count($pending)) ?></span><span class="l">Awaiting you</span></div>
            <div class="pwq-pill"><span class="n"><?= e($money($totalPending)) ?></span><span class="l">Total requested</span></div>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="pwq-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="pwq-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <?php if ($pending === []): ?>
        <div class="pwq-empty">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
            <p>Nothing to approve</p>
            <span>No withdrawals are awaiting a decision.</span>
        </div>
    <?php else: ?>
        <?php foreach ($pending as $pw): ?>
            <?php
            $amount = (int) $pw['amount_minor'];
            $balanceNow = (int) $pw['balance_minor'];
            $after = $balanceNow - $amount;
            $wouldOverdraw = $after < 0;

            // Maker ≠ checker: the server enforces this, but showing it here means
            // the manager isn't left clicking a button that was always going to fail.
            $isOwnRequest = $pw['requested_by'] !== null && (int) $pw['requested_by'] === $myUserId;

            $fromPortal = $pw['requested_by'] === null && $pw['requested_by_member_id'] !== null;
            $requester = $pw['requested_by_name']
                ?? ($fromPortal ? 'Member (self-service portal)' : '—');

            $rsnClass = $pw['reason_code'] === 'would_overdraw' ? 'draw'
                : ($pw['reason_code'] === 'both' ? 'both' : 'over');
            ?>
            <div class="pw-card">
                <div class="pw-top">
                    <div>
                        <div class="pw-amt"><?= e($money($amount)) ?></div>
                        <div class="pw-who">
                            <?= e($pw['first_name'] . ' ' . $pw['last_name']) ?>
                            <span style="color:var(--p-muted); font-weight:500;">(<?= e($pw['member_no']) ?>)</span>
                            ·
                            <a href="/savings/view?uuid=<?= e($pw['account_uuid']) ?>"><?= e($pw['account_no']) ?></a>
                        </div>
                        <div class="pw-meta">
                            Requested by <strong><?= e($requester) ?></strong>
                            · <?= e(date('d M Y, H:i', strtotime((string) $pw['created_at']))) ?>
                            <?php if ($pw['account_status'] !== 'active'): ?>
                                · <strong style="color:#e65100;">account is <?= e((string) $pw['account_status']) ?></strong>
                            <?php endif; ?>
                        </div>
                        <?php if ($pw['note'] !== null && $pw['note'] !== ''): ?>
                            <div class="pw-note"><?= e((string) $pw['note']) ?></div>
                        <?php endif; ?>
                    </div>

                    <div class="pw-flags">
                        <span class="rsn <?= e($rsnClass) ?>"><?= e($reasonLabels[$pw['reason_code']] ?? (string) $pw['reason_code']) ?></span>
                        <?php if ($fromPortal): ?>
                            <span class="src">Member portal</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="pw-impact">
                    <div class="imp">
                        <div class="l">Balance now</div>
                        <div class="v"><?= e($money($balanceNow)) ?></div>
                    </div>
                    <div class="imp">
                        <div class="l">Withdrawing</div>
                        <div class="v">− <?= e($money($amount)) ?></div>
                    </div>
                    <div class="imp">
                        <div class="l">Balance if approved</div>
                        <div class="v <?= $wouldOverdraw ? 'neg' : 'ok' ?>"><?= e($money($after)) ?></div>
                        <?php if ($wouldOverdraw): ?>
                            <div class="h">Approving overdraws this account</div>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($isOwnRequest): ?>
                    <div class="pw-self">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        <span>You requested this withdrawal, so you can't decide it yourself. Another manager must review it.</span>
                    </div>
                <?php else: ?>
                    <div class="pw-actions">
                        <form method="POST" action="/savings/approve_withdrawal" data-guard-resubmit>
                            <input type="hidden" name="_csrf_token" value="<?= e($approveToken) ?>">
                            <input type="hidden" name="uuid" value="<?= e($pw['uuid']) ?>">
                            <button type="submit" class="pw-approve" data-loading-text="Paying out…">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                                Approve &amp; pay out
                            </button>
                        </form>

                        <form method="POST" action="/savings/reject_withdrawal" class="pw-reject-form" data-guard-resubmit>
                            <input type="hidden" name="_csrf_token" value="<?= e($rejectToken) ?>">
                            <input type="hidden" name="uuid" value="<?= e($pw['uuid']) ?>">
                            <input type="text" name="decision_note" maxlength="255" required
                                   placeholder="Reason for rejection (required — the member will be told)" autocomplete="off">
                            <button type="submit" class="pw-reject">Reject</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
