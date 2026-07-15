<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Encryptor
 *
 * Authenticated symmetric encryption (AES-256-GCM) for column-level
 * encryption at rest — currently used for `users.totp_secret_enc`, and
 * suitable for anything else stored in the database that must not be
 * readable from a raw DB dump or backup (e.g. a future field holding a
 * third-party API credential).
 *
 * GCM was chosen over CBC because it authenticates the ciphertext: if a
 * stored value is tampered with (or corrupted), decrypt() throws instead
 * of silently returning garbage that the caller might trust.
 *
 * The key is APP_KEY from .env — a 32-byte (256-bit) secret. Losing this
 * key means every encrypted value becomes unrecoverable, which is why
 * .env is never committed and is backed up separately from the database
 * (see storage/backups and cron/backup.php).
 */
final class Encryptor
{
    private const CIPHER = 'aes-256-gcm';
    private const TAG_LENGTH = 16;

    private static ?string $key = null;

    private static function key(): string
    {
        if (self::$key === null) {
            $raw = $_ENV['APP_KEY'] ?? '';
            if ($raw === '') {
                throw new RuntimeException('APP_KEY is not configured.');
            }
            // APP_KEY is stored base64-encoded in .env for safe copy/paste;
            // decode to the raw 32-byte key material used by openssl.
            $decoded = base64_decode($raw, true);
            if ($decoded === false || strlen($decoded) !== 32) {
                throw new RuntimeException('APP_KEY must be a base64-encoded 32-byte key.');
            }
            self::$key = $decoded;
        }
        return self::$key;
    }

    /**
     * Returns raw binary suitable for a VARBINARY column: iv || tag || ciphertext.
     */
    public static function encrypt(string $plaintext): string
    {
        $iv = random_bytes(openssl_cipher_iv_length(self::CIPHER));
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            self::key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($ciphertext === false) {
            throw new RuntimeException('Encryption failed.');
        }

        return $iv . $tag . $ciphertext;
    }

    public static function decrypt(string $payload): string
    {
        $ivLength = openssl_cipher_iv_length(self::CIPHER);
        $iv = substr($payload, 0, $ivLength);
        $tag = substr($payload, $ivLength, self::TAG_LENGTH);
        $ciphertext = substr($payload, $ivLength + self::TAG_LENGTH);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            self::key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($plaintext === false) {
            // Tampered ciphertext, wrong key, or corrupted data. Never
            // return a partial or best-guess result for encrypted data.
            throw new RuntimeException('Decryption failed: data may be corrupted or tampered with.');
        }

        return $plaintext;
    }

    /**
     * Generates a fresh base64-encoded 32-byte key, for use when setting
     * up a new environment. Run once via CLI, paste into .env as APP_KEY,
     * never regenerate on a running system with encrypted data already
     * stored (it would become unreadable).
     */
    public static function generateKey(): string
    {
        return base64_encode(random_bytes(32));
    }
}
