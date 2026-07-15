<?php

declare(strict_types=1);

/**
 * src/notifications/queue.php (GET /notifications/queue)
 *
 * The delivery outbox.
 *
 * THE MOST IMPORTANT THING ON THIS PAGE IS THE HEALTH BANNER, not the table.
 *
 * Every message this SACCO sends is queued here and delivered later by
 * cron/process_notifications.php. If that cron job was never set up — or the host
 * silently disabled it, which cPanel providers do when an account goes over quota —
 * then NOT ONE MESSAGE is ever delivered, and nothing says so. The queue just shows a
 * growing "pending" count, which is exactly what a healthy, busy queue looks like.
 *
 * A queue nobody drains is worse than no queue at all: it accepts the work, reports
 * success, and delivers nothing. So this page states, in words, whether the worker is
 * alive — and if it is not, it gives the exact cron line to fix it.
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
use App\Core\Paginator;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;
use App\Core\WorkerHealth;

require_login();
require_permission('notifications.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$filter = $_GET['status'] ?? 'all';
if (!in_array($filter, ['all', 'pending', 'sent', 'failed'], true)) {
    $filter = 'all';
}

$where = '{tenant_scope}';
$params = [];
if ($filter !== 'all') {
    $where .= ' AND status = :status';
    $params['status'] = $filter;
}

$totalCount = (int) Database::scoped("SELECT COUNT(*) AS c FROM notifications_queue WHERE {$where}", $params)->fetch()['c'];
$paginator = Paginator::fromRequest($totalCount, 25);

$rows = Database::scoped(
    "SELECT id, channel, recipient, subject, body, status, attempts, last_error,
            scheduled_for, sent_at, failed_at, created_at
     FROM notifications_queue
     WHERE {$where}
     ORDER BY id DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

$counts = ['pending' => 0, 'sent' => 0, 'failed' => 0];
foreach (Database::scoped("SELECT status, COUNT(*) AS c FROM notifications_queue WHERE {tenant_scope} GROUP BY status")->fetchAll() as $c) {
    $counts[$c['status']] = (int) $c['c'];
}

$canManage = RoleChecker::hasPermission((int) SessionManager::roleId(), 'notifications.manage');
$health = WorkerHealth::status(WorkerHealth::NOTIFICATIONS);

$pageTitle = 'Notifications';
$activeNavItem = 'notifications';
$successMessage = flash_get('notifications_success');
$errorMessage = flash_get('notifications_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/notifications.css">

<main class="app-content nq" id="main-content">

    <div class="nq-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                Notifications
            </h1>
            <p>Messages sent to members and staff, delivered in the background.</p>
        </div>
        <div class="nq-pills">
            <div class="nq-pill"><span class="n"><?= e((string) $counts['pending']) ?></span><span class="l">Pending</span></div>
            <div class="nq-pill"><span class="n"><?= e((string) $counts['failed']) ?></span><span class="l">Failed</span></div>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="nq-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="nq-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <!-- ============ IS ANYTHING ACTUALLY SENDING THESE? ============ -->
    <?php if (!$health['ever_ran']): ?>
        <div class="nq-health dead">
            <svg viewBox="0 0 24 24"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            <span>
                <strong>Nothing is being sent. The background worker has never run.</strong><br>
                Every message below is sitting in this queue and will stay there. Members are not being told about
                deposits, withdrawals, or loan decisions — and until now, nothing said so.
                <br><br>
                Set up a cron job in cPanel (Advanced &rarr; Cron Jobs), to run <strong>every 5 minutes</strong>:
                <code>*/5 * * * * /usr/local/bin/php <?= e(dirname(__DIR__, 2)) ?>/cron/process_notifications.php</code>
            </span>
        </div>
    <?php elseif (!$health['alive']): ?>
        <div class="nq-health dead">
            <svg viewBox="0 0 24 24"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            <span>
                <strong>The background worker has stopped.</strong>
                It last ran <?= e(WorkerHealth::humanAge((int) $health['minutes_ago'])) ?>, and it should run every few
                minutes. Nothing has been delivered since then.
                <br><br>
                The cron job has probably been disabled — cPanel hosts do this silently when an account goes over
                quota. Check Advanced &rarr; Cron Jobs.
            </span>
        </div>
    <?php else: ?>
        <div class="nq-health ok">
            <svg viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
            <span>
                <strong>Delivery is running.</strong>
                The worker last ran <?= e(WorkerHealth::humanAge((int) $health['minutes_ago'])) ?><?php if ($health['last_result']): ?>
                    &mdash; <?= e((string) $health['last_result']) ?><?php endif; ?>.
            </span>
        </div>
    <?php endif; ?>

    <div class="nq-card">
        <div class="nq-tools">
            <div class="nq-tl">
                <?php foreach (['all' => 'All', 'pending' => 'Pending', 'sent' => 'Sent', 'failed' => 'Failed'] as $key => $label): ?>
                    <a class="nq-chip <?= $filter === $key ? 'on' : '' ?>" href="?status=<?= e($key) ?>">
                        <?= e($label) ?><?php if ($key !== 'all' && $counts[$key] > 0): ?> (<?= e((string) $counts[$key]) ?>)<?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </div>
            <div class="nq-tr">
                <span class="nq-count"><?= e((string) $totalCount) ?> message<?= $totalCount === 1 ? '' : 's' ?></span>
            </div>
        </div>

        <?php if ($canManage && $counts['failed'] > 0): ?>
            <div class="nq-bulk">
                <svg viewBox="0 0 24 24" style="width:15px;height:15px;fill:none;stroke:currentColor;stroke-width:2.4;flex-shrink:0;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span style="flex:1;">
                    <strong><?= e((string) $counts['failed']) ?> messages gave up after repeated failures.</strong>
                    If the cause is fixed — a corrected SMTP password, an SMS balance topped up — requeue them all at once.
                </span>
                <form method="POST" action="/notifications/retry_all" data-guard-resubmit>
                    <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('notifications.retry_all')) ?>">
                    <button type="submit" class="hbtn hbtn-outline" data-loading-text="Requeueing…">Retry all failed</button>
                </form>
            </div>
        <?php endif; ?>

        <?php if ($rows === []): ?>
            <div class="nq-empty">
                <p>Nothing here</p>
                <span><?= $filter === 'all' ? 'No messages have been queued yet.' : 'No ' . e($filter) . ' messages.' ?></span>
            </div>
        <?php else: ?>
            <div class="nq-wrap">
                <table class="nq-table">
                    <thead>
                        <tr>
                            <th style="width:200px">Recipient</th>
                            <th>Message</th>
                            <th style="width:110px">Status</th>
                            <th style="width:80px;text-align:center;">Tries</th>
                            <?php if ($canManage): ?><th style="width:80px"></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $r): ?>
                            <tr>
                                <td>
                                    <div class="nq-mono" style="color:var(--h-ink);font-weight:600;"><?= e((string) $r['recipient']) ?></div>
                                    <span class="nq-badge <?= e((string) $r['channel']) ?>"><?= e((string) $r['channel']) ?></span>
                                </td>
                                <td>
                                    <div style="font-weight:600;font-size:.86rem;"><?= e((string) ($r['subject'] ?? '—')) ?></div>

                                    <?php if ($r['status'] === 'failed'): ?>
                                        <div class="nq-err">
                                            <strong>Gave up:</strong> <?= e((string) ($r['last_error'] ?? 'Delivery failed')) ?>
                                        </div>
                                        <!-- The body is shown for FAILED messages only. You cannot fix a delivery
                                             you cannot see, and the old page showed the error but never the message,
                                             so nobody could tell what the member had missed. -->
                                        <div class="nq-body"><?= e((string) $r['body']) ?></div>
                                    <?php elseif ($r['status'] === 'sent'): ?>
                                        <div class="nq-sub">Delivered <?= e(date('d M Y, H:i', strtotime((string) $r['sent_at']))) ?></div>
                                    <?php else: ?>
                                        <div class="nq-sub">
                                            <?php if ($r['last_error']): ?>
                                                <span class="nq-err"><?= e((string) $r['last_error']) ?></span> &middot; retrying
                                            <?php else: ?>
                                                Waiting
                                            <?php endif; ?>
                                            <?= e(date('d M Y, H:i', strtotime((string) $r['scheduled_for']))) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="nq-badge <?= e((string) $r['status']) ?>"><?= e((string) $r['status']) ?></span></td>
                                <td style="text-align:center;font-variant-numeric:tabular-nums;"><?= e((string) $r['attempts']) ?></td>
                                <?php if ($canManage): ?>
                                    <td>
                                        <?php if ($r['status'] === 'failed'): ?>
                                            <!-- The CSRF intent is scoped PER MESSAGE. Every row used to share one
                                                 one-time token, so the first retry consumed it and every retry after
                                                 that failed with "this form has expired". -->
                                            <form method="POST" action="/notifications/retry" style="margin:0;">
                                                <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('notifications.retry:' . $r['id'])) ?>">
                                                <input type="hidden" name="id" value="<?= e((string) $r['id']) ?>">
                                                <button type="submit" class="hbtn hbtn-outline" style="padding:6px 12px;font-size:.78rem;">Retry</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="nq-pager">
                <span class="nq-pager-info">Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?></span>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
