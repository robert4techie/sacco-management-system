<?php

declare(strict_types=1);

/**
 * src/join.php  (public route: GET /join)
 *
 * The public "Become a member" application form, linked from the SACCO's
 * website. No login required — the tenant is resolved from the subdomain the
 * visitor arrived on, so the application is filed against the right SACCO
 * automatically. The visitor supplies their personal details and uploads the
 * four required documents (passport photo, national ID, signature, proof of
 * address). Submitting creates a pending_approval application that staff
 * review through the normal maker-checker flow; no member number or account
 * is granted here.
 *
 * Hardening (a public form is an open attack surface): a session-issued CSRF
 * token, a hidden honeypot field, and server-side rate limiting (in the
 * action). This page renders a standalone layout rather than the authenticated
 * app shell.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/flash.php';

use App\Core\Csrf;
use App\Core\TenantContext;

$tenant = TenantContext::current();
$saccoName = $tenant->name();

$errors = flash_get('errors') ?? [];
$old = flash_get('old_input') ?? [];
$oldv = static fn (string $k): string => htmlspecialchars((string) ($old[$k] ?? ''), ENT_QUOTES, 'UTF-8');
$err = static fn (string $k): string => isset($errors[$k]) ? htmlspecialchars((string) $errors[$k], ENT_QUOTES, 'UTF-8') : '';

$csrfToken = Csrf::token('members.self_register');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Become a member · <?= e($saccoName) ?></title>
    <style>
        :root { --brand: #1f7a4d; --brand-dark: #155c39; --border: #d9ddd7; --muted: #6b7280; --bg: #f6f8f5; --text: #1a1f1c; --danger: #b51d1d; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); line-height: 1.5; }
        .wrap { max-width: 640px; margin: 0 auto; padding: 32px 20px 64px; }
        .card { background: #fff; border: 1px solid var(--border); border-radius: 14px; padding: 32px; }
        h1 { font-size: 26px; margin: 0 0 6px; }
        .sub { color: var(--muted); margin: 0 0 28px; font-size: 15px; }
        .brandbar { display: flex; align-items: center; gap: 10px; margin-bottom: 24px; }
        .brandbar .dot { width: 34px; height: 34px; border-radius: 9px; background: var(--brand); }
        .brandbar .name { font-weight: 700; font-size: 17px; }
        fieldset { border: none; padding: 0; margin: 0 0 24px; }
        legend { font-size: 13px; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); font-weight: 700; margin-bottom: 12px; padding: 0; }
        .row { display: flex; gap: 14px; }
        .row > .fg { flex: 1; }
        .fg { margin-bottom: 16px; }
        label { display: block; font-size: 13.5px; font-weight: 600; margin-bottom: 5px; }
        label .opt { color: var(--muted); font-weight: 400; }
        input, select { width: 100%; padding: 10px 12px; border: 1.5px solid var(--border); border-radius: 8px; font-size: 15px; font-family: inherit; background: #fff; }
        input[type="file"] { padding: 8px; font-size: 13px; background: var(--bg); }
        input:focus, select:focus { outline: none; border-color: var(--brand); }
        .field-error { border-color: var(--danger); }
        .msg { color: var(--danger); font-size: 12.5px; margin-top: 4px; }
        .hint { color: var(--muted); font-size: 12.5px; margin-top: 4px; }
        .alert { background: #fdeaea; border: 1px solid #f3c2c2; color: #8a1c1c; padding: 12px 14px; border-radius: 9px; font-size: 14px; margin-bottom: 20px; }
        .honey { position: absolute; left: -5000px; height: 0; overflow: hidden; }
        button { width: 100%; padding: 13px; background: var(--brand); color: #fff; border: none; border-radius: 9px; font-size: 15.5px; font-weight: 600; cursor: pointer; margin-top: 8px; }
        button:hover { background: var(--brand-dark); }
        .foot { text-align: center; color: var(--muted); font-size: 12.5px; margin-top: 20px; }
        .req { color: var(--brand); }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="brandbar"><div class="dot"></div><div class="name"><?= e($saccoName) ?></div></div>
        <div class="card">
            <h1>Become a member</h1>
            <p class="sub">Apply to join <?= e($saccoName) ?>. Your application will be reviewed by our team, and we'll get in touch once it's approved. Fields marked <span class="req">*</span> are required.</p>

            <?php if ($err('general') !== ''): ?><div class="alert"><?= $err('general') ?></div><?php endif; ?>

            <form method="POST" action="/join" enctype="multipart/form-data" novalidate>
                <input type="hidden" name="_csrf_token" value="<?= e($csrfToken) ?>">
                <!-- Honeypot: real users never fill this; bots often do. -->
                <div class="honey" aria-hidden="true"><label>Leave this field empty<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

                <fieldset>
                    <legend>Personal details</legend>
                    <div class="row">
                        <div class="fg"><label>First name <span class="req">*</span></label><input type="text" name="first_name" value="<?= $oldv('first_name') ?>" maxlength="100" class="<?= $err('first_name') ? 'field-error' : '' ?>"><?php if ($err('first_name')): ?><div class="msg"><?= $err('first_name') ?></div><?php endif; ?></div>
                        <div class="fg"><label>Last name <span class="req">*</span></label><input type="text" name="last_name" value="<?= $oldv('last_name') ?>" maxlength="100" class="<?= $err('last_name') ? 'field-error' : '' ?>"><?php if ($err('last_name')): ?><div class="msg"><?= $err('last_name') ?></div><?php endif; ?></div>
                    </div>
                    <div class="row">
                        <div class="fg"><label>Date of birth <span class="req">*</span></label><input type="date" name="date_of_birth" value="<?= $oldv('date_of_birth') ?>" class="<?= $err('date_of_birth') ? 'field-error' : '' ?>"><?php if ($err('date_of_birth')): ?><div class="msg"><?= $err('date_of_birth') ?></div><?php endif; ?></div>
                        <div class="fg"><label>Gender <span class="req">*</span></label>
                            <select name="gender" class="<?= $err('gender') ? 'field-error' : '' ?>">
                                <option value="">Choose…</option>
                                <?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other'] as $v => $l): ?>
                                    <option value="<?= $v ?>" <?= ($old['gender'] ?? '') === $v ? 'selected' : '' ?>><?= $l ?></option>
                                <?php endforeach; ?>
                            </select><?php if ($err('gender')): ?><div class="msg"><?= $err('gender') ?></div><?php endif; ?>
                        </div>
                    </div>
                    <div class="fg"><label>National ID number <span class="req">*</span></label><input type="text" name="national_id" value="<?= $oldv('national_id') ?>" maxlength="30" class="<?= $err('national_id') ? 'field-error' : '' ?>"><?php if ($err('national_id')): ?><div class="msg"><?= $err('national_id') ?></div><?php endif; ?></div>
                </fieldset>

                <fieldset>
                    <legend>Contact</legend>
                    <div class="row">
                        <div class="fg"><label>Phone <span class="req">*</span></label><input type="text" name="phone" value="<?= $oldv('phone') ?>" maxlength="30" class="<?= $err('phone') ? 'field-error' : '' ?>"><?php if ($err('phone')): ?><div class="msg"><?= $err('phone') ?></div><?php endif; ?></div>
                        <div class="fg"><label>Email <span class="opt">(optional)</span></label><input type="email" name="email" value="<?= $oldv('email') ?>" maxlength="150" class="<?= $err('email') ? 'field-error' : '' ?>"><?php if ($err('email')): ?><div class="msg"><?= $err('email') ?></div><?php endif; ?></div>
                    </div>
                    <div class="fg"><label>Physical address <span class="req">*</span></label><input type="text" name="physical_address" value="<?= $oldv('physical_address') ?>" maxlength="255" class="<?= $err('physical_address') ? 'field-error' : '' ?>"><?php if ($err('physical_address')): ?><div class="msg"><?= $err('physical_address') ?></div><?php endif; ?></div>
                </fieldset>

                <fieldset>
                    <legend>Next of kin</legend>
                    <div class="row">
                        <div class="fg"><label>Full name <span class="req">*</span></label><input type="text" name="next_of_kin_name" value="<?= $oldv('next_of_kin_name') ?>" maxlength="150" class="<?= $err('next_of_kin_name') ? 'field-error' : '' ?>"><?php if ($err('next_of_kin_name')): ?><div class="msg"><?= $err('next_of_kin_name') ?></div><?php endif; ?></div>
                        <div class="fg"><label>Phone <span class="req">*</span></label><input type="text" name="next_of_kin_phone" value="<?= $oldv('next_of_kin_phone') ?>" maxlength="30" class="<?= $err('next_of_kin_phone') ? 'field-error' : '' ?>"><?php if ($err('next_of_kin_phone')): ?><div class="msg"><?= $err('next_of_kin_phone') ?></div><?php endif; ?></div>
                    </div>
                </fieldset>

                <fieldset>
                    <legend>Documents</legend>
                    <p class="hint" style="margin-top:-4px;margin-bottom:14px;">Clear photos or scans, JPG or PNG, up to 5&nbsp;MB each.</p>
                    <div class="fg"><label>Passport photo <span class="req">*</span></label><input type="file" name="photo" accept="image/jpeg,image/png"><?php if ($err('photo')): ?><div class="msg"><?= $err('photo') ?></div><?php endif; ?></div>
                    <div class="fg"><label>National ID (front) <span class="req">*</span></label><input type="file" name="id_document" accept="image/jpeg,image/png"><?php if ($err('id_document')): ?><div class="msg"><?= $err('id_document') ?></div><?php endif; ?></div>
                    <div class="fg"><label>Signature specimen <span class="req">*</span></label><input type="file" name="signature" accept="image/jpeg,image/png"><?php if ($err('signature')): ?><div class="msg"><?= $err('signature') ?></div><?php endif; ?></div>
                    <div class="fg"><label>Proof of address <span class="req">*</span></label><input type="file" name="proof_of_address" accept="image/jpeg,image/png"><?php if ($err('proof_of_address')): ?><div class="msg"><?= $err('proof_of_address') ?></div><?php endif; ?><div class="hint">e.g. a recent utility bill or bank statement showing your address.</div></div>
                </fieldset>

                <button type="submit">Submit application</button>
            </form>
        </div>
        <p class="foot">Already a member? Please contact <?= e($saccoName) ?> directly for account access.</p>
    </div>
</body>
</html>
