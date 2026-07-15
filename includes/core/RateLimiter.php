<?php

declare(strict_types=1);

namespace App\Core;

/**
 * RateLimiter
 *
 * A simple fixed-window rate limiter for public, unauthenticated actions
 * (e.g. the "become a member" form) where there's no user id to throttle on.
 * Each attempt records a row in a bucket; `tooMany()` counts rows in the
 * recent window and `hit()` records one. Buckets are arbitrary strings, so a
 * caller can key on IP, or IP+action, or anything else.
 *
 * This is deliberately coarse: it exists to blunt scripted abuse and mash-
 * submits, not to be a precise quota system. It is not tenant-scoped (a public
 * visitor's IP is meaningful across the deployment), so it uses raw queries.
 */
final class RateLimiter
{
    /**
     * Returns true if $bucket has already been hit $limit or more times within
     * the last $windowSeconds — i.e. the caller should refuse the action.
     */
    public static function tooMany(string $bucket, int $limit, int $windowSeconds): bool
    {
        $row = Database::raw(
            'SELECT COUNT(*) AS c FROM rate_limit_hits
             WHERE bucket = :bucket AND created_at >= (NOW() - INTERVAL :secs SECOND)',
            ['bucket' => $bucket, 'secs' => $windowSeconds]
        )->fetch();

        return (int) ($row['c'] ?? 0) >= $limit;
    }

    /** Records one hit against $bucket (call after allowing the action). */
    public static function hit(string $bucket): void
    {
        Database::raw(
            'INSERT INTO rate_limit_hits (bucket) VALUES (:bucket)',
            ['bucket' => $bucket]
        );
    }

    /**
     * Opportunistic cleanup of old rows so the table doesn't grow without
     * bound. Called occasionally (probabilistically) from hit sites rather
     * than on every request.
     */
    public static function pruneOlderThan(int $seconds): void
    {
        Database::raw(
            'DELETE FROM rate_limit_hits WHERE created_at < (NOW() - INTERVAL :secs SECOND)',
            ['secs' => $seconds]
        );
    }
}
