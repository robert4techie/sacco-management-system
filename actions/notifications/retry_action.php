<?php

declare(strict_types=1);

/**
 * POST /notifications/retry
 *
 * Requeues a failed (dead-lettered) notification for another set of delivery
 * attempts. Tenant-scoped and permission-gated; the worker picks it up on its
 * next run.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\NotificationService;
use App\Core\TenantContext;

require_login();
require_permission('notifications.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);

// The CSRF intent is SCOPED TO THE MESSAGE.
//
// Every row used to render the SAME one-time token. So the first retry consumed it,
// and every retry after that on the same page failed with "this form has expired" —
// exactly when an admin is working through a list of failures one by one, which is the
// only time anyone ever uses this button.
try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'notifications.retry:' . (string) ($_POST['id'] ?? ''));
} catch (\RuntimeException $e) {
    flash_set('notifications_error', $e->getMessage());
    redirect_to('/notifications/queue?status=failed');
}
if ($id === false || $id <= 0) {
    flash_set('notifications_error', 'Invalid notification.');
    redirect_to('/notifications/queue?status=failed');
}

$tenant = TenantContext::current();

try {
    $requeued = NotificationService::retry($tenant->id(), (int) $id);
} catch (\Throwable $e) {
    \App\Core\Logger::exception($e, ['context' => 'notifications.retry']);
    flash_set('notifications_error', 'Could not requeue the notification.');
    redirect_to('/notifications/queue?status=failed');
}

if ($requeued) {
    AuditLogger::log('notification.retried', 'notification', (int) $id);
    flash_set('notifications_success', 'Notification requeued for delivery.');
} else {
    flash_set('notifications_error', 'That notification could not be requeued (it may no longer be failed).');
}

redirect_to('/notifications/queue?status=failed');
