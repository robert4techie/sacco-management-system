<?php

declare(strict_types=1);

namespace App\Core;

/**
 * FileCache
 *
 * Simple TTL-based cache backed by the filesystem, for environments
 * without Redis/Memcached (the common case for a small-to-mid-size SACCO
 * deployment). Used for read-heavy, rarely-changing lookups — role
 * permission sets, tenant settings — where hitting the database on every
 * single request would be wasteful but a stale value for a few seconds
 * is harmless.
 *
 * NOT a substitute for Redis under real concurrent write load (there is
 * a small race window between checking and writing a cache file), and
 * deliberately never used for anything security-critical like session or
 * lockout state, which stay in the database (see SessionManager,
 * LoginThrottle) where consistency actually matters.
 *
 * Cache keys are hashed into filenames so arbitrary key strings (which
 * may contain characters unsafe for a filename) never touch the
 * filesystem directly — this also incidentally prevents any path
 * traversal via a cache key built from user input.
 */
final class FileCache
{
    private static ?string $directory = null;

    public static function init(string $directory): void
    {
        self::$directory = rtrim($directory, '/');
        if (!is_dir(self::$directory)) {
            mkdir(self::$directory, 0750, true);
        }
    }

    /**
     * Returns the cached value for $key, or computes it via $producer and
     * caches it for $ttlSeconds. $producer's return value must be
     * JSON-serializable.
     */
    public static function remember(string $key, int $ttlSeconds, callable $producer): mixed
    {
        $path = self::pathFor($key);

        if (is_file($path)) {
            $raw = file_get_contents($path);
            $decoded = $raw !== false ? json_decode($raw, true) : null;

            if (is_array($decoded) && ($decoded['expires_at'] ?? 0) > time()) {
                return $decoded['value'];
            }
        }

        $value = $producer();

        file_put_contents(
            $path,
            json_encode(['expires_at' => time() + $ttlSeconds, 'value' => $value]),
            LOCK_EX
        );

        return $value;
    }

    public static function forget(string $key): void
    {
        $path = self::pathFor($key);
        if (is_file($path)) {
            unlink($path);
        }
    }

    private static function pathFor(string $key): string
    {
        if (self::$directory === null) {
            self::init(sys_get_temp_dir() . '/sacco_cache');
        }
        return self::$directory . '/' . hash('sha256', $key) . '.cache';
    }
}
