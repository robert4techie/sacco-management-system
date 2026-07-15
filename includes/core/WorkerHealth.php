<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Is the background worker actually alive?
 *
 * Every notification this SACCO sends is queued and delivered later by
 * cron/process_notifications.php. If that cron job was never set up — or the host
 * silently disabled it, which cPanel providers do when an account goes over quota —
 * then not one message is ever delivered.
 *
 * And nothing says so. The queue simply shows a growing "pending" count, which is
 * exactly what a healthy, busy queue looks like. The SACCO would only find out when a
 * member asked why they were never told about a withdrawal from their own account.
 *
 * A queue nobody drains is worse than no queue at all: it accepts the work, reports
 * success, and delivers nothing.
 */
final class WorkerHealth
{
    public const NOTIFICATIONS = 'notifications';

    /** Beyond this, the worker is considered dead rather than merely late. */
    private const STALE_AFTER_MINUTES = 30;

    /**
     * Called by the worker itself, at the end of every run.
     */
    public static function beat(string $name, string $result = ''): void
    {
        Database::raw(
            'INSERT INTO worker_heartbeats (name, last_run_at, last_result, runs_total)
             VALUES (:name, NOW(), :result, 1)
             ON DUPLICATE KEY UPDATE
                last_run_at = NOW(),
                last_result = VALUES(last_result),
                runs_total = runs_total + 1',
            ['name' => $name, 'result' => mb_substr($result, 0, 255)]
        );
    }

    /**
     * @return array{ever_ran: bool, alive: bool, minutes_ago: int|null, last_run: string|null, last_result: string|null, runs_total: int}
     */
    public static function status(string $name): array
    {
        // UNIX_TIMESTAMP, computed by MySQL. Never parse a MySQL datetime with PHP's
        // clock: in production PHP runs on Africa/Kampala while the database is on UTC,
        // and the three-hour skew would make a dead worker look alive (or a healthy one
        // look three hours stale). Same bug that once broke session revocation.
        $row = Database::raw(
            'SELECT last_run_at, last_result, runs_total,
                    TIMESTAMPDIFF(MINUTE, last_run_at, NOW()) AS minutes_ago
             FROM worker_heartbeats WHERE name = :name',
            ['name' => $name]
        )->fetch();

        if ($row === false) {
            return [
                'ever_ran' => false,
                'alive' => false,
                'minutes_ago' => null,
                'last_run' => null,
                'last_result' => null,
                'runs_total' => 0,
            ];
        }

        $minutesAgo = (int) $row['minutes_ago'];

        return [
            'ever_ran' => true,
            'alive' => $minutesAgo <= self::STALE_AFTER_MINUTES,
            'minutes_ago' => $minutesAgo,
            'last_run' => (string) $row['last_run_at'],
            'last_result' => $row['last_result'] !== null ? (string) $row['last_result'] : null,
            'runs_total' => (int) $row['runs_total'],
        ];
    }

    /**
     * Turn minutes into something a human reads without doing arithmetic.
     */
    public static function humanAge(int $minutes): string
    {
        if ($minutes < 1) {
            return 'less than a minute ago';
        }
        if ($minutes < 60) {
            return $minutes . ' minute' . ($minutes === 1 ? '' : 's') . ' ago';
        }

        $hours = intdiv($minutes, 60);
        if ($hours < 24) {
            return $hours . ' hour' . ($hours === 1 ? '' : 's') . ' ago';
        }

        $days = intdiv($hours, 24);

        return $days . ' day' . ($days === 1 ? '' : 's') . ' ago';
    }
}
