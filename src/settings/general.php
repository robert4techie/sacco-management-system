<?php

declare(strict_types=1);

/**
 * src/settings/general.php (GET /settings/general)
 *
 * The SACCO's configuration.
 *
 * This page used to manage exactly one thing — the loan notification recipients —
 * while the code was quietly reading FIVE other tenant settings that had no screen at
 * all. Two of them did not even work:
 *
 *   - financial_year_start_month: the code read one key, provisioning wrote another.
 *     They never met, so every SACCO silently got January-December.
 *   - currency_code / currency_minor_units: read from the settings JSON, but stored as
 *     COLUMNS on the tenants table. ~100 call sites all fell back to a hardcoded 'UGX'.
 *
 * Settings that the code depends on but nobody can see or change are not settings.
 * They are hidden defaults, and they are how a system ends up quietly wrong.
 *
 * Two of these can re-interpret history if changed at the wrong moment, so they lock
 * themselves once that moment has passed. The page explains WHY rather than just
 * greying out a field — an admin who does not understand a lock will go looking for a
 * way around it.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\SettingsService;
use App\Core\TenantContext;

require_login();
require_permission('settings.manage');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$settings = SettingsService::current($tenant);

$yearIsLocked = SettingsService::hasClosedYear($tenant->id());
$currencyIsLocked = SettingsService::hasTransactions($tenant->id());
$smsConfigured = SettingsService::smsProviderConfigured();

$pageTitle = 'Settings';
$activeNavItem = 'settings';
$successMessage = flash_get('settings_success');
$errorMessage = flash_get('settings_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/settings.css">

<main class="app-content st" id="main-content">

    <div class="st-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.6 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                Settings
            </h1>
            <p>How this SACCO's books, money and messages behave.</p>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="st-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="st-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <form method="POST" action="/settings/general" data-guard-resubmit novalidate>
        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('settings.general')) ?>">

        <!-- ================= ACCOUNTING ================= -->
        <div class="st-panel">
            <h3>Financial year</h3>
            <div class="in">
                <p class="d">
                    The month the SACCO's financial year begins. This decides where every reporting period is cut,
                    and which twelve months the year-end close sweeps into retained earnings. Uganda's government
                    fiscal year runs July&ndash;June; many SACCOs simply use the calendar year.
                </p>

                <div class="hfld" style="max-width:260px;">
                    <label for="financial_year_start_month">Year begins in</label>
                    <select id="financial_year_start_month" name="financial_year_start_month" <?= $yearIsLocked ? 'disabled' : '' ?>>
                        <?php foreach (SettingsService::MONTHS as $num => $label): ?>
                            <option value="<?= e((string) $num) ?>" <?= $settings['financial_year_start_month'] === $num ? 'selected' : '' ?>>
                                <?= e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if ($yearIsLocked): ?>
                    <div class="st-locked">
                        <svg viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <span>
                            <strong>Locked — this SACCO has already closed a financial year.</strong>
                            The closing entries are dated to the old year-end and the ledger is locked against them.
                            Re-cutting the year now would silently change the income statement of every year you have
                            already closed and signed.
                        </span>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="st-panel">
            <h3>Statutory reserve</h3>
            <div class="in">
                <p class="d">
                    The share of each year's surplus that must be set aside <strong>before any dividend</strong>. It is
                    transferred automatically during the year-end close. This is the members' own buffer against future
                    losses — not a discretionary provision.
                </p>

                <div class="hfld" style="max-width:260px;">
                    <label for="statutory_reserve_pct">Percentage of surplus</label>
                    <div class="st-suffix">
                        <input type="number" id="statutory_reserve_pct" name="statutory_reserve_pct"
                               value="<?= e((string) $settings['statutory_reserve_pct']) ?>"
                               min="<?= e((string) SettingsService::MIN_RESERVE_PCT) ?>" max="100" step="1" required>
                        <span>%</span>
                    </div>
                    <div class="hint">
                        Minimum <?= e((string) SettingsService::MIN_RESERVE_PCT) ?>%, and that floor is the law — not
                        something the board or a members' vote can lower. Your by-laws may require more.
                    </div>
                </div>
            </div>
        </div>

        <div class="st-panel">
            <h3>Currency</h3>
            <div class="in">
                <p class="d">
                    The currency every amount in this SACCO is recorded in.
                </p>

                <div class="st-grid-2" style="max-width:420px;">
                    <div class="hfld">
                        <label for="currency_code">Code</label>
                        <input type="text" id="currency_code" name="currency_code"
                               value="<?= e($settings['currency_code']) ?>" maxlength="3" required
                               autocomplete="off" style="text-transform:uppercase;"
                               <?= $currencyIsLocked ? 'readonly' : '' ?>>
                        <div class="hint">Three letters, e.g. UGX.</div>
                    </div>
                    <div class="hfld">
                        <label for="currency_minor_units">Decimal places</label>
                        <input type="number" id="currency_minor_units" name="currency_minor_units"
                               value="<?= e((string) $settings['currency_minor_units']) ?>" min="0" max="4" step="1" required
                               <?= $currencyIsLocked ? 'readonly' : '' ?>>
                        <div class="hint">2 for shillings and cents.</div>
                    </div>
                </div>

                <?php if ($currencyIsLocked): ?>
                    <div class="st-locked">
                        <svg viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <span>
                            <strong>Locked — money has already been recorded.</strong>
                            Every amount in the ledger is stored as a plain number; nothing records which currency it
                            is. Changing this would not convert a single figure — it would simply relabel every
                            historical balance as a different currency, and the members' savings would be misstated.
                        </span>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ================= NOTIFICATIONS ================= -->
        <div class="st-panel">
            <h3>Member notifications</h3>
            <div class="in">
                <p class="d">
                    Whether members hear from the SACCO when money moves on their account — a deposit, a withdrawal,
                    a loan approval. A member who is told about every transaction is the SACCO's best fraud detector:
                    they notice a withdrawal they did not make long before an auditor would.
                </p>

                <label class="st-toggle" for="member_email_enabled">
                    <input type="checkbox" id="member_email_enabled" name="member_email_enabled" value="1"
                           <?= $settings['member_email_enabled'] ? 'checked' : '' ?>>
                    <span>
                        <span class="t">Email members</span>
                        <span class="d">Sent to the member's registered email address, where they have one.</span>
                    </span>
                </label>

                <label class="st-toggle <?= $smsConfigured ? '' : 'off' ?>" for="member_sms_enabled">
                    <input type="checkbox" id="member_sms_enabled" name="member_sms_enabled" value="1"
                           <?= $settings['member_sms_enabled'] && $smsConfigured ? 'checked' : '' ?>
                           <?= $smsConfigured ? '' : 'disabled' ?>>
                    <span>
                        <span class="t">Text members (SMS)</span>
                        <span class="d">
                            <?php if ($smsConfigured): ?>
                                Sent to the member's phone. Most SACCO members read a text long before an email.
                            <?php else: ?>
                                <strong>No SMS gateway is configured on this server</strong>, so nothing can actually be
                                sent — the system would only write "would have sent" to the log, and the member would
                                never hear anything. Set SMS_PROVIDER in the server's .env file first.
                            <?php endif; ?>
                        </span>
                    </span>
                </label>
            </div>
        </div>

        <div class="st-panel">
            <h3>Loan notification recipients</h3>
            <div class="in">
                <p class="d">
                    Staff addresses that receive an email when a loan is applied for, approved, or disbursed. One per
                    line, or comma-separated. Leave it empty and nobody is told.
                </p>

                <div class="hfld">
                    <label for="loan_notification_emails">Recipients</label>
                    <textarea id="loan_notification_emails" name="loan_notification_emails" rows="4"
                              placeholder="loans@example.com&#10;manager@example.com"><?= e(implode("\n", $settings['loan_notification_emails'])) ?></textarea>
                    <?php if (validation_error('loan_notification_emails') !== ''): ?>
                        <div class="field-error-message"><?= validation_error('loan_notification_emails') ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <button type="submit" class="hsubmit" style="max-width:220px;" data-loading-text="Saving…">Save settings</button>
    </form>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
