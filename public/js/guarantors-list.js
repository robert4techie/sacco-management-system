/**
 * guarantors-list.js — debounced search / instant filter for the guarantor
 * exposure list.
 *
 * The page is authoritative server-side (filtering, risk HAVING clauses and
 * tenant scoping all happen in SQL). This is progressive enhancement only: with
 * JS off, the "Filter" button submits the same form and everything still works.
 *
 * Served from our own origin (CSP script-src 'self'); no inline handlers.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('gua-filter-form');
        var q = document.getElementById('gua-q');
        var risk = document.getElementById('gua-risk');
        if (!form) return;

        var timer = null;

        function submitSoon() {
            window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                // Any filter change invalidates the current page number.
                var page = form.querySelector('input[name="page"]');
                if (page) page.remove();
                form.submit();
            }, 400);
        }

        if (q) {
            q.addEventListener('input', submitSoon);
            q.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') window.clearTimeout(timer);
            });
        }

        // A dropdown change is deliberate — act on it immediately.
        if (risk) {
            risk.addEventListener('change', function () {
                window.clearTimeout(timer);
                form.submit();
            });
        }
    });
}());
