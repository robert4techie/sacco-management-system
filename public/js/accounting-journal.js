/**
 * accounting-journal.js — live debit/credit tally on the manual journal form.
 *
 * The single rule of double-entry is that debits must equal credits. Making the
 * accountant discover a 500-shilling imbalance only AFTER submitting, from a red
 * banner on a reloaded page, is a poor way to treat someone doing careful work.
 * This tallies both columns as they type and shows the difference.
 *
 * It is a CONVENIENCE, NOT A CONTROL. JournalService re-checks the balance, the
 * one-sidedness of every line, and the ownership of every account server-side. A
 * user with the console open can defeat all of this and gain exactly nothing.
 *
 * A line takes one of a debit or a credit, never both — typing in one clears the
 * other, because a two-sided line is not a transaction, it is a typo.
 *
 * CSP-safe: external file, addEventListener only, no inline handlers.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('journal-form');
        if (!form) return;

        var body = document.getElementById('ac-lines-body');
        var addBtn = document.getElementById('ac-add-line');
        var submitBtn = document.getElementById('ac-submit');
        var msg = document.getElementById('ac-balance-msg');
        var msgText = document.getElementById('ac-balance-text');

        var currency = form.getAttribute('data-currency') || '';
        var decimals = parseInt(form.getAttribute('data-decimals'), 10);
        if (isNaN(decimals)) decimals = 2;

        var scale = Math.pow(10, decimals);

        function toMinor(text) {
            var cleaned = String(text || '').replace(/[^0-9.]/g, '');
            if (cleaned === '' || cleaned === '.') return 0;
            var v = parseFloat(cleaned);
            if (isNaN(v) || v < 0) return 0;
            return Math.round(v * scale);
        }

        function formatMoney(minor) {
            var neg = minor < 0;
            var abs = Math.abs(minor);
            var whole = Math.floor(abs / scale);
            var frac = abs % scale;
            var out = currency + ' ' + String(whole).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
            if (decimals > 0) out += '.' + String(frac).padStart(decimals, '0');
            return (neg ? '\u2212' : '') + out;
        }

        function recalc() {
            var rows = body.querySelectorAll('.ac-line-row');
            var totalDebit = 0;
            var totalCredit = 0;
            var usedLines = 0;

            rows.forEach(function (row) {
                var account = row.querySelector('select[name="account_id[]"]');
                var debit = row.querySelector('.ac-debit');
                var credit = row.querySelector('.ac-credit');

                var d = toMinor(debit ? debit.value : '');
                var c = toMinor(credit ? credit.value : '');

                totalDebit += d;
                totalCredit += c;

                if (account && account.value !== '' && (d > 0 || c > 0)) usedLines++;

                if (debit) debit.classList.toggle('filled', d > 0);
                if (credit) credit.classList.toggle('filled', c > 0);
            });

            var diff = totalDebit - totalCredit;

            setText('ac-total-debit', totalDebit > 0 ? formatMoney(totalDebit) : '—');
            setText('ac-total-credit', totalCredit > 0 ? formatMoney(totalCredit) : '—');
            setText('ac-difference', diff === 0 ? formatMoney(0) : formatMoney(diff));

            cls('ac-total-debit', 'ok', false);
            cls('ac-difference', 'ok', diff === 0 && totalDebit > 0);
            cls('ac-difference', 'bad', diff !== 0);

            var balanced = diff === 0 && totalDebit > 0 && usedLines >= 2;

            if (msg) msg.className = 'ac-diff ' + (balanced ? 'ok' : 'bad');
            if (msgText) {
                if (usedLines < 2) {
                    msgText.textContent = 'An entry needs at least two lines — one account gives, another receives.';
                } else if (diff === 0) {
                    msgText.textContent = 'Balanced. Debits equal credits.';
                } else if (diff > 0) {
                    msgText.textContent = 'Out of balance: debits exceed credits by ' + formatMoney(diff) + '.';
                } else {
                    msgText.textContent = 'Out of balance: credits exceed debits by ' + formatMoney(-diff) + '.';
                }
            }

            if (submitBtn) submitBtn.disabled = !balanced;
            return balanced;
        }

        function setText(id, text) {
            var el = document.getElementById(id);
            if (el) el.textContent = text;
        }

        function cls(id, name, on) {
            var el = document.getElementById(id);
            if (el) el.classList.toggle(name, !!on);
        }

        // A line is one-sided by construction: filling one column empties the other.
        function wireRow(row) {
            var debit = row.querySelector('.ac-debit');
            var credit = row.querySelector('.ac-credit');
            var account = row.querySelector('select[name="account_id[]"]');
            var del = row.querySelector('.ac-del');

            if (debit) {
                debit.addEventListener('input', function () {
                    if (toMinor(debit.value) > 0 && credit) credit.value = '';
                    recalc();
                });
            }
            if (credit) {
                credit.addEventListener('input', function () {
                    if (toMinor(credit.value) > 0 && debit) debit.value = '';
                    recalc();
                });
            }
            if (account) account.addEventListener('change', recalc);

            if (del) {
                del.addEventListener('click', function () {
                    // Never leave fewer than two rows: an entry cannot have one side.
                    if (body.querySelectorAll('.ac-line-row').length <= 2) {
                        if (account) account.value = '';
                        if (debit) debit.value = '';
                        if (credit) credit.value = '';
                    } else {
                        row.remove();
                    }
                    recalc();
                });
            }
        }

        function addRow() {
            var rows = body.querySelectorAll('.ac-line-row');
            if (rows.length === 0) return;

            var clone = rows[0].cloneNode(true);
            clone.querySelectorAll('input').forEach(function (i) {
                i.value = '';
                i.classList.remove('filled');
            });
            var sel = clone.querySelector('select');
            if (sel) sel.value = '';

            body.appendChild(clone);
            wireRow(clone);
            recalc();
        }

        body.querySelectorAll('.ac-line-row').forEach(wireRow);
        if (addBtn) addBtn.addEventListener('click', addRow);

        var submitting = false;
        form.addEventListener('submit', function (e) {
            if (submitting) {
                e.preventDefault();
                return;
            }
            if (!recalc()) {
                // The server would refuse this anyway; no reason to make them wait
                // for a round-trip to be told so.
                e.preventDefault();
                return;
            }
            submitting = true;
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = submitBtn.getAttribute('data-loading-text') || 'Posting…';
            }
        });

        recalc();
    });
}());
