<?php

declare(strict_types=1);

namespace App\Core;

/**
 * PasswordPolicy
 *
 * Single source of truth for "is this a strong enough password", used by
 * both the forced password-change flow and the reset-password flow so the
 * two can never silently drift apart (e.g. one allowing an 8-character
 * password while the other requires 12).
 *
 * Deliberately favors length over forced character-class complexity —
 * NIST SP 800-63B guidance, which this follows, found that rules like
 * "must contain a symbol" push people toward predictable substitutions
 * (Password1! ) without meaningfully raising entropy, while a longer
 * minimum length does.
 */
final class PasswordPolicy
{
    private const MIN_LENGTH = 12;
    private const MAX_LENGTH = 128; // generous ceiling; only exists to bound bcrypt/argon2 input cost

    /**
     * @return string[] Validation error messages; empty array means the
     *                   password satisfies the policy.
     */
    public static function validate(string $password, ?string $email = null): array
    {
        $errors = [];

        if (mb_strlen($password) < self::MIN_LENGTH) {
            $errors[] = 'Password must be at least ' . self::MIN_LENGTH . ' characters long.';
        }

        if (mb_strlen($password) > self::MAX_LENGTH) {
            $errors[] = 'Password must be ' . self::MAX_LENGTH . ' characters or fewer.';
        }

        if (self::isCommonPassword($password)) {
            $errors[] = 'This password is too common. Please choose a less predictable password.';
        }

        if ($email !== null && $password !== '' && stripos($password, explode('@', $email)[0]) !== false) {
            $errors[] = 'Password must not contain your email address.';
        }

        return $errors;
    }

    /**
     * Checks against a short list of the most-guessed passwords worldwide.
     * This is NOT a substitute for length requirements — it exists purely
     * to reject the handful of passwords that appear in every breach
     * dictionary and would otherwise sail past a pure length check
     * (e.g. "password1234" is 12 characters and still a terrible password).
     */
    private static function isCommonPassword(string $password): bool
    {
        static $commonPasswords = [
            'password1234', 'password123!', 'qwertyuiop12', 'letmein12345',
            '123456789012', 'iloveyou1234', 'welcome12345', 'administrator',
            'changeme1234', 'passw0rd1234',
        ];

        return in_array(strtolower($password), $commonPasswords, true);
    }

    public static function minLength(): int
    {
        return self::MIN_LENGTH;
    }
}
