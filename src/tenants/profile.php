<?php

declare(strict_types=1);

/**
 * src/tenants/profile.php (GET /tenants/profile)
 *
 * The SACCO's own particulars — the name, registration number and contact details that
 * appear on member statements and the public sign-up page.
 *
 * This is the SACCO looking at ITSELF. It is not the platform provisioning screen: an
 * admin here edits their own organisation, never anyone else's.
 *
 * Currency and subdomain are shown but not editable here. Currency is fixed once money
 * exists (see Settings, which explains why); the subdomain is the SACCO's address on
 * the internet, and changing it would break every bookmark and every saved link at
 * once.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Csrf;
use App\Core\Database;
use App\Core\TenantContext;

require_login();
require_permission('settings.manage');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$row = Database::raw(
    'SELECT name, registration_no, currency_code, slug FROM tenants WHERE id = :id',
    ['id' => $tenant->id()]
)->fetch();

$contactEmail = (string) $tenant->setting('contact_email', '');
$contactPhone = (string) $tenant->setting('contact_phone', '');
$physicalAddress = (string) $tenant->setting('physical_address', '');

$pageTitle = 'SACCO profile';
$activeNavItem = 'settings';
$successMessage = flash_get('tenant_profile_success');
$errorMessage = flash_get('tenant_profile_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/settings.css">

<main class="app-content st" id="main-content">

    <div class="st-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/></svg>
                SACCO profile
            </h1>
            <p>Your organisation's details, as members see them.</p>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="st-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="st-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <form method="POST" action="/tenants/profile" data-guard-resubmit novalidate>
        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('tenants.profile')) ?>">

        <div class="st-panel">
            <h3>Identity</h3>
            <div class="in">
                <div class="hfld">
                    <label for="name">SACCO name</label>
                    <input type="text" id="name" name="name" value="<?= e((string) $row['name']) ?>"
                           maxlength="150" required autocomplete="off">
                    <div class="hint">Appears at the top of every statement and receipt a member receives.</div>
                    <?php if (validation_error('name') !== ''): ?>
                        <div class="field-error-message"><?= validation_error('name') ?></div>
                    <?php endif; ?>
                </div>

                <div class="hfld">
                    <label for="registration_no">Registration number
                        <span class="st-muted" style="font-weight:400;">(optional)</span></label>
                    <input type="text" id="registration_no" name="registration_no"
                           value="<?= e((string) ($row['registration_no'] ?? '')) ?>" maxlength="100" autocomplete="off"
                           placeholder="e.g. P.7891/RCS">
                    <div class="hint">Your UMRA / Registrar of Co-operatives number. Print it on official documents.</div>
                </div>
            </div>
        </div>

        <div class="st-panel">
            <h3>How members reach you</h3>
            <div class="in">
                <p class="d">
                    Shown on statements and on the public sign-up page. A member who spots something wrong on their
                    statement needs to know how to tell you &mdash; leave these blank and they have nowhere to turn but
                    the physical office.
                </p>

                <div class="st-grid-2">
                    <div class="hfld">
                        <label for="contact_email">Contact email</label>
                        <input type="email" id="contact_email" name="contact_email" value="<?= e($contactEmail) ?>"
                               maxlength="150" autocomplete="off" placeholder="info@yoursacco.co.ug">
                        <?php if (validation_error('contact_email') !== ''): ?>
                            <div class="field-error-message"><?= validation_error('contact_email') ?></div>
                        <?php endif; ?>
                    </div>

                    <div class="hfld">
                        <label for="contact_phone">Contact phone</label>
                        <input type="text" id="contact_phone" name="contact_phone" value="<?= e($contactPhone) ?>"
                               maxlength="30" autocomplete="off" placeholder="+256 700 000 000">
                        <?php if (validation_error('contact_phone') !== ''): ?>
                            <div class="field-error-message"><?= validation_error('contact_phone') ?></div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="hfld">
                    <label for="physical_address">Physical address</label>
                    <input type="text" id="physical_address" name="physical_address" value="<?= e($physicalAddress) ?>"
                           maxlength="255" autocomplete="off" placeholder="Plot 12, Butemba Road, Kyankwanzi">
                </div>
            </div>
        </div>

        <div class="st-panel">
            <h3>Fixed</h3>
            <div class="in">
                <div class="st-grid-2">
                    <div class="hfld">
                        <label>Currency</label>
                        <input type="text" value="<?= e((string) $row['currency_code']) ?>" disabled>
                        <div class="hint">Fixed once money has been recorded &mdash; changing it would relabel every historical balance. See Settings.</div>
                    </div>

                    <div class="hfld">
                        <label>Web address</label>
                        <input type="text" value="<?= e((string) $row['slug']) ?>" disabled>
                        <div class="hint">Your subdomain. Changing it would break every bookmark and saved link at once.</div>
                    </div>
                </div>
            </div>
        </div>

        <button type="submit" class="hsubmit" style="max-width:220px;" data-loading-text="Saving…">Save profile</button>
    </form>
</main>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
