<?php

declare(strict_types=1);

namespace App\Core;

/**
 * MemberNotifier
 *
 * Sends transactional notifications directly to a member (as opposed to
 * LoanNotifier, which alerts staff recipients). Messages go through the same
 * durable outbox (NotificationService) so they inherit retry/backoff and never
 * block the operation that triggered them.
 *
 * Channel policy per tenant setting:
 *   - member_sms_enabled  (bool, default true)  — SMS to the member's phone
 *   - member_email_enabled(bool, default true)  — email if the member has one
 * Both can be on; a member with a phone but no email simply gets SMS only.
 *
 * Every public method is best-effort and self-contained: a failure to enqueue
 * is logged and swallowed, because a notification must never roll back or break
 * the financial operation that spawned it.
 */
final class MemberNotifier
{
    /** Loan approved and awaiting disbursement. */
    public static function loanApproved(TenantContext $tenant, array $member, string $loanNo, string $formattedAmount): void
    {
        $msg = sprintf(
            '%s: Your loan %s for %s has been approved. You will be notified when funds are disbursed.',
            $tenant->name(), $loanNo, $formattedAmount
        );
        self::dispatch($tenant, $member, 'Loan approved', $msg);
    }

    /** Loan disbursed — funds released. */
    public static function loanDisbursed(TenantContext $tenant, array $member, string $loanNo, string $formattedAmount): void
    {
        $msg = sprintf(
            '%s: Your loan %s has been disbursed. Amount: %s. Thank you.',
            $tenant->name(), $loanNo, $formattedAmount
        );
        self::dispatch($tenant, $member, 'Loan disbursed', $msg);
    }

    /** A repayment was received against the member's loan. */
    public static function repaymentReceived(TenantContext $tenant, array $member, string $loanNo, string $formattedPaid, string $formattedBalance): void
    {
        $msg = sprintf(
            '%s: Payment of %s received for loan %s. Outstanding balance: %s.',
            $tenant->name(), $formattedPaid, $loanNo, $formattedBalance
        );
        self::dispatch($tenant, $member, 'Repayment received', $msg);
    }

    /** A savings deposit posted to the member's account. */
    public static function savingsDeposit(TenantContext $tenant, array $member, string $accountNo, string $formattedAmount, string $formattedBalance): void
    {
        $msg = sprintf(
            '%s: Deposit of %s to account %s confirmed. New balance: %s.',
            $tenant->name(), $formattedAmount, $accountNo, $formattedBalance
        );
        self::dispatch($tenant, $member, 'Savings deposit', $msg);
    }

    /**
     * Enqueues the message on whichever channels the tenant has enabled and the
     * member can receive. Kept private so callers use the intent-named methods.
     *
     * @param array $member a members row (needs id, phone, email, first_name)
     */
    private static function dispatch(TenantContext $tenant, array $member, string $subject, string $message): void
    {
        $smsEnabled = self::settingEnabled($tenant, 'member_sms_enabled');
        $emailEnabled = self::settingEnabled($tenant, 'member_email_enabled');
        $memberId = isset($member['id']) ? (int) $member['id'] : null;

        try {
            if ($smsEnabled) {
                $phone = SmsSender::normaliseUgandanNumber((string) ($member['phone'] ?? ''));
                if ($phone !== null) {
                    NotificationService::enqueue($tenant->id(), 'sms', $phone, $subject, $message, $memberId, null);
                }
            }

            if ($emailEnabled) {
                $email = trim((string) ($member['email'] ?? ''));
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    // Email gets a slightly fuller body; the SMS text is a fine base.
                    $body = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
                    NotificationService::enqueue($tenant->id(), 'email', $email, $subject, $body, $memberId, null);
                }
            }
        } catch (\Throwable $e) {
            Logger::error('Member notification enqueue failed (suppressed — operation unaffected)', [
                'error' => $e->getMessage(),
                'member_id' => $memberId,
                'subject' => $subject,
            ]);
        }
    }

    /** Tenant boolean setting, defaulting to true when unset. */
    private static function settingEnabled(TenantContext $tenant, string $key): bool
    {
        $value = $tenant->setting($key, true);
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return !in_array(strtolower($value), ['0', 'false', 'no', 'off', ''], true);
        }
        return (bool) $value;
    }
}
