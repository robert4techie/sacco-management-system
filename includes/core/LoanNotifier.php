<?php

declare(strict_types=1);

namespace App\Core;

/**
 * LoanNotifier
 *
 * Sends notification emails to the tenant's configured recipients when a
 * loan moves through its lifecycle (application, approval, disbursement).
 * Recipients come from the tenant setting `loan_notification_emails` (a
 * list managed on the settings page).
 *
 * IMPORTANT — failure isolation: notifying is a side effect, never a
 * precondition. The loan itself is the source of truth; if the mail server
 * is down or a recipient address is bad, that must NOT roll back or fail
 * the loan operation that triggered it. Every send is therefore wrapped so
 * that any exception is logged and swallowed — notify() can be called right
 * after a committed loan write and will never propagate a mail error back
 * into the request. (This is why the send happens after the DB transaction
 * commits, not inside it.)
 */
final class LoanNotifier
{
    /**
     * @param string $stage one of 'application', 'approval', 'disbursement'
     * @param array  $loan  associative data used to build the message:
     *                      loan_no, member_name, member_no, amount_formatted,
     *                      term_months, actor_name
     */
    public static function notify(TenantContext $tenant, string $stage, array $loan): void
    {
        try {
            $recipients = self::recipients($tenant);
            if ($recipients === []) {
                return; // nothing configured — nothing to do
            }

            [$subject, $body] = self::buildMessage($tenant, $stage, $loan);

            foreach ($recipients as $recipient) {
                // Enqueue for background delivery instead of sending inline.
                // The queue is durable and retries with backoff, so a mail
                // outage no longer means a lost notification — and enqueuing
                // is a fast local insert, keeping the loan request snappy.
                // Still wrapped so even a queue hiccup can't affect the loan.
                NotificationService::enqueue(
                    $tenant->id(),
                    'email',
                    $recipient,
                    $subject,
                    $body
                );
            }
        } catch (\Throwable $e) {
            Logger::error('Loan notification enqueue failed (suppressed — loan is unaffected)', [
                'stage' => $stage,
                'loan_no' => $loan['loan_no'] ?? null,
                'error' => $e->getMessage(),
            ]);
            // Deliberately swallowed.
        }
    }

    /**
     * @return string[] validated, de-duplicated recipient addresses
     */
    public static function recipients(TenantContext $tenant): array
    {
        $configured = $tenant->setting('loan_notification_emails', []);
        if (!is_array($configured)) {
            return [];
        }

        $valid = [];
        foreach ($configured as $email) {
            $email = is_string($email) ? trim($email) : '';
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $valid[strtolower($email)] = $email;
            }
        }

        return array_values($valid);
    }

    /**
     * @return array{0:string,1:string} [subject, htmlBody]
     */
    private static function buildMessage(TenantContext $tenant, string $stage, array $loan): array
    {
        $sacco = $tenant->name();
        $loanNo = $loan['loan_no'] ?? 'a loan';
        $memberName = $loan['member_name'] ?? 'a member';
        $memberNo = $loan['member_no'] ?? '';
        $amount = $loan['amount_formatted'] ?? '';
        $term = $loan['term_months'] ?? '';
        $actor = $loan['actor_name'] ?? 'A staff member';

        $memberLabel = $memberNo !== '' ? "{$memberName} ({$memberNo})" : $memberName;

        [$subjectVerb, $sentence] = match ($stage) {
            'application' => [
                'application received',
                "{$actor} captured a loan application of {$amount} over {$term} months for {$memberLabel}.",
            ],
            'approval' => [
                'approved',
                "Loan {$loanNo} for {$memberLabel} ({$amount} over {$term} months) was approved by {$actor}.",
            ],
            'disbursement' => [
                'disbursed',
                "Loan {$loanNo} for {$memberLabel} ({$amount}) was disbursed by {$actor}.",
            ],
            default => [
                'update',
                "Loan {$loanNo} for {$memberLabel} was updated.",
            ],
        };

        $subject = "[{$sacco}] Loan {$loanNo} — {$subjectVerb}";

        $body = '<p>' . \e($sentence) . '</p>'
            . '<p style="color:#666;font-size:13px;">This is an automated notification from '
            . \e($sacco) . '\'s loan management system.</p>';

        return [$subject, $body];
    }
}
