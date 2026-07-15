<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * MemberStatus
 *
 * The lifecycle states a member record can be in. Backed by the same string
 * values used in the members.status ENUM column, so an instance can be built
 * straight from a database row and compared without magic strings scattered
 * across the codebase.
 */
enum MemberStatus: string
{
    case PendingApproval = 'pending_approval';
    case Active = 'active';
    case Inactive = 'inactive';
    case Suspended = 'suspended';
    case Rejected = 'rejected';

    /** Human-readable label for display. */
    public function label(): string
    {
        return match ($this) {
            self::PendingApproval => 'Pending approval',
            self::Active => 'Active',
            self::Inactive => 'Inactive',
            self::Suspended => 'Suspended',
            self::Rejected => 'Rejected',
        };
    }

    /** Whether a member in this state may transact (savings, loans, shares). */
    public function canTransact(): bool
    {
        return $this === self::Active;
    }

    /** Whether a member in this state may be granted portal access. */
    public function canAccessPortal(): bool
    {
        return $this === self::Active;
    }

    /** Safe constructor from an arbitrary string (returns null if unknown). */
    public static function tryFromString(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }
}
