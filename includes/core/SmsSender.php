<?php

declare(strict_types=1);

namespace App\Core;

/**
 * SmsSender
 *
 * Sends SMS through a configurable HTTP gateway, mirroring Mailer's design:
 * when no provider is configured (SMS_PROVIDER empty) it logs "would have
 * sent" and returns success, so local/dev environments and installs that
 * haven't bought SMS credit yet keep working without errors. Delivery failures
 * are caught and returned as false so the notification outbox can retry.
 *
 * Two providers are built in:
 *   - "africastalking" — Africa's Talking (widely used across East Africa),
 *     via its REST messaging endpoint.
 *   - "http" — a generic GET/POST gateway where the URL is a template with
 *     {to} and {message} placeholders (covers most local bulk-SMS resellers).
 *
 * Ugandan numbers are normalised to international format (+2567XXXXXXXX) before
 * sending, accepting the common local forms (07XXXXXXXX, 2567XXXXXXXX, etc.).
 */
final class SmsSender
{
    /**
     * @return bool true if accepted by the gateway (or logged, in dev mode)
     */
    public static function send(string $toPhone, string $message): bool
    {
        $provider = strtolower(trim((string) ($_ENV['SMS_PROVIDER'] ?? '')));
        $normalised = self::normaliseUgandanNumber($toPhone);

        if ($normalised === null) {
            Logger::warning('SMS not sent — unrecognised phone number', ['raw' => $toPhone]);
            return false;
        }

        if ($provider === '') {
            Logger::info('SMS not configured — logging instead of sending', [
                'to' => $normalised,
                'message' => mb_substr($message, 0, 160),
            ]);
            return true;
        }

        try {
            return match ($provider) {
                'africastalking' => self::sendViaAfricasTalking($normalised, $message),
                'http' => self::sendViaGenericHttp($normalised, $message),
                default => self::unknownProvider($provider),
            };
        } catch (\Throwable $e) {
            Logger::error('SMS delivery failed', ['error' => $e->getMessage(), 'to' => $normalised]);
            return false;
        }
    }

    private static function unknownProvider(string $provider): bool
    {
        Logger::error('SMS not sent — unknown SMS_PROVIDER', ['provider' => $provider]);
        return false;
    }

    /**
     * Normalises a Ugandan mobile number to +2567XXXXXXXX. Returns null if it
     * doesn't look like a valid Ugandan mobile number.
     *
     * Accepts: 0772123456, +256772123456, 256772123456, 772123456.
     */
    public static function normaliseUgandanNumber(string $raw): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';

        // 0772123456 -> 256772123456
        if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
            $digits = '256' . substr($digits, 1);
        } elseif (strlen($digits) === 9 && ($digits[0] === '7' || $digits[0] === '3')) {
            // 772123456 -> 256772123456
            $digits = '256' . $digits;
        }

        // Now expect 2567XXXXXXXX or 2563XXXXXXXX (12 digits, mobile prefixes).
        if (strlen($digits) === 12 && str_starts_with($digits, '256')
            && in_array($digits[3], ['7', '3'], true)) {
            return '+' . $digits;
        }

        return null;
    }

    private static function sendViaAfricasTalking(string $to, string $message): bool
    {
        $apiKey = (string) ($_ENV['SMS_API_KEY'] ?? '');
        $username = (string) ($_ENV['SMS_USERNAME'] ?? 'sandbox');
        $senderId = trim((string) ($_ENV['SMS_SENDER_ID'] ?? ''));
        if ($apiKey === '') {
            Logger::error('Africa\'s Talking SMS not sent — SMS_API_KEY missing');
            return false;
        }

        $endpoint = $username === 'sandbox'
            ? 'https://api.sandbox.africastalking.com/version1/messaging'
            : 'https://api.africastalking.com/version1/messaging';

        $fields = ['username' => $username, 'to' => $to, 'message' => $message];
        if ($senderId !== '') {
            $fields['from'] = $senderId;
        }

        [$status, $body] = self::httpRequest($endpoint, 'POST', http_build_query($fields), [
            'apiKey: ' . $apiKey,
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ]);

        if ($status < 200 || $status >= 300) {
            Logger::error('Africa\'s Talking rejected SMS', ['status' => $status, 'body' => mb_substr($body, 0, 300)]);
            return false;
        }

        // A successful queue puts a recipient with status "Success" in the body.
        $decoded = json_decode($body, true);
        $recipients = $decoded['SMSMessageData']['Recipients'] ?? [];
        foreach ($recipients as $r) {
            if (($r['status'] ?? '') === 'Success') {
                return true;
            }
        }
        Logger::error('Africa\'s Talking did not confirm delivery', ['body' => mb_substr($body, 0, 300)]);
        return false;
    }

    private static function sendViaGenericHttp(string $to, string $message): bool
    {
        $template = (string) ($_ENV['SMS_HTTP_URL'] ?? '');
        if ($template === '') {
            Logger::error('Generic SMS not sent — SMS_HTTP_URL missing');
            return false;
        }
        $method = strtoupper((string) ($_ENV['SMS_HTTP_METHOD'] ?? 'GET'));

        $url = str_replace(
            ['{to}', '{message}'],
            [rawurlencode($to), rawurlencode($message)],
            $template
        );

        [$status] = $method === 'POST'
            ? self::httpRequest($url, 'POST', '', ['Accept: */*'])
            : self::httpRequest($url, 'GET', null, ['Accept: */*']);

        if ($status < 200 || $status >= 300) {
            Logger::error('Generic SMS gateway returned error', ['status' => $status]);
            return false;
        }
        return true;
    }

    /**
     * Minimal cURL wrapper. Returns [httpStatus, responseBody].
     *
     * @return array{0:int,1:string}
     */
    private static function httpRequest(string $url, string $method, ?string $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) $body);
        }
        $response = curl_exec($ch);
        if ($response === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('HTTP request failed: ' . $err);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, (string) $response];
    }
}
