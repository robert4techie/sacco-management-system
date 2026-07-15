<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Thrown when a member-facing money movement is attempted against a DORMANT
 * savings account.
 *
 * It exists as its own type (rather than a plain RuntimeException) so callers
 * can tell "this account is frozen — tell the user to get it reactivated" apart
 * from "something broke". A generic catch would otherwise render this as
 * "server error", which is both untrue and unhelpful: nothing failed, the
 * account is simply not open for business.
 */
final class DormantAccountException extends RuntimeException
{
}
