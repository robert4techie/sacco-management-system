<?php

declare(strict_types=1);

/**
 * POST /settings/general — save the SACCO's configuration.
 *
 * ALL OR NOTHING. Every field is validated first; if any one is wrong, NOTHING is
 * saved. Half-applying a settings form is how an admin ends up believing the reserve
 * is 15% when the save that carried it was rejected for an unrelated typo in an email
 * address.
 *
 * The locks (financial year, currency) are enforced HERE, not in the browser. The page
 * disables those fields, but a disabled field is a courtesy — anyone can POST.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';

use App\Core\AuditLogger;
use App\Core\SettingsService;
use App\Core\TenantContext;

require_login();
require_permission('settings.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function fail_settings(string $message, array $errors = []): never
{
    flash_set('settings_error', $message);
    if ($errors !== []) {
        flash_set('errors', $errors);
    }
    redirect_to('/settings/general');
}

try {
    verify_csrf_token($_POST['_csrf_token'] ?? null, 'settings.general');
} catch (\RuntimeException $e) {
    fail_settings($e->getMessage());
}

$tenant = TenantContext::current();
$current = SettingsService::current($tenant);
$changes = [];

// ---------------------------------------------------------------------------
// Financial year. Locked once a year has been closed — a disabled <select> sends
// nothing, so an absent value means "unchanged", not "January".
// ---------------------------------------------------------------------------
if (!SettingsService::hasClosedYear($tenant->id())) {
    $month = filter_var($_POST['financial_year_start_month'] ?? '', FILTER_VALIDATE_INT);
    if ($month === false) {
        fail_settings('Choose a valid month for the financial year.');
    }

    try {
        SettingsService::assertCanChangeFinancialYear(
            $tenant->id(),
            $month,
            $current['financial_year_start_month']
        );
    } catch (\RuntimeException $e) {
        fail_settings($e->getMessage());
    }

    $changes['financial_year_start_month'] = $month;
}

// ---------------------------------------------------------------------------
// Statutory reserve.
// ---------------------------------------------------------------------------
$reservePct = filter_var($_POST['statutory_reserve_pct'] ?? '', FILTER_VALIDATE_INT);
if ($reservePct === false) {
    fail_settings('Enter the statutory reserve as a whole percentage.');
}

try {
    SettingsService::assertValidReservePct($reservePct);
} catch (\RuntimeException $e) {
    fail_settings($e->getMessage());
}
$changes['statutory_reserve_pct'] = $reservePct;

// ---------------------------------------------------------------------------
// Currency. Locked once any money has been recorded. A readonly input DOES still
// submit its value, so this must tolerate the unchanged value arriving and reject
// only an actual change.
// ---------------------------------------------------------------------------
$currencyCode = strtoupper(trim((string) ($_POST['currency_code'] ?? '')));
$minorUnits = filter_var($_POST['currency_minor_units'] ?? '', FILTER_VALIDATE_INT);

if ($minorUnits === false || $minorUnits < 0 || $minorUnits > 4) {
    fail_settings('Decimal places must be a whole number between 0 and 4.');
}

try {
    SettingsService::assertCanChangeCurrency($tenant->id(), $currencyCode, $current['currency_code']);
} catch (\RuntimeException $e) {
    fail_settings($e->getMessage());
}

if ($minorUnits !== $current['currency_minor_units'] && SettingsService::hasTransactions($tenant->id())) {
    fail_settings(
        'The number of decimal places cannot be changed once money has been recorded. Every stored amount is an '
        . 'integer count of minor units — 500000 currently means 5,000.00. Change the decimals and that same number '
        . 'silently becomes 50,000.0 or 500.000. Nothing would be converted; every balance in the SACCO would simply '
        . 'be wrong by a factor of ten.'
    );
}

$changes['currency_code'] = $currencyCode;
$changes['currency_minor_units'] = $minorUnits;

// ---------------------------------------------------------------------------
// Member notifications. An unticked checkbox sends nothing at all, so absence means
// OFF here — unlike the financial year above, where absence means "locked".
// ---------------------------------------------------------------------------
$changes['member_email_enabled'] = isset($_POST['member_email_enabled']);

// Never let SMS be switched on when no gateway exists: the messages would silently go
// nowhere, and the SACCO would believe its members had been told.
$smsRequested = isset($_POST['member_sms_enabled']);
$changes['member_sms_enabled'] = $smsRequested && SettingsService::smsProviderConfigured();

// ---------------------------------------------------------------------------
// Loan notification recipients. One bad address rejects the WHOLE save rather than
// being quietly dropped — an operator must never believe an address is saved when it
// is not, and then wonder why nobody was told about a 20,000,000 disbursement.
// ---------------------------------------------------------------------------
$raw = (string) ($_POST['loan_notification_emails'] ?? '');
$candidates = preg_split('/[\r\n,]+/', $raw) ?: [];

$valid = [];
$invalid = [];
foreach ($candidates as $candidate) {
    $email = trim($candidate);
    if ($email === '') {
        continue;
    }
    if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 254) {
        $valid[strtolower($email)] = $email; // de-duplicate case-insensitively, keep the original case
    } else {
        $invalid[] = $email;
    }
}

if ($invalid !== []) {
    fail_settings(
        'These addresses are not valid: ' . implode(', ', array_slice($invalid, 0, 5))
        . '. Nothing was saved — fix them and save again.',
        ['loan_notification_emails' => 'Fix the invalid address(es).']
    );
}

$changes['loan_notification_emails'] = array_values($valid);

// ---------------------------------------------------------------------------
// Everything validated. Save, and record WHAT ACTUALLY CHANGED.
//
// "settings updated" is a useless audit entry. When a member disputes their dividend
// two years from now, the question is who moved the reserve from 20% to 10%, when, and
// what it was before.
// ---------------------------------------------------------------------------
$diff = [];
foreach ($changes as $key => $newValue) {
    $oldValue = $current[$key] ?? null;
    if ($oldValue !== $newValue) {
        $diff[$key] = ['from' => $oldValue, 'to' => $newValue];
    }
}

if ($diff === []) {
    flash_set('settings_success', 'No changes to save.');
    redirect_to('/settings/general');
}

$tenant->updateSettings($changes);

AuditLogger::log('settings.updated', 'tenant', $tenant->id(), ['changed' => $diff]);

flash_set('settings_success', 'Settings saved (' . count($diff) . ' ' . (count($diff) === 1 ? 'change' : 'changes') . ').');
redirect_to('/settings/general');
