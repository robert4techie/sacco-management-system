<?php

declare(strict_types=1);

/**
 * src/portal/profile.php (GET /portal/profile)
 *
 * The member's own profile details (read-only) plus a link to change their
 * portal password. Contact-detail changes are intentionally not self-service
 * here — those go through staff so KYC records stay controlled.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/portal_auth_check.php';

use App\Core\TenantContext;

require_member_login();

$tenant = TenantContext::current();
$member = load_current_member();

$pageTitle = 'Profile';
$activePortalNav = 'profile';

$fields = [
    'Member number' => $member['member_no'],
    'Name' => $member['first_name'] . ' ' . $member['last_name'],
    'National ID' => $member['national_id'],
    'Phone' => $member['phone'],
    'Email' => $member['email'] ?: '—',
];
if (!empty($member['physical_address'])) {
    $fields['Address'] = $member['physical_address'];
}
if (!empty($member['date_of_birth'])) {
    $fields['Date of birth'] = $member['date_of_birth'];
}
$fields['Member since'] = $member['created_at'];

require __DIR__ . '/../../includes/layouts/portal_header.php';
?>
    <h1 class="page-title">Profile</h1>
    <p class="page-sub">Your membership details.</p>

    <div class="card" style="max-width: 520px; margin-bottom: 20px;">
        <table style="width: 100%; border-collapse: collapse;">
            <?php foreach ($fields as $label => $value): ?>
                <tr style="border-bottom: 1px solid var(--border);">
                    <td style="padding: 11px 0; color: var(--muted); font-size: 13.5px; width: 160px;"><?= e($label) ?></td>
                    <td style="padding: 11px 0; font-size: 14.5px;"><?= e((string) $value) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <p style="font-size: 12.5px; color: var(--muted); margin: 16px 0 0;">To update your contact details, please contact <?= e($tenant->name()) ?>.</p>
    </div>

    <div class="card" style="max-width: 520px; margin-bottom: 20px;">
        <h2 style="font-size: 15px; margin: 0 0 6px;">Statements</h2>
        <p style="font-size: 13.5px; color: var(--muted); margin: 0 0 14px;">Download a PDF statement of your savings accounts and transactions.</p>
        <a href="/portal/statement" style="text-decoration: none; font-weight: 600; font-size: 14px;">Download savings statement (PDF) &rarr;</a>
    </div>

    <div class="card" style="max-width: 520px;">
        <h2 style="font-size: 15px; margin: 0 0 6px;">Security</h2>
        <p style="font-size: 13.5px; color: var(--muted); margin: 0 0 14px;">Keep your account secure by using a strong, unique password.</p>
        <a href="/portal/change_password" style="text-decoration: none; font-weight: 600; font-size: 14px;">Change password &rarr;</a>
    </div>
<?php require __DIR__ . '/../../includes/layouts/portal_footer.php'; ?>
