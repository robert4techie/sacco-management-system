/**
 * loan-apply.js — live member lookup and repayment preview for the loan
 * application form.
 *
 * The interest arithmetic below MIRRORS LoanService::generateSchedule exactly:
 *
 *   flat:      totalInterest = floor(P * rateBps * months / (10000 * 12)),
 *              then split evenly across the term.
 *   reducing:  monthlyRateBps = rateBps / 12; each month's interest is
 *              round(remainingPrincipal * monthlyRateBps / 10000), and the
 *              principal falls by an even chunk each month.
 *
 * Keeping these in step matters: a preview that quietly disagrees with the real
 * schedule is worse than no preview, because the officer quotes it to the member
 * and the SACCO gets held to a number it never actually calculated. If you change
 * the interest maths in LoanService, change it here too.
 *
 * EVERYTHING HERE IS INDICATIVE. The binding schedule is generated server-side at
 * disbursement. This exists so the officer can see the monthly instalment, the
 * member's existing exposure, and any arrears BEFORE capturing the application —
 * not so the browser can decide anything.
 *
 * CSP-safe: served from our own origin, no inline handlers.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('loan-form');
        if (!form) return;

        var lookupUrl = form.getAttribute('data-lookup-url');
        var currency = form.getAttribute('data-currency') || '';
        var decimals = parseInt(form.getAttribute('data-decimals'), 10);
        if (isNaN(decimals)) decimals = 2;

        var products = {};
        try {
            products = JSON.parse(form.getAttribute('data-products') || '{}');
        } catch (err) {
            products = {};
        }

        var memberInput = document.getElementById('member_no');
        var productSelect = document.getElementById('product_id');
        var amountInput = document.getElementById('amount');
        var termInput = document.getElementById('term_months');
        var submitBtn = document.getElementById('loan-submit');
        var card = document.getElementById('lk-member');
        var hint = document.getElementById('product-hint');

        var member = null;

        /* ── helpers ─────────────────────────────────────────────────────── */
        function scale() { return Math.pow(10, decimals); }

        // "1,250.50" -> minor units. Tolerant of separators; the server re-parses
        // the raw string with Money::fromDecimalString regardless.
        function toMinor(text) {
            var cleaned = String(text || '').replace(/[^0-9.]/g, '');
            if (cleaned === '' || cleaned === '.') return 0;
            var value = parseFloat(cleaned);
            if (isNaN(value) || value < 0) return 0;
            return Math.round(value * scale());
        }

        function formatMoney(minor) {
            var abs = Math.abs(minor);
            var whole = Math.floor(abs / scale());
            var frac = abs % scale();
            var out = currency + ' ' + String(whole).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
            if (decimals > 0) out += '.' + String(frac).padStart(decimals, '0');
            return (minor < 0 ? '−' : '') + out;
        }

        function setText(id, text) {
            var el = document.getElementById(id);
            if (el) el.textContent = text;
        }

        function currentProduct() {
            if (!productSelect) return null;
            return products[productSelect.value] || null;
        }

        // Mirrors Money::allocateEvenly — remainder spread over the first chunks
        // so the parts always add back up to the whole. No lost shillings.
        function allocateEvenly(totalMinor, parts) {
            var base = Math.floor(totalMinor / parts);
            var remainder = totalMinor - (base * parts);
            var out = [];
            for (var i = 0; i < parts; i++) {
                out.push(base + (i < remainder ? 1 : 0));
            }
            return out;
        }

        /* ── the preview ─────────────────────────────────────────────────── */
        function renderPreview() {
            var product = currentProduct();
            var principal = toMinor(amountInput ? amountInput.value : 0);
            var months = parseInt(String(termInput ? termInput.value : '').replace(/[^0-9]/g, ''), 10);
            if (isNaN(months)) months = 0;

            if (!product) {
                setText('pv-method', '—');
                setText('pv-rate', '—');
                return;
            }

            setText('pv-method', product.method === 'flat' ? 'Flat' : 'Reducing balance');
            setText('pv-rate', (product.rate_bps / 100).toFixed(2) + '% per year');

            if (hint) {
                hint.textContent = 'Max ' + formatMoney(product.max_amount_minor) +
                    ' · up to ' + product.max_term_months + ' months' +
                    (product.requires_guarantors ? ' · guarantors required before disbursement' : '');
            }

            if (principal <= 0 || months <= 0) {
                setText('pv-principal', '—');
                setText('pv-interest', '—');
                setText('pv-installment', '—');
                setText('pv-total', '—');
                return;
            }

            var totalInterest = 0;
            var firstInstalment = 0;
            var principalChunks = allocateEvenly(principal, months);

            if (product.method === 'flat') {
                totalInterest = Math.floor((principal * product.rate_bps * months) / (10000 * 12));
                var interestChunks = allocateEvenly(totalInterest, months);
                firstInstalment = principalChunks[0] + interestChunks[0];
            } else {
                var monthlyRateBps = product.rate_bps / 12;
                var remaining = principal;
                for (var i = 0; i < months; i++) {
                    var interest = Math.round((remaining * monthlyRateBps) / 10000);
                    totalInterest += interest;
                    if (i === 0) firstInstalment = principalChunks[0] + interest;
                    remaining -= principalChunks[i];
                }
            }

            setText('pv-principal', formatMoney(principal));
            setText('pv-interest', formatMoney(totalInterest));
            setText('pv-installment', formatMoney(firstInstalment) + ' / month');
            setText('pv-total', formatMoney(principal + totalInterest));

            // Flag a breach of the product's ceilings immediately — the server
            // enforces these, but bouncing the officer back after submit for
            // something visible now is just rude.
            markError('amount', principal > product.max_amount_minor
                ? 'Above this product\u2019s maximum of ' + formatMoney(product.max_amount_minor) + '.'
                : '');
            markError('term_months', months > product.max_term_months
                ? 'Above this product\u2019s maximum of ' + product.max_term_months + ' months.'
                : '');
        }

        function markError(field, message) {
            var group = form.querySelector('.hfld[data-field="' + field + '"]');
            if (!group) return;
            var err = group.querySelector('.err');
            if (message) {
                group.classList.add('invalid');
                if (err) err.textContent = message;
            } else {
                group.classList.remove('invalid');
            }
        }

        /* ── member lookup ───────────────────────────────────────────────── */
        function renderMember(data) {
            if (!card) return;

            if (!data || !data.found) {
                card.className = 'lk bad';
                card.textContent = 'No member found with that number.';
                return;
            }

            card.className = 'lk ' + (data.is_active && !data.has_arrears ? 'ok' : 'bad');
            card.innerHTML = '';

            var name = document.createElement('div');
            name.className = 'lk-name';
            name.textContent = data.name + ' (' + data.member_no + ')';
            card.appendChild(name);

            function row(label, value, warn) {
                var r = document.createElement('div');
                r.className = 'lk-row' + (warn ? ' lk-warn' : '');
                var l = document.createElement('span');
                l.textContent = label;
                var v = document.createElement('strong');
                v.textContent = value;
                r.appendChild(l);
                r.appendChild(v);
                card.appendChild(r);
            }

            row('Savings', data.savings, false);
            row('Live loans', data.live_loans + ' · ' + data.outstanding + ' outstanding', false);

            // The two things that should stop an officer in their tracks.
            if (data.has_arrears) {
                row('IN ARREARS', data.arrears_count + ' overdue · ' + data.arrears, true);
            }
            if (!data.is_active) {
                var warn = document.createElement('div');
                warn.className = 'lk-row lk-warn';
                warn.textContent = 'Member is ' + data.status + ' — a loan cannot be approved or disbursed to them.';
                card.appendChild(warn);
            }
            if (data.in_flight > 0) {
                row('Already in the pipeline', data.in_flight + ' application(s) awaiting a decision', true);
            }
        }

        function lookup() {
            if (!memberInput) return;
            var value = memberInput.value.trim();

            if (value === '') {
                member = null;
                if (card) card.className = 'lk hidden';
                return;
            }

            fetch(lookupUrl + '?member_no=' + encodeURIComponent(value), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            })
                .then(function (res) {
                    if (!res.ok) throw new Error('Lookup failed');
                    return res.json();
                })
                .then(function (data) {
                    if (memberInput.value.trim() !== value) return; // stale
                    member = data;
                    renderMember(data);
                })
                .catch(function () {
                    // Never block the form on a failed hint — the server decides.
                    member = null;
                    if (card) card.className = 'lk hidden';
                });
        }

        /* ── wiring ──────────────────────────────────────────────────────── */
        var timer = null;
        if (memberInput) {
            memberInput.addEventListener('input', function () {
                window.clearTimeout(timer);
                timer = window.setTimeout(lookup, 300);
            });
            memberInput.addEventListener('blur', function () {
                window.clearTimeout(timer);
                lookup();
            });
            if (memberInput.value.trim() !== '') lookup();
        }

        if (productSelect) productSelect.addEventListener('change', renderPreview);
        if (amountInput) amountInput.addEventListener('input', renderPreview);
        if (termInput) termInput.addEventListener('input', renderPreview);

        var submitting = false;
        form.addEventListener('submit', function (e) {
            if (submitting) { e.preventDefault(); return; }

            var product = currentProduct();
            var principal = toMinor(amountInput ? amountInput.value : 0);
            var months = parseInt(String(termInput ? termInput.value : '').replace(/[^0-9]/g, ''), 10);
            if (isNaN(months)) months = 0;

            if (principal <= 0) {
                e.preventDefault();
                markError('amount', 'Enter an amount greater than zero.');
                if (amountInput) amountInput.focus();
                return;
            }
            if (months <= 0) {
                e.preventDefault();
                markError('term_months', 'Enter a term of at least one month.');
                if (termInput) termInput.focus();
                return;
            }
            if (product && principal > product.max_amount_minor) {
                e.preventDefault();
                markError('amount', 'Above this product\u2019s maximum of ' + formatMoney(product.max_amount_minor) + '.');
                if (amountInput) amountInput.focus();
                return;
            }
            if (product && months > product.max_term_months) {
                e.preventDefault();
                markError('term_months', 'Above this product\u2019s maximum of ' + product.max_term_months + ' months.');
                if (termInput) termInput.focus();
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
