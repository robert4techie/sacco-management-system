<?php

declare(strict_types=1);

/**
 * src/members/register.php — staff member registration (multi-step wizard).
 *
 * Four steps: Personal → Contact & Next of Kin → Documents → Review. The steps
 * are panes of ONE form, not four separate posts: the browser sends everything
 * in a single multipart request at the end, so a half-registered member can't
 * exist if someone closes the tab at step 3.
 *
 * The wizard, inline validation, photo preview and phone formatting all live in
 * /js/member-register.js (CSP forbids inline scripts). With JavaScript
 * unavailable the panes simply all render as one long scrolling form and the
 * submit button still works — nothing here depends on JS to be usable.
 *
 * Client-side validation is a convenience, never a control: register_action.php
 * re-validates everything, re-checks the branch belongs to this tenant, enforces
 * the 18+ rule, and treats every upload as hostile until FileUploadHandler has
 * re-encoded it.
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
require_permission('members.register');

$tenant = TenantContext::current();
$currentUser = load_current_user();

$branches = Database::scoped(
    "SELECT id, name FROM branches WHERE {tenant_scope} ORDER BY name"
)->fetchAll();

$errorMessage = flash_get('members_error');
$fieldErrors = flash_get('members_field_errors') ?? [];
$old = flash_get('old_input') ?? [];

$pageTitle = 'Register member';
$activeNavItem = 'members';

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<style>
.wiz { --g900:#1b5e20; --g800:#2e7d32; --g700:#388e3c; --g600:#43a047; --g100:#e8f5e9;
       --w-line:#e2e8f0; --w-muted:#64748b; --w-ink:#0f172a; --w-err:#c62828;
       --w-radius:14px; --w-shadow:0 1px 2px rgba(15,23,42,.04),0 4px 16px rgba(15,23,42,.06); }
.wiz-back { display:inline-flex; align-items:center; gap:6px; color:var(--w-muted); text-decoration:none; font-size:.83rem; margin-bottom:14px; }
.wiz-back:hover { color:var(--g800); }
.wiz-back svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }

/* Header */
.wiz-head { background:linear-gradient(135deg,var(--g900) 0%,var(--g700) 100%); border-radius:var(--w-radius);
            padding:24px 28px; margin-bottom:18px; box-shadow:0 6px 22px rgba(27,94,32,.22); }
.wiz-head h1 { color:#fff; font-size:1.5rem; font-weight:800; margin:0; display:flex; align-items:center; gap:10px; }
.wiz-head h1 svg { width:21px; height:21px; opacity:.9; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.wiz-head p { color:rgba(255,255,255,.8); font-size:.88rem; margin:5px 0 0; }

/* Stepper */
.wiz-steps { display:flex; align-items:flex-start; gap:0; margin-bottom:20px; }
.wiz-step { flex:1; display:flex; flex-direction:column; align-items:center; position:relative; }
.wiz-step::before, .wiz-step::after { content:""; position:absolute; top:16px; height:2px; background:var(--w-line); z-index:0; }
.wiz-step::before { left:0; width:50%; }
.wiz-step::after  { right:0; width:50%; }
.wiz-step:first-child::before, .wiz-step:last-child::after { display:none; }
.wiz-step.done::before, .wiz-step.done::after, .wiz-step.active::before { background:var(--g600); }
.wiz-dot { width:34px; height:34px; border-radius:50%; background:#fff; border:2px solid var(--w-line); color:var(--w-muted);
           display:flex; align-items:center; justify-content:center; font-weight:800; font-size:.85rem; z-index:1; transition:all .25s; }
.wiz-step.active .wiz-dot { border-color:var(--g600); background:var(--g600); color:#fff; box-shadow:0 0 0 4px rgba(67,160,71,.16); }
.wiz-step.done .wiz-dot { border-color:var(--g600); background:var(--g600); color:#fff; }
.wiz-dot svg { width:15px; height:15px; fill:none; stroke:currentColor; stroke-width:3; stroke-linecap:round; stroke-linejoin:round; }
.wiz-slabel { font-size:.75rem; font-weight:600; color:var(--w-muted); margin-top:7px; text-align:center; }
.wiz-step.active .wiz-slabel { color:var(--g800); }

/* Card + panes */
.wiz-card { background:#fff; border:1px solid var(--w-line); border-radius:var(--w-radius); box-shadow:var(--w-shadow); overflow:hidden; }
.wiz-pane { padding:24px 26px; }
.wiz-pane[hidden] { display:none; }
.wiz-sec { display:flex; align-items:center; gap:8px; font-size:.9rem; font-weight:700; color:var(--g800);
           padding-bottom:10px; margin-bottom:18px; border-bottom:1px solid var(--w-line); }
.wiz-sec svg { width:16px; height:16px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }

.wiz-grid { display:grid; grid-template-columns:1fr 1fr; gap:16px 18px; }
.wiz-grid.cols-3 { grid-template-columns:repeat(3,1fr); }
@media (max-width:780px) { .wiz-grid, .wiz-grid.cols-3 { grid-template-columns:1fr; } }
.fg { display:flex; flex-direction:column; }
.fg.span-2 { grid-column:span 2; }
@media (max-width:780px) { .fg.span-2 { grid-column:span 1; } }
.fg label { font-size:.8rem; font-weight:600; color:#334155; margin-bottom:6px; }
.fg .req { color:var(--w-err); }
.fg .opt { color:var(--w-muted); font-weight:400; }
.fg input[type=text], .fg input[type=email], .fg input[type=tel], .fg input[type=date], .fg select, .fg textarea {
    padding:10px 12px; border:1.5px solid #d7e0d8; border-radius:9px; font-size:.88rem; font-family:inherit;
    background:#fff; transition:border-color .18s, box-shadow .18s; width:100%; }
.fg input:focus, .fg select:focus, .fg textarea:focus { outline:none; border-color:var(--g600); box-shadow:0 0 0 3px rgba(67,160,71,.13); }
.fg.invalid input, .fg.invalid select { border-color:var(--w-err); background:#fff6f6; }
.fg-err { display:none; align-items:center; gap:5px; color:var(--w-err); font-size:.75rem; margin-top:5px; }
.fg-err.show { display:flex; }
.fg-hint { font-size:.73rem; color:var(--w-muted); margin-top:5px; }

/* Upload + photo preview */
.up { display:flex; align-items:center; gap:14px; }
.up-prev { width:84px; height:84px; border-radius:12px; border:2px dashed #cbd5e1; background:#f8fafb;
           display:flex; align-items:center; justify-content:center; color:#94a3b8; overflow:hidden; flex-shrink:0; }
.up-prev img { width:100%; height:100%; object-fit:cover; }
.up-prev svg { width:24px; height:24px; fill:none; stroke:currentColor; stroke-width:1.6; }
.up-btn { display:inline-flex; align-items:center; gap:7px; padding:9px 14px; border:1.5px dashed var(--g600);
          border-radius:9px; cursor:pointer; font-size:.82rem; color:var(--g800); background:#fff; transition:all .18s; font-weight:600; }
.up-btn:hover { background:var(--g100); }
.up-btn input { display:none; }
.up-btn svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.up-name { font-size:.76rem; color:var(--w-muted); margin-top:6px; word-break:break-all; }

/* Review */
.rev-grid { display:grid; grid-template-columns:1fr 1fr; gap:0 24px; }
@media (max-width:780px) { .rev-grid { grid-template-columns:1fr; } }
.rev-row { display:flex; gap:12px; padding:9px 0; border-bottom:1px solid #f1f5f9; }
.rev-row .l { width:130px; flex-shrink:0; font-size:.78rem; color:var(--w-muted); }
.rev-row .v { font-size:.85rem; color:var(--w-ink); font-weight:500; word-break:break-word; }
.rev-note { background:#e8f5e9; border:1px solid #a5d6a7; color:#1b5e20; border-radius:10px; padding:12px 15px; font-size:.84rem; margin-top:18px; }

/* Footer nav */
.wiz-foot { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:16px 26px;
            border-top:1px solid var(--w-line); background:#f8fafb; }
.wiz-count { font-size:.78rem; color:var(--w-muted); }
.wiz-nav { display:flex; gap:9px; }
.wb { display:inline-flex; align-items:center; gap:7px; padding:10px 18px; border:none; border-radius:9px;
      font-size:.85rem; font-weight:600; font-family:inherit; cursor:pointer; transition:all .18s; text-decoration:none; }
.wb svg { width:14px; height:14px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.wb-primary { background:var(--g700); color:#fff; } .wb-primary:hover { background:var(--g800); }
.wb-ghost { background:#fff; color:#475569; border:1.5px solid #d7e0d8; } .wb-ghost:hover { background:#f1f5f9; }
.wb:disabled { opacity:.45; cursor:not-allowed; }

.w-alert { border-radius:10px; padding:12px 15px; font-size:.86rem; margin-bottom:16px; background:#ffebee; border:1px solid #ef9a9a; color:#b71c1c; }
</style>

<main class="app-content wiz" id="main-content">

    <a href="/members/list" class="wiz-back">
        <svg viewBox="0 0 24 24"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        Back to members
    </a>

    <div class="wiz-head">
        <h1>
            <svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>
            Register a member
        </h1>
        <p>They'll be created as <strong>pending approval</strong> — a different manager must approve them before they can transact.</p>
    </div>

    <?php if ($errorMessage !== null): ?>
        <div class="w-alert"><?= e($errorMessage) ?></div>
    <?php endif; ?>

    <!-- Stepper -->
    <div class="wiz-steps" id="wiz-steps">
        <?php
        $stepLabels = ['Personal', 'Contact & kin', 'Documents', 'Review'];
        foreach ($stepLabels as $i => $label):
        ?>
            <div class="wiz-step<?= $i === 0 ? ' active' : '' ?>" data-step="<?= $i ?>">
                <div class="wiz-dot"><span class="wiz-num"><?= $i + 1 ?></span></div>
                <div class="wiz-slabel"><?= e($label) ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <form class="wiz-card" method="POST" action="/members/register" enctype="multipart/form-data" id="wiz-form" novalidate>
        <input type="hidden" name="_csrf_token" value="<?= e(Csrf::token('members.register')) ?>">

        <!-- ── STEP 1: Personal ─────────────────────────────────── -->
        <section class="wiz-pane" data-pane="0">
            <div class="wiz-sec">
                <svg viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                Personal details
            </div>
            <div class="wiz-grid">
                <div class="fg" data-field="first_name">
                    <label for="first_name">First name <span class="req">*</span></label>
                    <input type="text" id="first_name" name="first_name" maxlength="100" required
                           value="<?= e((string) ($old['first_name'] ?? '')) ?>" placeholder="e.g. Grace" autocomplete="given-name">
                    <span class="fg-err" data-msg><?= e((string) ($fieldErrors['first_name'] ?? '')) ?></span>
                </div>
                <div class="fg" data-field="last_name">
                    <label for="last_name">Last name <span class="req">*</span></label>
                    <input type="text" id="last_name" name="last_name" maxlength="100" required
                           value="<?= e((string) ($old['last_name'] ?? '')) ?>" placeholder="e.g. Achieng" autocomplete="family-name">
                    <span class="fg-err" data-msg><?= e((string) ($fieldErrors['last_name'] ?? '')) ?></span>
                </div>
                <div class="fg" data-field="national_id">
                    <label for="national_id">National ID <span class="req">*</span></label>
                    <input type="text" id="national_id" name="national_id" maxlength="30" required
                           value="<?= e((string) ($old['national_id'] ?? '')) ?>" placeholder="e.g. CM90012345ABC">
                    <span class="fg-err" data-msg><?= e((string) ($fieldErrors['national_id'] ?? '')) ?></span>
                </div>
                <div class="fg" data-field="date_of_birth">
                    <label for="date_of_birth">Date of birth <span class="opt">(optional)</span></label>
                    <input type="date" id="date_of_birth" name="date_of_birth"
                           value="<?= e((string) ($old['date_of_birth'] ?? '')) ?>" max="<?= e(date('Y-m-d')) ?>">
                    <span class="fg-hint">Members must be 18 or older.</span>
                    <span class="fg-err" data-msg><?= e((string) ($fieldErrors['date_of_birth'] ?? '')) ?></span>
                </div>
                <div class="fg" data-field="gender">
                    <label for="gender">Gender <span class="opt">(optional)</span></label>
                    <select id="gender" name="gender">
                        <option value="">Prefer not to say</option>
                        <?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other'] as $v => $l): ?>
                            <option value="<?= e($v) ?>" <?= ($old['gender'] ?? '') === $v ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fg" data-field="occupation">
                    <label for="occupation">Occupation <span class="opt">(optional)</span></label>
                    <input type="text" id="occupation" name="occupation" maxlength="120"
                           value="<?= e((string) ($old['occupation'] ?? '')) ?>" placeholder="e.g. Trader, Teacher">
                    <span class="fg-hint">Helps assess loan affordability later.</span>
                </div>
            </div>
        </section>

        <!-- ── STEP 2: Contact & next of kin ────────────────────── -->
        <section class="wiz-pane" data-pane="1" hidden>
            <div class="wiz-sec">
                <svg viewBox="0 0 24 24"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                Contact details
            </div>
            <div class="wiz-grid">
                <div class="fg" data-field="phone">
                    <label for="phone">Phone <span class="req">*</span></label>
                    <input type="tel" id="phone" name="phone" required inputmode="tel"
                           value="<?= e((string) ($old['phone'] ?? '')) ?>" placeholder="0772 123 456" autocomplete="tel">
                    <span class="fg-hint">Ugandan mobile. Saved in +256 format.</span>
                    <span class="fg-err" data-msg><?= e((string) ($fieldErrors['phone'] ?? '')) ?></span>
                </div>
                <div class="fg" data-field="email">
                    <label for="email">Email <span class="opt">(optional)</span></label>
                    <input type="email" id="email" name="email"
                           value="<?= e((string) ($old['email'] ?? '')) ?>" placeholder="name@example.com" autocomplete="email">
                    <span class="fg-hint">Needed if they'll use the member portal.</span>
                    <span class="fg-err" data-msg><?= e((string) ($fieldErrors['email'] ?? '')) ?></span>
                </div>
                <div class="fg span-2" data-field="physical_address">
                    <label for="physical_address">Physical address <span class="opt">(optional)</span></label>
                    <input type="text" id="physical_address" name="physical_address" maxlength="255"
                           value="<?= e((string) ($old['physical_address'] ?? '')) ?>" placeholder="Village / street, parish, district">
                </div>
                <?php if ($branches !== []): ?>
                    <div class="fg" data-field="branch_id">
                        <label for="branch_id">Branch <span class="opt">(optional)</span></label>
                        <select id="branch_id" name="branch_id">
                            <option value="">Unassigned</option>
                            <?php foreach ($branches as $b): ?>
                                <option value="<?= (int) $b['id'] ?>" <?= (string) ($old['branch_id'] ?? '') === (string) $b['id'] ? 'selected' : '' ?>>
                                    <?= e($b['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <div class="wiz-sec" style="margin-top:26px;">
                <svg viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/></svg>
                Next of kin
            </div>
            <div class="wiz-grid cols-3">
                <div class="fg" data-field="next_of_kin_name">
                    <label for="next_of_kin_name">Full name <span class="opt">(optional)</span></label>
                    <input type="text" id="next_of_kin_name" name="next_of_kin_name" maxlength="120"
                           value="<?= e((string) ($old['next_of_kin_name'] ?? '')) ?>" placeholder="e.g. John Achieng">
                </div>
                <div class="fg" data-field="next_of_kin_phone">
                    <label for="next_of_kin_phone">Phone <span class="opt">(optional)</span></label>
                    <input type="tel" id="next_of_kin_phone" name="next_of_kin_phone" inputmode="tel"
                           value="<?= e((string) ($old['next_of_kin_phone'] ?? '')) ?>" placeholder="0772 123 456">
                    <span class="fg-err" data-msg><?= e((string) ($fieldErrors['next_of_kin_phone'] ?? '')) ?></span>
                </div>
                <div class="fg" data-field="next_of_kin_relationship">
                    <label for="next_of_kin_relationship">Relationship <span class="opt">(optional)</span></label>
                    <input type="text" id="next_of_kin_relationship" name="next_of_kin_relationship" maxlength="60"
                           value="<?= e((string) ($old['next_of_kin_relationship'] ?? '')) ?>" placeholder="e.g. Spouse">
                </div>
            </div>
        </section>

        <!-- ── STEP 3: Documents ────────────────────────────────── -->
        <section class="wiz-pane" data-pane="2" hidden>
            <div class="wiz-sec">
                <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                Photo &amp; documents
            </div>
            <p style="font-size:.83rem; color:var(--w-muted); margin:-8px 0 20px;">
                All optional at registration, but a photo and ID make approval much faster. JPG or PNG, up to 5&nbsp;MB each.
            </p>

            <div class="wiz-grid">
                <div class="fg" data-field="photo">
                    <label>Member photo</label>
                    <div class="up">
                        <div class="up-prev" id="prev-photo">
                            <svg viewBox="0 0 24 24"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                        </div>
                        <div>
                            <label class="up-btn">
                                <svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                                Choose photo
                                <input type="file" name="photo" id="photo" accept="image/jpeg,image/png" data-preview="prev-photo">
                            </label>
                            <div class="up-name" data-name-for="photo"></div>
                        </div>
                    </div>
                </div>

                <div class="fg" data-field="id_document">
                    <label>National ID document</label>
                    <div class="up">
                        <div class="up-prev" id="prev-id">
                            <svg viewBox="0 0 24 24"><rect x="2" y="4" width="20" height="16" rx="2"/><circle cx="8" cy="10" r="2"/><line x1="14" y1="9" x2="18" y2="9"/><line x1="14" y1="13" x2="18" y2="13"/></svg>
                        </div>
                        <div>
                            <label class="up-btn">
                                <svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                                Choose file
                                <input type="file" name="id_document" id="id_document" accept="image/jpeg,image/png" data-preview="prev-id">
                            </label>
                            <div class="up-name" data-name-for="id_document"></div>
                        </div>
                    </div>
                </div>

                <div class="fg" data-field="signature">
                    <label>Signature specimen</label>
                    <div class="up">
                        <div class="up-prev" id="prev-sig">
                            <svg viewBox="0 0 24 24"><path d="M3 17c3-6 6 6 9 0s6-6 9 0"/></svg>
                        </div>
                        <div>
                            <label class="up-btn">
                                <svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                                Choose file
                                <input type="file" name="signature" id="signature" accept="image/jpeg,image/png" data-preview="prev-sig">
                            </label>
                            <div class="up-name" data-name-for="signature"></div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ── STEP 4: Review ───────────────────────────────────── -->
        <section class="wiz-pane" data-pane="3" hidden>
            <div class="wiz-sec">
                <svg viewBox="0 0 24 24"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                Review before submitting
            </div>
            <div class="rev-grid" id="wiz-review"></div>
            <div class="rev-note">
                On submit this member is created as <strong>pending approval</strong>. A manager other than you must approve them —
                and only then is their savings account opened.
            </div>
        </section>

        <!-- Footer nav -->
        <div class="wiz-foot">
            <span class="wiz-count" id="wiz-count">Step 1 of 4</span>
            <div class="wiz-nav">
                <button type="button" class="wb wb-ghost" id="wiz-prev" disabled>
                    <svg viewBox="0 0 24 24"><polyline points="15 18 9 12 15 6"/></svg>
                    Back
                </button>
                <button type="button" class="wb wb-primary" id="wiz-next">
                    Continue
                    <svg viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                </button>
                <button type="submit" class="wb wb-primary" id="wiz-submit" hidden>
                    <svg viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>
                    Register member
                </button>
            </div>
        </div>
    </form>
</main>

<script src="/js/member-register.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
