<?php

declare(strict_types=1);

/**
 * POST /notifications/retry_all — requeue EVERY failed message for this SACCO.
 *
 * WHY THIS IS NEEDED.
 * Failures come in floods, not ones and twos. An SMTP password expires, or the SMS
 * account runs out of credit, and every message for the next day dead-letters. That is
 * two hundred rows, and the only way to recover was to click "Retry" two hundred times
 * — while a CSRF bug meant only the FIRST click worked and the rest died with "this
 * form has expired".
 *
 * In practice, nobody recovers those messages. They stay failed forever, and the
 * members they were meant for are simply never told.
 *
 * The cause is almost always ONE thing, fixed ONCE. So the recovery is one click.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\TenantContext;

require_login();
require_permission('notifications.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'notifications.retry_all');
} catch (\RuntimeException $e) {
    flash_set('notifications_error', $e->getMessage());
    redirect_to('/notifications/queue?status=failed');
}

$tenant = TenantContext::current();

// Tenant-scoped, and only rows that are actually failed. A message another SACCO owns
// can never be touched from here, and a message currently in flight is left alone.
//
// scheduled_for = NOW() means the worker picks them up on its very next run rather than
// waiting out a backoff that belonged to the old, now-fixed failure.
$stmt = Database::raw(
    "UPDATE notifications_queue
        SET status = 'pending', attempts = 0, scheduled_for = NOW(),
            last_error = NULL, failed_at = NULL, sent_at = NULL
      WHERE tenant_id = :tid AND status = 'failed'",
    ['tid' => $tenant->id()]
);

$requeued = $stmt->rowCount();

if ($requeued === 0) {
    flash_set('notifications_error', 'There are no failed messages to requeue.');
    redirect_to('/notifications/queue?status=failed');
}

AuditLogger::log('notification.retried_all', 'tenant', $tenant->id(), ['requeued' => $requeued]);

flash_set(
    'notifications_success',
    $requeued . ' message' . ($requeued === 1 ? '' : 's')
    . ' requeued. The worker will attempt delivery on its next run — if the underlying cause is not fixed, they will '
    . 'simply fail again.'
);
redirect_to('/notifications/queue');
