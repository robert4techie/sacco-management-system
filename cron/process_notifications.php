<?php

declare(strict_types=1);

/**
 * cron/process_notifications.php
 *
 * Background worker that drains the notifications queue. Processes one batch
 * of due notifications across all tenants, then exits — designed to be run
 * on a cron cadence rather than as a long-lived daemon:
 *
 *     * * * * * php /path/to/cron/process_notifications.php >> /var/log/sacco-notify.log 2>&1
 *
 * Running every minute is plenty: the backoff schedule spaces retries out in
 * minutes and hours, and each run claims its rows atomically, so overlapping
 * runs (or several workers) are safe — no message is sent twice and none is
 * lost if a run dies mid-batch.
 *
 * CLI-only: refuses to run over HTTP.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This worker runs from the command line only.\n");
}

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Logger;
use App\Core\NotificationService;
use App\Core\WorkerHealth;

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();
$dotenv->required(['DB_HOST', 'DB_NAME', 'DB_USER', 'APP_KEY']);

date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'UTC');
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../logs/error.log');
Logger::init(__DIR__ . '/../logs');

// Batch size can be tuned via an env var; default keeps a per-minute run brief.
$batchSize = (int) ($_ENV['NOTIFICATIONS_BATCH_SIZE'] ?? 50);
if ($batchSize < 1) {
    $batchSize = 50;
}

$startedAt = microtime(true);

try {
    $summary = NotificationService::processDueBatch($batchSize);

    // Stamp the heartbeat. Without this, a cron job that was never set up — or that the
    // host silently disabled — means nothing is ever delivered, and NOTHING SAYS SO.
    // The queue page reads this and tells the SACCO plainly whether the worker is alive.
    WorkerHealth::beat(
        WorkerHealth::NOTIFICATIONS,
        sprintf(
            'sent %d, retrying %d, failed %d',
            $summary['sent'] ?? 0,
            $summary['retried'] ?? 0,
            $summary['failed'] ?? 0
        )
    );
} catch (\Throwable $e) {
    Logger::error('Notification worker crashed', ['error' => $e->getMessage()]);
    fwrite(STDERR, 'Notification worker error: ' . $e->getMessage() . "\n");
    exit(1);
}

$elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

printf(
    "[%s] notifications: sent=%d retried=%d failed=%d (%dms)\n",
    date('Y-m-d H:i:s'),
    $summary['sent'],
    $summary['retried'],
    $summary['failed'],
    $elapsedMs
);

exit(0);
