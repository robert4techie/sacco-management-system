<?php

declare(strict_types=1);

namespace App\Core;

/**
 * TotpService
 *
 * RFC 6238 Time-based One-Time Password, implemented directly against
 * PHP's hash_hmac() rather than pulling in a dependency for something
 * this small and security-critical (fewer places for a supply-chain
 * issue to hide).
 *
 * Secrets are Base32-encoded (the standard authenticator-app format —
 * Google Authenticator, Authy, 1Password, etc. all expect this) and
 * stored encrypted at rest via Encryptor (see users.totp_secret_enc).
 *
 * verify() checks a small window of adjacent time steps (±1, i.e. ±30s by
 * default) to tolerate minor clock drift between the user's phone and the
 * server, without widening the window so much that a guessed code stays
 * valid for an exploitable length of time.
 */
final class TotpService
{
    private const SECRET_BYTES = 20; // 160 bits, matches standard authenticator apps
    private const PERIOD_SECONDS = 30;
    private const DIGITS = 6;
    private const WINDOW_STEPS = 1; // tolerate ±1 step (±30s) of clock drift

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(self::SECRET_BYTES));
    }

    /**
     * otpauth:// URI for rendering as a QR code in the enrollment screen.
     */
    public static function provisioningUri(string $secret, string $accountLabel, string $issuer): string
    {
        $label = rawurlencode("{$issuer}:{$accountLabel}");
        $params = http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD_SECONDS,
        ]);

        return "otpauth://totp/{$label}?{$params}";
    }

    public static function verify(string $secret, string $code): bool
    {
        $code = trim($code);
        if (!preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $currentStep = (int) floor(time() / self::PERIOD_SECONDS);

        for ($offset = -self::WINDOW_STEPS; $offset <= self::WINDOW_STEPS; $offset++) {
            $expected = self::codeAtStep($secret, $currentStep + $offset);
            // hash_equals for constant-time comparison — prevents a timing
            // side-channel from narrowing down the correct code digit by digit.
            if (hash_equals($expected, $code)) {
                return true;
            }
        }

        return false;
    }

    private static function codeAtStep(string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        $counter = pack('N*', 0, $step); // 8-byte big-endian counter

        $hash = hash_hmac('sha1', $counter, $key, true);
        $offset = ord($hash[19]) & 0x0f;

        $binary = ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff);

        $code = $binary % (10 ** self::DIGITS);

        return str_pad((string) $code, self::DIGITS, '0', STR_PAD_LEFT);
    }

    private static function base32Encode(string $data): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($data) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $output = '';
        foreach (str_split($bits, 5) as $chunk) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $output .= $alphabet[bindec($chunk)];
        }

        return $output;
    }

    private static function base32Decode(string $base32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $base32 = strtoupper(rtrim($base32, '='));

        $bits = '';
        foreach (str_split($base32) as $char) {
            $pos = strpos($alphabet, $char);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        foreach (str_split($bits, 8) as $byteBits) {
            if (strlen($byteBits) === 8) {
                $bytes .= chr(bindec($byteBits));
            }
        }

        return $bytes;
    }

    /**
     * Generates a set of single-use recovery codes (e.g. 10 codes of the
     * form XXXX-XXXX). Callers must hash these with PasswordHasher before
     * storing (see user_backup_codes.code_hash) and show the plaintext to
     * the user exactly once.
     */
    public static function generateBackupCodes(int $count = 10): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $codes[] = sprintf(
                '%04d-%04d',
                random_int(0, 9999),
                random_int(0, 9999)
            );
        }
        return $codes;
    }
}
