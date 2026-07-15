/**
 * member-register.js — the member registration wizard.
 *
 * Drives the four panes of ONE form (Personal → Contact & kin → Documents →
 * Review). Nothing is posted until the final submit, so an abandoned wizard
 * leaves no half-created member behind.
 *
 * Everything here is convenience, not control: register_action.php re-validates
 * every field server-side, re-checks the branch belongs to this tenant, enforces
 * the 18+ rule and re-encodes every upload. If this file fails to load, the
 * panes are all visible and the form still submits — the page degrades to a
 * plain long form rather than becoming unusable.
 *
 * Served from our own origin (CSP script-src 'self'); no inline handlers.
 */
(function () {
    'use strict';

    var TOTAL_STEPS = 4;

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('wiz-form');
        if (!form) return;

        var panes = Array.prototype.slice.call(form.querySelectorAll('.wiz-pane'));
        var steps = Array.prototype.slice.call(document.querySelectorAll('.wiz-step'));
        var btnPrev = document.getElementById('wiz-prev');
        var btnNext = document.getElementById('wiz-next');
        var btnSubmit = document.getElementById('wiz-submit');
        var counter = document.getElementById('wiz-count');
        var review = document.getElementById('wiz-review');

        var current = 0;
        var submitting = false;

        /* ── Validation ──────────────────────────────────────────── */

        // Ugandan mobile: 07XXXXXXXX locally, or +2567XXXXXXXX. Deliberately
        // permissive about spaces/dashes — we normalise before checking.
        function isValidUgPhone(raw) {
            var v = String(raw).replace(/[\s\-()]/g, '');
            return /^\+2567\d{8}$/.test(v) || /^07\d{8}$/.test(v) || /^2567\d{8}$/.test(v);
        }

        function isValidEmail(v) {
            return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(v).trim());
        }

        function isAdult(dateStr) {
            var dob = new Date(dateStr + 'T00:00:00');
            if (isNaN(dob.getTime())) return false;
            var today = new Date();
            if (dob > today) return false;
            var age = today.getFullYear() - dob.getFullYear();
            var m = today.getMonth() - dob.getMonth();
            if (m < 0 || (m === 0 && today.getDate() < dob.getDate())) age--;
            return age >= 18;
        }

        function setError(fieldName, message) {
            var group = form.querySelector('.fg[data-field="' + fieldName + '"]');
            if (!group) return;
            var err = group.querySelector('.fg-err');
            if (message) {
                group.classList.add('invalid');
                if (err) { err.textContent = message; err.classList.add('show'); }
            } else {
                group.classList.remove('invalid');
                if (err) { err.classList.remove('show'); }
            }
        }

        /** Validate one field. Returns an error string, or '' when fine. */
        function checkField(name) {
            var input = form.querySelector('[name="' + name + '"]');
            if (!input) return '';
            var v = (input.value || '').trim();

            switch (name) {
                case 'first_name':
                case 'last_name':
                    if (v === '') return 'This field is required.';
                    if (v.length < 2) return 'Please enter a full name.';
                    return '';
                case 'national_id':
                    if (v === '') return 'National ID is required.';
                    if (v.length < 4) return 'That ID looks too short.';
                    return '';
                case 'phone':
                    if (v === '') return 'Phone number is required.';
                    if (!isValidUgPhone(v)) return 'Enter a valid Ugandan number, e.g. 0772 123 456.';
                    return '';
                case 'next_of_kin_phone':
                    if (v !== '' && !isValidUgPhone(v)) return 'Enter a valid Ugandan number.';
                    return '';
                case 'email':
                    if (v !== '' && !isValidEmail(v)) return 'Enter a valid email address.';
                    return '';
                case 'date_of_birth':
                    if (v !== '' && !isAdult(v)) return 'Member must be 18 or older.';
                    return '';
                default:
                    return '';
            }
        }

        /** Fields that live on each step, for per-step validation. */
        var stepFields = [
            ['first_name', 'last_name', 'national_id', 'date_of_birth'],
            ['phone', 'email', 'next_of_kin_phone'],
            [],
            []
        ];

        function validateStep(index) {
            var names = stepFields[index] || [];
            var firstBad = null;
            names.forEach(function (n) {
                var msg = checkField(n);
                setError(n, msg);
                if (msg && !firstBad) firstBad = n;
            });
            if (firstBad) {
                var el = form.querySelector('[name="' + firstBad + '"]');
                if (el) el.focus();
                return false;
            }
            return true;
        }

        // Live validation: clear the error as soon as the field becomes valid,
        // and re-check on blur. Never shout at someone mid-keystroke.
        Object.keys(stepFields).forEach(function (k) {
            (stepFields[k] || []).forEach(function (name) {
                var input = form.querySelector('[name="' + name + '"]');
                if (!input) return;
                input.addEventListener('blur', function () {
                    setError(name, checkField(name));
                });
                input.addEventListener('input', function () {
                    var group = form.querySelector('.fg[data-field="' + name + '"]');
                    if (group && group.classList.contains('invalid') && checkField(name) === '') {
                        setError(name, '');
                    }
                });
            });
        });

        /* ── Phone: format to +256 on blur ───────────────────────── */
        function normaliseUg(raw) {
            var v = String(raw).replace(/[\s\-()]/g, '');
            if (/^07\d{8}$/.test(v)) return '+256' + v.slice(1);
            if (/^2567\d{8}$/.test(v)) return '+' + v;
            if (/^\+2567\d{8}$/.test(v)) return v;
            return raw;
        }
        ['phone', 'next_of_kin_phone'].forEach(function (name) {
            var input = form.querySelector('[name="' + name + '"]');
            if (!input) return;
            input.addEventListener('blur', function () {
                if (input.value.trim() === '') return;
                input.value = normaliseUg(input.value);
                setError(name, checkField(name));
            });
        });

        /* ── File previews ───────────────────────────────────────── */
        Array.prototype.forEach.call(form.querySelectorAll('input[type="file"][data-preview]'), function (input) {
            input.addEventListener('change', function () {
                var box = document.getElementById(input.getAttribute('data-preview'));
                var nameEl = form.querySelector('[data-name-for="' + input.name + '"]');
                var file = input.files && input.files[0];

                if (!file) {
                    if (nameEl) nameEl.textContent = '';
                    return;
                }
                if (nameEl) {
                    nameEl.textContent = file.name + ' (' + Math.round(file.size / 1024) + ' KB)';
                }
                if (box && /^image\//.test(file.type)) {
                    var reader = new FileReader();
                    reader.onload = function (e) {
                        box.innerHTML = '';
                        var img = document.createElement('img');
                        img.src = e.target.result;
                        img.alt = '';
                        box.appendChild(img);
                    };
                    reader.readAsDataURL(file);
                }
            });
        });

        /* ── Review pane ─────────────────────────────────────────── */
        var reviewSpec = [
            ['first_name', 'First name'],
            ['last_name', 'Last name'],
            ['national_id', 'National ID'],
            ['date_of_birth', 'Date of birth'],
            ['gender', 'Gender'],
            ['occupation', 'Occupation'],
            ['phone', 'Phone'],
            ['email', 'Email'],
            ['physical_address', 'Address'],
            ['branch_id', 'Branch'],
            ['next_of_kin_name', 'Next of kin'],
            ['next_of_kin_phone', 'Kin phone'],
            ['next_of_kin_relationship', 'Relationship']
        ];

        function readable(name) {
            var input = form.querySelector('[name="' + name + '"]');
            if (!input) return '';
            if (input.tagName === 'SELECT') {
                var opt = input.options[input.selectedIndex];
                return opt && opt.value !== '' ? opt.text : '';
            }
            return (input.value || '').trim();
        }

        function buildReview() {
            if (!review) return;
            review.innerHTML = '';
            reviewSpec.forEach(function (pair) {
                var value = readable(pair[0]);
                var row = document.createElement('div');
                row.className = 'rev-row';
                var l = document.createElement('span');
                l.className = 'l';
                l.textContent = pair[1];
                var v = document.createElement('span');
                v.className = 'v';
                v.textContent = value !== '' ? value : '—';
                if (value === '') v.style.color = '#94a3b8';
                row.appendChild(l);
                row.appendChild(v);
                review.appendChild(row);
            });

            // Attached files
            ['photo', 'id_document', 'signature'].forEach(function (n) {
                var input = form.querySelector('[name="' + n + '"]');
                var f = input && input.files && input.files[0];
                var row = document.createElement('div');
                row.className = 'rev-row';
                var l = document.createElement('span');
                l.className = 'l';
                l.textContent = n === 'id_document' ? 'ID document' : (n === 'photo' ? 'Photo' : 'Signature');
                var v = document.createElement('span');
                v.className = 'v';
                v.textContent = f ? f.name : 'Not attached';
                if (!f) v.style.color = '#94a3b8';
                row.appendChild(l);
                row.appendChild(v);
                review.appendChild(row);
            });
        }

        /* ── Step navigation ─────────────────────────────────────── */
        function render() {
            panes.forEach(function (p, i) { p.hidden = i !== current; });

            steps.forEach(function (s, i) {
                s.classList.toggle('active', i === current);
                s.classList.toggle('done', i < current);
                var dot = s.querySelector('.wiz-dot');
                if (!dot) return;
                if (i < current) {
                    dot.innerHTML = '<svg viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"></polyline></svg>';
                } else {
                    dot.innerHTML = '<span class="wiz-num">' + (i + 1) + '</span>';
                }
            });

            if (counter) counter.textContent = 'Step ' + (current + 1) + ' of ' + TOTAL_STEPS;
            if (btnPrev) btnPrev.disabled = current === 0;

            var last = current === TOTAL_STEPS - 1;
            if (btnNext) btnNext.hidden = last;
            if (btnSubmit) btnSubmit.hidden = !last;

            if (last) buildReview();

            var main = document.getElementById('main-content');
            if (main) main.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        if (btnNext) {
            btnNext.addEventListener('click', function () {
                if (!validateStep(current)) return;
                if (current < TOTAL_STEPS - 1) { current++; render(); }
            });
        }
        if (btnPrev) {
            btnPrev.addEventListener('click', function () {
                if (current > 0) { current--; render(); }
            });
        }

        // Let a completed step be revisited by clicking its dot.
        steps.forEach(function (s, i) {
            s.addEventListener('click', function () {
                if (i < current) { current = i; render(); }
            });
        });

        // Enter shouldn't submit from an early step — advance instead.
        form.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter') return;
            if (e.target && e.target.tagName === 'TEXTAREA') return;
            if (current < TOTAL_STEPS - 1) {
                e.preventDefault();
                if (btnNext) btnNext.click();
            }
        });

        // Final guard: re-validate every step before the real submit, and block
        // double submission (a duplicate member is worse than a slow click).
        form.addEventListener('submit', function (e) {
            if (submitting) { e.preventDefault(); return; }
            for (var i = 0; i < TOTAL_STEPS; i++) {
                if (!validateStep(i)) {
                    e.preventDefault();
                    current = i;
                    render();
                    return;
                }
            }
            submitting = true;
            if (btnSubmit) {
                btnSubmit.disabled = true;
                btnSubmit.textContent = 'Registering…';
            }
        });

        // If the server bounced us back with field errors, land on the step that
        // holds the first one rather than making the user hunt for it.
        var firstServerError = form.querySelector('.fg-err[data-msg]:not(:empty)');
        if (firstServerError) {
            var group = firstServerError.closest('.fg');
            var pane = firstServerError.closest('.wiz-pane');
            if (group) group.classList.add('invalid');
            firstServerError.classList.add('show');
            if (pane) {
                var idx = parseInt(pane.getAttribute('data-pane'), 10);
                if (!isNaN(idx)) current = idx;
            }
        }

        render();
    });
}());
