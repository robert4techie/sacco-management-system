<?php

declare(strict_types=1);

namespace App\Core;

/**
 * SecurityHeaders
 *
 * Sets response headers that mitigate several attack classes at the
 * transport/browser level rather than in application logic:
 *
 *   - X-Frame-Options / frame-ancestors: Clickjacking — this app is never
 *     legitimately embedded in another site's frame.
 *   - X-Content-Type-Options: nosniff — stops the browser from
 *     reinterpreting a response as a different content type than the
 *     server declared (a common XSS vector via user-uploaded files).
 *   - Content-Security-Policy: restricts script/style sources, blocking
 *     most reflected/stored XSS payloads even if one slipped past output
 *     escaping somewhere.
 *   - Strict-Transport-Security: forces HTTPS on every subsequent visit,
 *     closing the window for a downgrade/SSL-stripping attack.
 *   - Referrer-Policy: avoids leaking full URLs (which may contain
 *     tokens in query strings) to third-party sites via the Referer header.
 *   - Permissions-Policy: disables browser features this app never uses
 *     (camera, microphone, geolocation) so a successful XSS can't abuse them.
 */
final class SecurityHeaders
{
    public static function apply(): void
    {
        header("X-Frame-Options: DENY");
        header("X-Content-Type-Options: nosniff");
        header("Referrer-Policy: strict-origin-when-cross-origin");
        header("Permissions-Policy: camera=(), microphone=(), geolocation=()");

        if (($_ENV['FORCE_HTTPS'] ?? 'true') === 'true') {
            header("Strict-Transport-Security: max-age=31536000; includeSubDomains");
        }

        header(
            "Content-Security-Policy: " . implode('; ', [
                "default-src 'self'",
                "script-src 'self'",
                "style-src 'self' 'unsafe-inline'", // inline styles used by component partials; no inline script is ever allowed
                "img-src 'self' data:",
                "font-src 'self'",
                "connect-src 'self'",
                "frame-ancestors 'none'",
                "base-uri 'self'",
                "form-action 'self'",
            ])
        );
    }

    /**
     * Validates that the Host header matches an expected allowlist derived
     * from the tenant base domain. Call this before TenantContext resolves
     * a subdomain from $_SERVER['HTTP_HOST'] — an unvalidated Host header
     * can be used for cache poisoning, password-reset-link poisoning, or
     * routing confusion if it's ever reflected into a URL or email.
     */
    public static function assertValidHost(string $host, string $baseDomain): void
    {
        $host = strtolower(explode(':', $host)[0]); // strip any port
        $baseDomain = strtolower($baseDomain);

        if ($host === $baseDomain || str_ends_with($host, '.' . $baseDomain)) {
            return;
        }

        http_response_code(400);
        exit('Invalid host.');
    }
}
