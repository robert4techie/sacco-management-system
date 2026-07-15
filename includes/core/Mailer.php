<?php

declare(strict_types=1);

namespace App\Core;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

/**
 * Mailer
 *
 * Thin wrapper around PHPMailer. In any environment where MAIL_HOST isn't
 * configured (typically local development, or this environment before an
 * operator has set up SMTP), messages are written to the application log
 * instead of silently failing or throwing — this is deliberate: a
 * password-reset flow that errors out because SMTP isn't set up yet is a
 * worse developer experience than one that logs "would have sent: ..." and
 * lets you keep testing the rest of the flow.
 *
 * Never let a mail failure leak WHY it failed to the end user (SMTP
 * errors can contain server paths/config); log the detail, show the user
 * a generic message.
 */
final class Mailer
{
    /**
     * @return bool true if the message was sent (or logged, in dev mode)
     */
    public static function send(string $toEmail, string $toName, string $subject, string $htmlBody): bool
    {
        $host = $_ENV['MAIL_HOST'] ?? '';

        if ($host === '') {
            Logger::info('Mail not configured — logging instead of sending', [
                'to' => $toEmail,
                'subject' => $subject,
                'body' => $htmlBody,
            ]);
            return true;
        }

        $mailer = new PHPMailer(true);

        try {
            $mailer->isSMTP();
            $mailer->Host = $host;
            $mailer->Port = (int) ($_ENV['MAIL_PORT'] ?? 587);
            $mailer->SMTPAuth = true;
            $mailer->Username = $_ENV['MAIL_USERNAME'] ?? '';
            $mailer->Password = $_ENV['MAIL_PASSWORD'] ?? '';
            $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;

            $mailer->setFrom(
                $_ENV['MAIL_FROM_ADDRESS'] ?? 'noreply@example.com',
                $_ENV['MAIL_FROM_NAME'] ?? 'SACCO Management System'
            );
            $mailer->addAddress($toEmail, $toName);

            $mailer->isHTML(true);
            $mailer->Subject = $subject;
            $mailer->Body = $htmlBody;
            $mailer->AltBody = strip_tags($htmlBody);

            $mailer->send();
            return true;
        } catch (PHPMailerException $e) {
            Logger::error('Mail send failed', [
                'to' => $toEmail,
                'error' => $mailer->ErrorInfo,
            ]);
            return false;
        }
    }
}
