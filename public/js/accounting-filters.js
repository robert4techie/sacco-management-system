/**
 * accounting-filters.js — auto-submit for the accounting date/account filters.
 *
 * This file exists because the old ledger used an inline
 * onchange="this.form.submit()" on the account picker. Our CSP is
 * script-src 'self' with no 'unsafe-inline', so the browser silently blocked it,
 * and the only fallback button sat inside a <noscript> block that never renders
 * when JavaScript is on. Choosing an account did nothing at all — the page could
 * not be used.
 *
 * Progressive enhancement: every form here has a real submit button and works
 * fully with JS disabled. This just saves a click.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('ac-filter-form');
        if (!form) return;

        function submitFresh() {
            var page = form.querySelector('input[name="page"]');
            if (page) page.remove();
            form.submit();
        }

        // Picking an account or changing a date is a complete intent on its own.
        var account = form.querySelector('select[name="account"]');
        if (account) account.addEventListener('change', submitFresh);

        ['as_at', 'from', 'to'].forEach(function (name) {
            var el = form.querySelector('input[name="' + name + '"]');
            if (el) el.addEventListener('change', submitFresh);
        });
    });
}());
