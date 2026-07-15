/**
 * shares-form.js — live member lookup and cost/effect preview for the share
 * purchase and transfer forms.
 *
 * ONE file drives both forms; they differ only in which lookups they declare
 * (data-lookup="buyer" vs "sender"/"recipient") and their data-mode. Keeping it
 * in one place is deliberate — two near-identical copies would drift.
 *
 * EVERYTHING HERE IS A COURTESY, NOT A CONTROL.
 * The server re-resolves both members, re-checks they're active, recomputes the
 * price from the product, re-validates the share count, and re-checks the
 * sender's holding against a row-locked balance when a manager approves. Someone
 * who disables JS, or edits the DOM, gains exactly nothing: the form still
 * submits and the server still decides. What this buys is that the cashier sees
 * "that's Grace Achieng, she holds 40 shares, this will cost UGX 250,000" BEFORE
 * committing — which is how you avoid a wrong request sitting in a manager's
 * queue.
 *
 * Served from our own origin (CSP script-src 'self'); no inline handlers.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('share-form');
        if (!form) return;

        var lookupUrl = form.getAttribute('data-lookup-url');
        var shareValueMinor = parseInt(form.getAttribute('data-share-value'), 10) || 0;
        var minShares = parseInt(form.getAttribute('data-min-shares'), 10) || 1;
        var currency = form.getAttribute('data-currency') || '';
        var decimals = parseInt(form.getAttribute('data-decimals'), 10);
        if (isNaN(decimals)) decimals = 2;
        var mode = form.getAttribute('data-mode') || 'purchase';

        var productId = (document.getElementById('product_id') || {}).value || '';
        var sharesInput = document.getElementById('shares_count');
        var submitBtn = document.getElementById('share-submit');

        // Cache of the last successful lookup per role, so the preview can be
        // recomputed on every keystroke of the share count without re-fetching.
        var found = {};

        /* ── Money formatting (mirrors the server's Money value object) ──── */
        function formatMoney(minor) {
            var negative = minor < 0;
            var abs = Math.abs(minor);
            var divisor = Math.pow(10, decimals);
            var whole = Math.floor(abs / divisor);
            var frac = abs % divisor;

            var wholeStr = String(whole).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
            var out = currency + ' ' + wholeStr;
            if (decimals > 0) {
                out += '.' + String(frac).padStart(decimals, '0');
            }
            return (negative ? '−' : '') + out;
        }

        function num(v) {
            var n = parseInt(String(v).replace(/[^0-9]/g, ''), 10);
            return isNaN(n) ? 0 : n;
        }

        function setText(id, text) {
            var el = document.getElementById(id);
            if (el) el.textContent = text;
        }

        /* ── Preview ─────────────────────────────────────────────────────── */
        function renderPreview() {
            var count = num(sharesInput ? sharesInput.value : 0);

            setText('pv-shares', count > 0 ? count.toLocaleString() : '—');
            setText('pv-total', formatMoney(count * shareValueMinor));

            if (mode === 'purchase') {
                var buyer = found.buyer;
                if (buyer && buyer.found) {
                    setText('pv-held', buyer.shares_held.toLocaleString());
                    setText('pv-after', count > 0
                        ? (buyer.shares_held + count).toLocaleString()
                        : buyer.shares_held.toLocaleString());
                } else {
                    setText('pv-held', '—');
                    setText('pv-after', '—');
                }
                return;
            }

            // transfer
            var sender = found.sender;
            var recipient = found.recipient;

            if (sender && sender.found) {
                setText('pv-held', sender.shares_held.toLocaleString());
                var left = sender.shares_held - count;
                setText('pv-after', count > 0 ? left.toLocaleString() : sender.shares_held.toLocaleString());

                // Flag an over-transfer immediately rather than letting it get
                // queued and rejected by a manager later.
                var afterEl = document.getElementById('pv-after');
                if (afterEl) afterEl.style.color = (count > 0 && left < 0) ? '#c62828' : '';
                markShareError(count > 0 && left < 0
                    ? 'Sender only holds ' + sender.shares_held.toLocaleString() + ' share(s).'
                    : '');
            } else {
                setText('pv-held', '—');
                setText('pv-after', '—');
            }

            if (recipient && recipient.found) {
                setText('pv-recipient-after', count > 0
                    ? (recipient.shares_held + count).toLocaleString()
                    : recipient.shares_held.toLocaleString());
            } else {
                setText('pv-recipient-after', '—');
            }
        }

        function markShareError(message) {
            var group = form.querySelector('.hfld[data-field="shares_count"]');
            if (!group) return;
            var err = group.querySelector('.err');
            if (message) {
                group.classList.add('invalid');
                if (err) err.textContent = message;
            } else {
                group.classList.remove('invalid');
            }
        }

        /* ── Lookup card ─────────────────────────────────────────────────── */
        function renderLookup(role, data) {
            var card = document.querySelector('[data-lookup-card="' + role + '"]');
            if (!card) return;

            if (!data || !data.found) {
                card.className = 'lk bad';
                card.textContent = 'No member found with that number.';
                return;
            }

            card.className = 'lk ' + (data.is_active ? 'ok' : 'bad');
            card.innerHTML = '';

            var name = document.createElement('div');
            name.className = 'lk-name';
            name.textContent = data.name + ' (' + data.member_no + ')';
            card.appendChild(name);

            var row = document.createElement('div');
            row.className = 'lk-row';
            var l = document.createElement('span');
            l.textContent = 'Currently holds';
            var r = document.createElement('strong');
            r.textContent = data.shares_held.toLocaleString() + ' shares · ' + data.holding_value;
            row.appendChild(l);
            row.appendChild(r);
            card.appendChild(row);

            // The recipient of a transfer, and the buyer of a purchase, must be
            // active. A SENDER need not be — a departing member disposing of
            // their shares is exactly what a transfer is for — so don't cry wolf.
            var mustBeActive = (role === 'buyer' || role === 'recipient');
            if (!data.is_active && mustBeActive) {
                var warn = document.createElement('div');
                warn.className = 'lk-row lk-warn';
                warn.textContent = 'This member is ' + data.status +
                    ' — shares cannot be issued or transferred to them.';
                card.appendChild(warn);
            } else if (!data.is_active) {
                var note = document.createElement('div');
                note.className = 'lk-row';
                note.textContent = 'Member is ' + data.status + ' (may still transfer shares out).';
                card.appendChild(note);
            }
        }

        function lookup(role, input) {
            var value = input.value.trim();
            var card = document.querySelector('[data-lookup-card="' + role + '"]');

            if (value === '') {
                found[role] = null;
                if (card) card.className = 'lk hidden';
                renderPreview();
                return;
            }

            var url = lookupUrl +
                '?member_no=' + encodeURIComponent(value) +
                '&product_id=' + encodeURIComponent(productId);

            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (res) {
                    if (!res.ok) throw new Error('Lookup failed');
                    return res.json();
                })
                .then(function (data) {
                    // Ignore a stale response if the field has moved on since.
                    if (input.value.trim() !== value) return;
                    found[role] = data;
                    renderLookup(role, data);
                    renderPreview();
                })
                .catch(function () {
                    // A failed lookup must never block the form — the server is
                    // the authority anyway. Just hide the hint.
                    found[role] = null;
                    if (card) card.className = 'lk hidden';
                });
        }

        // Wire every declared lookup field, debounced.
        Array.prototype.forEach.call(form.querySelectorAll('[data-lookup]'), function (input) {
            var role = input.getAttribute('data-lookup');
            var timer = null;

            input.addEventListener('input', function () {
                window.clearTimeout(timer);
                timer = window.setTimeout(function () { lookup(role, input); }, 300);
            });
            input.addEventListener('blur', function () {
                window.clearTimeout(timer);
                lookup(role, input);
            });

            // Re-populate on load when the server bounced us back with old input.
            if (input.value.trim() !== '') {
                lookup(role, input);
            }
        });

        if (sharesInput) {
            sharesInput.addEventListener('input', renderPreview);
        }

        /* ── Submit guard ────────────────────────────────────────────────── */
        var submitting = false;
        form.addEventListener('submit', function (e) {
            if (submitting) { e.preventDefault(); return; }

            var count = num(sharesInput ? sharesInput.value : 0);

            if (count <= 0) {
                e.preventDefault();
                markShareError('Enter a whole number of shares greater than zero.');
                if (sharesInput) sharesInput.focus();
                return;
            }
            if (count < minShares) {
                e.preventDefault();
                markShareError('Minimum is ' + minShares.toLocaleString() + ' shares.');
                if (sharesInput) sharesInput.focus();
                return;
            }
            if (mode === 'transfer' && found.sender && found.sender.found
                && count > found.sender.shares_held) {
                e.preventDefault();
                markShareError('Sender only holds ' + found.sender.shares_held.toLocaleString() + ' share(s).');
                if (sharesInput) sharesInput.focus();
                return;
            }

            submitting = true;
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = submitBtn.getAttribute('data-loading-text') || 'Submitting…';
            }
        });

        renderPreview();
    });
}());
