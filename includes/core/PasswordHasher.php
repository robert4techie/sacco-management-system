<?php

declare(strict_types=1);

namespace App\Core;

/**
 * PasswordHasher
 *
 * Thin wrapper around PHP's native password_hash()/password_verify()
 * (Argon2id) rather than a hand-rolled scheme — this is one of the few
 * areas of security code where "boring and standard" beats anything
 * custom. Centralizing it here means the cost parameters can be tuned in
 * one place, and needsRehash() lets the system transparently upgrade
 * existing hashes when parameters change, without forcing a mass
 * password reset.
 *
 * A pepper (PASSWORD_PEPPER from .env) is mixed in via HMAC before
 * hashing: unlike a per-row salt (which password_hash already handles
 * internally), the pepper is not stored in the database at all, so a
 * stolen database dump alone is insufficient to brute-force offline —
 * the attacker would also need the application's .env.
 */
final class PasswordHasher
{
    private const ALGORITHM = PASSWORD_ARGON2ID;
    private const OPTIONS = [
        'memory_cost' => 65536, // 64 MB
        'time_cost' => 4,
        'threads' => 2,
    ];

    public static function hash(string $plainPassword): string
    {
        return password_hash(self::pepper($plainPassword), self::ALGORITHM, self::OPTIONS);
    }

    public static function verify(string $plainPassword, string $hash): bool
    {
        return password_verify(self::pepper($plainPassword), $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::ALGORITHM, self::OPTIONS);
    }

    private static function pepper(string $plainPassword): string
    {
        $pepper = $_ENV['PASSWORD_PEPPER'] ?? '';
        if ($pepper === '') {
            return $plainPassword;
        }
        // HMAC rather than simple concatenation, so the pepper's own
        // length/content can't trivially skew the hashed value.
        return hash_hmac('sha256', $plainPassword, $pepper);
    }
}
