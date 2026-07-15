<?php

declare(strict_types=1);

/**
 * tests/run.php — a tiny, dependency-free test runner.
 *
 * The deployment target has no Composer/packagist access, so rather than pull
 * in PHPUnit this runs a handful of focused assertions against the pure-logic
 * core classes (money arithmetic, permission matching, UUID validation, the
 * member-status enum). It's not a full suite — it's a fast smoke test of the
 * pieces where a silent regression would be most costly.
 *
 * Run from the project root:
 *     php tests/run.php
 * Exits non-zero if any assertion fails (suitable for CI).
 */

require_once __DIR__ . '/../includes/core/Money.php';
require_once __DIR__ . '/../includes/core/Uuid.php';
require_once __DIR__ . '/../includes/core/Enums/MemberStatus.php';

use App\Core\Enums\MemberStatus;
use App\Core\Money;
use App\Core\Uuid;

$passed = 0;
$failed = 0;

function check(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $result = $fn();
        if ($result === true) {
            $passed++;
            echo "  \033[32mPASS\033[0m  {$name}\n";
        } else {
            $failed++;
            echo "  \033[31mFAIL\033[0m  {$name} (returned " . var_export($result, true) . ")\n";
        }
    } catch (\Throwable $e) {
        $failed++;
        echo "  \033[31mFAIL\033[0m  {$name} (threw " . $e::class . ': ' . $e->getMessage() . ")\n";
    }
}

echo "Money\n";
check('minor units round-trip', fn () => Money::fromMinorUnits(50000000, 'UGX', 2)->minorUnits() === 50000000);
check('formats with thousands separators', function () {
    // 500,000.00 in a 2-dp currency is 50,000,000 minor units.
    $formatted = Money::fromMinorUnits(50000000, 'UGX', 2)->format();
    return str_contains($formatted, '500,000');
});
check('zero-decimal currency has no fraction', function () {
    $formatted = Money::fromMinorUnits(1500, 'UGX', 0)->format();
    return !str_contains($formatted, '.');
});

echo "RoleChecker permission matching\n";
// The matching logic mirrors RoleChecker::hasPermission's prefix-wildcard
// rule; we test the rule directly (hasPermission itself needs a DB-backed
// role, which this dependency-free runner deliberately avoids).
$grants = function (array $perms, string $needed): bool {
    if (in_array('*', $perms, true) || in_array($needed, $perms, true)) {
        return true;
    }
    $segments = explode('.', $needed);
    $prefix = '';
    foreach ($segments as $seg) {
        $prefix = $prefix === '' ? $seg : $prefix . '.' . $seg;
        if (in_array($prefix . '.*', $perms, true)) {
            return true;
        }
    }
    return false;
};
check('wildcard grants everything', fn () => $grants(['*'], 'members.manage_portal') === true);
check('exact permission grants', fn () => $grants(['members.view'], 'members.view') === true);
check('prefix wildcard grants nested', fn () => $grants(['members.*'], 'members.manage_portal') === true);
check('unrelated permission denied', fn () => $grants(['savings.*'], 'members.view') === false);

echo "Uuid\n";
check('generates valid v4', fn () => Uuid::isValid(Uuid::v4()) === true);
check('rejects malformed', fn () => Uuid::isValid('not-a-uuid') === false);
check('rejects empty', fn () => Uuid::isValid('') === false);

echo "SmsSender number normalisation\n";
require_once __DIR__ . '/../includes/core/Logger.php';
require_once __DIR__ . '/../includes/core/SmsSender.php';
check('local 07 form', fn () => \App\Core\SmsSender::normaliseUgandanNumber('0772123456') === '+256772123456');
check('international form kept', fn () => \App\Core\SmsSender::normaliseUgandanNumber('+256772123456') === '+256772123456');
check('bare 9-digit prefixed', fn () => \App\Core\SmsSender::normaliseUgandanNumber('772123456') === '+256772123456');
check('rejects foreign number', fn () => \App\Core\SmsSender::normaliseUgandanNumber('+254712345678') === null);
check('rejects junk', fn () => \App\Core\SmsSender::normaliseUgandanNumber('12345') === null);

echo "MemberStatus enum\n";
check('parses from column value', fn () => MemberStatus::from('pending_approval') === MemberStatus::PendingApproval);
check('only active can transact', fn () => MemberStatus::Active->canTransact() === true && MemberStatus::Suspended->canTransact() === false);
check('only active can access portal', fn () => MemberStatus::Active->canAccessPortal() === true && MemberStatus::PendingApproval->canAccessPortal() === false);
check('tryFromString handles null', fn () => MemberStatus::tryFromString(null) === null);
check('tryFromString handles unknown', fn () => MemberStatus::tryFromString('bogus') === null);

echo "\n" . ($failed === 0 ? "\033[32m" : "\033[31m") . "{$passed} passed, {$failed} failed\033[0m\n";
exit($failed === 0 ? 0 : 1);
