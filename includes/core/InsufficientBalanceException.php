<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Thrown by SavingsService::postTransaction() when a debit would take the
 * balance below zero and overdraw was not explicitly authorized.
 *
 * Typed for a specific reason: the withdrawal action needs to distinguish this
 * from a genuine server error. Under concurrency two withdrawals can each read
 * a balance that says "within funds"; the second one loses the row lock race and
 * would overdraw. That is NOT a crash — it is precisely the condition that must
 * be routed to manager approval as 'would_overdraw'. Catching a generic
 * RuntimeException there would turn a normal, expected outcome into a scary and
 * misleading "Withdrawal failed due to a server error."
 */
final class InsufficientBalanceException extends RuntimeException
{
}
