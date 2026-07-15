<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Uuid
 *
 * Generates RFC 4122 version 4 UUIDs using the CSPRNG (random_bytes), with
 * no external dependency. Used throughout the schema as the public-facing
 * identifier for any row that might appear in a URL, API response, or
 * printed document (receipts, statements) — the auto-increment `id` column
 * is kept internal so sequential IDs can never be enumerated by an attacker
 * (Insecure Direct Object Reference / IDOR mitigation) or leak how many
 * rows of a given type exist.
 */
final class Uuid
{
    public static function v4(): string
    {
        $data = random_bytes(16);

        // Set version to 0100
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        // Set bits 6-7 to 10
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * True if $value is a syntactically valid UUID (any version). Use this
     * to validate route/query parameters before they ever reach a database
     * query — a malformed UUID can never match a row, but validating early
     * gives a clean 404 instead of relying on the query to fail safely.
     */
    public static function isValid(string $value): bool
    {
        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $value
        );
    }
}
