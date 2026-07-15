/**
 * members-list.js — makes the registry's search/filter feel instant.
 *
 * The page is authoritative server-side (filtering, pagination and tenant
 * scoping all happen in SQL). This layer is pure progressive enhancement: it
 * debounces the search box and auto-submits the filter form, so typing feels
 * live without shipping the whole member table to the browser. With JS off, the
 * "Filter" button submits the same form and everything still works.
 *
 * Served from our own origin (CSP script-src 'self'); no inline handlers.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('reg-filter-form');
        var q = document.getElementById('reg-q');
        var status = document.getElementById('reg-status');
        if (!form) return;

        var timer = null;
        var DEBOUNCE_MS = 400;

        function submitSoon() {
            window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                // Drop back to page 1 whenever the filter changes — staying on
                // page 7 of a different result set is never what you want.
                var page = form.querySelector('input[name="page"]');
                if (page) page.remove();
                form.submit();
            }, DEBOUNCE_MS);
        }

        if (q) {
            q.addEventListener('input', submitSoon);
            // Enter should submit immediately rather than wait out the debounce.
            q.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    window.clearTimeout(timer);
                }
            });
        }

        // A dropdown change is a deliberate choice — submit at once, no debounce.
        if (status) {
            status.addEventListener('change', function () {
                window.clearTimeout(timer);
                form.submit();
            });
        }

        // The explicit Filter button is redundant once JS is running, but keep
        // it visible and working: hiding it would shift the layout on load.
    });
}());
