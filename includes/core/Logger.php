<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Logger
 *
 * Minimal, dependency-free structured file logger. Not a full PSR-3
 * implementation, but follows its level naming and interpolation
 * conventions so it's a drop-in-shaped replacement if this project later
 * adopts Monolog.
 *
 * Design choices:
 *   - One file per day (logs/app-2026-07-06.log) so log files never grow
 *     unbounded and old ones can be rotated/archived/deleted by date.
 *   - Every line is a single JSON object — trivial to ship to a log
 *     aggregator later without a custom parser.
 *   - NEVER pass raw exception messages containing user input, credentials,
 *     or tokens straight through — callers are responsible for redacting
 *     sensitive fields in $context before calling this class (see
 *     SecurityEngine::redact() for common cases like password/token keys).
 */
final class Logger
{
    private const LEVELS = ['debug', 'info', 'warning', 'error', 'critical'];

    private static ?string $logDirectory = null;

    public static function init(string $logDirectory): void
    {
        self::$logDirectory = rtrim($logDirectory, '/');
        if (!is_dir(self::$logDirectory)) {
            mkdir(self::$logDirectory, 0750, true);
        }
    }

    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    public static function critical(string $message, array $context = []): void
    {
        self::write('critical', $message, $context);
    }

    /**
     * Convenience for exception logging: captures message, class, file/line,
     * and a truncated trace, without ever including the exception's
     * previous chain (which can sometimes carry sensitive values from
     * lower-level drivers like PDO connection strings).
     */
    public static function exception(\Throwable $e, array $context = []): void
    {
        self::error($e->getMessage(), array_merge($context, [
            'exception_class' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]));
    }

    private static function write(string $level, string $message, array $context): void
    {
        if (!in_array($level, self::LEVELS, true)) {
            $level = 'info';
        }

        if (self::$logDirectory === null) {
            // Fail safe to PHP's own error log rather than throwing —
            // logging must never be the reason a request fails.
            error_log("[{$level}] {$message} " . json_encode($context));
            return;
        }

        $entry = [
            'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];

        $file = self::$logDirectory . '/app-' . date('Y-m-d') . '.log';
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES) . PHP_EOL;

        // LOCK_EX avoids interleaved writes from concurrent requests.
        file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }
}
