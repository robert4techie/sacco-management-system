<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Csrf
 *
 * Synchronizer token pattern. A fresh token is generated per rendered
 * form and stored in the session keyed by a form-specific "intent" string
 * (e.g. "login", "members.register") — this serves double duty:
 *
 *   1. CSRF protection: a cross-site request cannot know the token,
 *      since it never had access to the session or the rendered page.
 *   2. Double-submission prevention: verify() removes the token from the
 *      session immediately once checked, so a replayed request (double
 *      click, back-button resubmit, retried network request) fails the
 *      second time with a clear "form already submitted" message instead
 *      of silently processing twice.
 *
 * Tokens are generated with random_bytes (CSPRNG) and compared with
 * hash_equals (constant-time) to avoid timing side-channels.
 */
final class Csrf
{
    private const SESSION_KEY = '_csrf_tokens';
    private const TOKEN_TTL_SECONDS = 1800; // 30 minutes — matches session idle timeout

    public static function token(string $intent): string
    {
        if (!isset($_SESSION[self::SESSION_KEY]) || !is_array($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = [];
        }

        $token = bin2hex(random_bytes(32));

        $_SESSION[self::SESSION_KEY][$intent] = [
            'token' => $token,
            'expires_at' => time() + self::TOKEN_TTL_SECONDS,
        ];

        return $token;
    }

    /**
     * Verifies and consumes the token for $intent. Throws rather than
     * returning false, since a CSRF/replay failure should always abort
     * the request — there is no legitimate code path that continues
     * after a failed check, so making the caller handle a boolean here
     * would just invite an accidental fall-through.
     *
     * @throws RuntimeException on missing, expired, mismatched, or
     *         already-consumed token.
     */
    public static function verify(string $intent, ?string $submittedToken): void
    {
        $submittedToken ??= '';
        $stored = $_SESSION[self::SESSION_KEY][$intent] ?? null;

        // Consume immediately (before any validation branches) so a
        // second concurrent request with the same token cannot race past
        // this check while the first request is still being processed.
        unset($_SESSION[self::SESSION_KEY][$intent]);

        if ($stored === null) {
            throw new RuntimeException('This form has expired or was already submitted. Please try again.');
        }

        if (time() > $stored['expires_at']) {
            throw new RuntimeException('This form has expired. Please refresh the page and try again.');
        }

        if ($submittedToken === '' || !hash_equals($stored['token'], $submittedToken)) {
            throw new RuntimeException('Security check failed. Please refresh the page and try again.');
        }
    }
}
