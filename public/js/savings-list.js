/**
 * savings-list.js — debounced search / instant filters for the savings accounts
 * list.
 *
 * Progressive enhancement only. Filtering, search, pagination and tenant scoping
 * are all authoritative in SQL; with JS off, the "Filter" button submits the same
 * form and everything still works.
 *
 * Served from our own origin (CSP script-src 'self'); no inline handlers.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('sav-filter-form');
        if (!form) return;

        var q = document.getElementById('sav-q');
        var timer = null;

        function submitNow() {
            // Any filter change invalidates the current page number.
            var page = form.querySelector('input[name="page"]');
            if (page) page.remove();
            form.submit();
        }

        if (q) {
            q.addEventListener('input', function () {
                window.clearTimeout(timer);
                timer = window.setTimeout(submitNow, 400);
            });
            q.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') window.clearTimeout(timer);
            });
        }

        // Dropdown changes are deliberate — act immediately.
        ['sav-product', 'sav-status'].forEach(function (id) {
            var el = document.getElementById(id);
            if (!el) return;
            el.addEventListener('change', function () {
                window.clearTimeout(timer);
                submitNow();
            });
        });
    });
}());
