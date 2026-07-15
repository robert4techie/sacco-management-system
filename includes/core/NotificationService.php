<?php

declare(strict_types=1);

namespace App\Core;

/**
 * NotificationService
 *
 * A durable, retrying outbox for notifications. Producers call enqueue() to
 * drop a fully-materialised message (recipient, subject, body) into the
 * queue; a background worker later calls processDueBatch() to deliver it.
 *
 * Why materialise the message at enqueue time? Because the worker runs
 * outside any tenant HTTP context and across all tenants at once — if it had
 * to reconstruct each message it would need to re-enter every tenant's
 * context. Storing the finished recipient/subject/body makes delivery a pure
 * function of the row, so the worker stays simple and tenant-agnostic.
 *
 * Delivery guarantees: at-least-once. Each attempt is "claimed" with an
 * atomic conditional UPDATE (increment attempts + push scheduled_for out by
 * the backoff) BEFORE the send, so overlapping workers can't both grab the
 * same row, and a worker that dies mid-send simply leaves the row to be
 * retried after its backoff — never lost. On success the row is marked sent;
 * after the attempt cap it becomes a 'failed' dead-letter the admin can
 * requeue.
 */
final class NotificationService
{
    /** Give up after this many attempts; the row becomes a dead-letter. */
    public const MAX_ATTEMPTS = 5;

    /**
     * Enqueue a message for background delivery. Returns the queue row id.
     * This is a single cheap INSERT — safe to call right after a committed
     * business write without risking the request.
     */
    public static function enqueue(
        int $tenantId,
        string $channel,
        string $recipient,
        ?string $subject,
        string $body,
        ?int $memberId = null,
        ?int $userId = null,
        ?string $scheduledFor = null
    ): int {
        if (!in_array($channel, ['email', 'sms'], true)) {
            throw new \InvalidArgumentException("Unsupported channel: {$channel}");
        }

        // Use the DATABASE clock for scheduling (NOW()), not PHP's, so the
        // worker's `scheduled_for <= NOW()` comparison is always against a
        // single consistent clock. Mixing a PHP app-timezone timestamp with
        // MySQL's server-timezone NOW() would make freshly-queued rows look
        // hours in the future (or past) and never fire on time.
        $useDbNow = $scheduledFor === null;

        Database::raw(
            'INSERT INTO notifications_queue
                (tenant_id, member_id, user_id, channel, recipient, subject, body, status, scheduled_for)
             VALUES (:tid, :mid, :uid, :channel, :recipient, :subject, :body, :status, '
                . ($useDbNow ? 'NOW()' : ':scheduled') . ')',
            array_merge(
                [
                    'tid' => $tenantId,
                    'mid' => $memberId,
                    'uid' => $userId,
                    'channel' => $channel,
                    'recipient' => $recipient,
                    'subject' => $subject,
                    'body' => $body,
                    'status' => 'pending',
                ],
                $useDbNow ? [] : ['scheduled' => $scheduledFor]
            )
        );

        return (int) Database::connection()->lastInsertId();
    }

    /**
     * Process up to $limit due notifications across all tenants. Returns a
     * summary: ['sent' => int, 'retried' => int, 'failed' => int]. Intended
     * to be called from the CLI worker on a cron cadence.
     */
    public static function processDueBatch(int $limit = 50): array
    {
        $summary = ['sent' => 0, 'retried' => 0, 'failed' => 0];

        // Candidate due rows: pending, scheduled time reached, still under the
        // attempt cap. Deliberately NOT tenant-scoped — the worker is global.
        $candidates = Database::raw(
            "SELECT id FROM notifications_queue
             WHERE status = 'pending' AND scheduled_for <= NOW() AND attempts < :max
             ORDER BY scheduled_for
             LIMIT {$limit}",
            ['max' => self::MAX_ATTEMPTS]
        )->fetchAll();

        foreach ($candidates as $row) {
            $id = (int) $row['id'];
            $outcome = self::attemptOne($id);
            if ($outcome !== null) {
                $summary[$outcome]++;
            }
        }

        return $summary;
    }

    /**
     * Claims and attempts a single notification by id. Returns 'sent',
     * 'retried', 'failed', or null (couldn't claim — another worker took it).
     */
    private static function attemptOne(int $id): ?string
    {
        // Read the row (we need its content and current attempt count).
        $n = Database::raw(
            'SELECT id, channel, recipient, subject, body, attempts FROM notifications_queue WHERE id = :id',
            ['id' => $id]
        )->fetch();
        if ($n === false) {
            return null;
        }

        $attemptNo = (int) $n['attempts'] + 1;

        // Atomic claim: bump attempts and push scheduled_for out by the
        // backoff for THIS attempt, but only if the row is still pending and
        // due. rowCount() === 1 means we own this attempt; 0 means another
        // worker claimed it first.
        $backoffSeconds = self::backoffSeconds($attemptNo);
        $claim = Database::raw(
            "UPDATE notifications_queue
             SET attempts = attempts + 1,
                 scheduled_for = DATE_ADD(NOW(), INTERVAL :backoff SECOND)
             WHERE id = :id AND status = 'pending' AND scheduled_for <= NOW()",
            ['backoff' => $backoffSeconds, 'id' => $id]
        );
        if ($claim->rowCount() !== 1) {
            return null;
        }

        // Attempt delivery. Mailer isolates its own failures and returns a
        // bool; treat a thrown exception the same as a false return.
        $ok = false;
        $error = null;
        try {
            if ($n['channel'] === 'email') {
                $ok = Mailer::send($n['recipient'], '', (string) $n['subject'], (string) $n['body']);
            } else {
                // SMS: subject is not used by SMS; the body is the message.
                $ok = SmsSender::send((string) $n['recipient'], (string) $n['body']);
                if (!$ok) {
                    $error = 'SMS delivery failed or gateway rejected the message';
                }
            }
        } catch (\Throwable $e) {
            $ok = false;
            $error = $e->getMessage();
        }

        if ($ok) {
            Database::raw(
                "UPDATE notifications_queue
                 SET status = 'sent', sent_at = NOW(), last_error = NULL
                 WHERE id = :id",
                ['id' => $id]
            );
            return 'sent';
        }

        // Delivery failed. If we've now hit the cap, dead-letter it;
        // otherwise leave it pending — the claim already scheduled the next
        // attempt via backoff.
        $error = $error ?? 'Delivery failed';
        if ($attemptNo >= self::MAX_ATTEMPTS) {
            Database::raw(
                "UPDATE notifications_queue
                 SET status = 'failed', failed_at = NOW(), last_error = :err
                 WHERE id = :id",
                ['err' => mb_substr($error, 0, 255), 'id' => $id]
            );
            return 'failed';
        }

        Database::raw(
            'UPDATE notifications_queue SET last_error = :err WHERE id = :id',
            ['err' => mb_substr($error, 0, 255), 'id' => $id]
        );
        return 'retried';
    }

    /**
     * Requeues a failed (dead-lettered) notification: back to pending, due
     * now, attempts reset so it gets a fresh set of tries. Tenant-scoped for
     * safety since this is driven from an admin action. Returns true if a row
     * was requeued.
     */
    public static function retry(int $tenantId, int $id): bool
    {
        $stmt = Database::raw(
            "UPDATE notifications_queue
             SET status = 'pending', attempts = 0, scheduled_for = NOW(),
                 last_error = NULL, failed_at = NULL, sent_at = NULL
             WHERE id = :id AND tenant_id = :tid AND status = 'failed'",
            ['id' => $id, 'tid' => $tenantId]
        );
        return $stmt->rowCount() === 1;
    }

    /**
     * Exponential-ish backoff for the Nth attempt, in seconds:
     *   attempt 1 -> 1m, 2 -> 5m, 3 -> 30m, 4 -> 2h, 5+ -> 6h.
     * (The 5th failure dead-letters, so its backoff is moot, but defined.)
     */
    public static function backoffSeconds(int $attemptNo): int
    {
        return match ($attemptNo) {
            1 => 60,
            2 => 300,
            3 => 1800,
            4 => 7200,
            default => 21600,
        };
    }
}
