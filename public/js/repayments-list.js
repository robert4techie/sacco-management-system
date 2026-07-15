/**
 * repayments-list.js — debounced search and instant source filtering on the
 * repayments hub.
 *
 * Progressive enhancement only: the search, the date range, the source filter and
 * the pagination are all applied in SQL. With JS disabled the Filter button
 * submits the same form and everything still works. CSP-safe (script-src 'self',
 * no inline handlers).
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('rp-filter-form');
        if (!form) return;

        // Changing any filter invalidates whatever page number we were on.
        function submitFresh() {
            var page = form.querySelector('input[name="page"]');
            if (page) page.remove();
            form.submit();
        }

        var q = document.getElementById('rp-q');
        var timer = null;

        if (q) {
            q.addEventListener('input', function () {
                window.clearTimeout(timer);
                timer = window.setTimeout(submitFresh, 400);
            });
            q.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') window.clearTimeout(timer);
            });
        }

        // Source and dates apply immediately — no reason to make someone pick a
        // filter and then hunt for a button.
        var source = document.getElementById('rp-source');
        if (source) source.addEventListener('change', submitFresh);

        ['rp-from', 'rp-to'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) el.addEventListener('change', submitFresh);
        });
    });
}());
