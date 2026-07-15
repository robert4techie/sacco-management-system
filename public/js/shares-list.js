/**
 * shares-list.js — debounced search / instant product filter for the share register.
 *
 * Progressive enhancement only: search, filtering, pagination and tenant scoping
 * are authoritative in SQL. With JS off, the Filter button submits the same form.
 * Served from our own origin (CSP script-src 'self'); no inline handlers.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('sh-filter-form');
        if (!form) return;

        var q = document.getElementById('sh-q');
        var product = document.getElementById('sh-product');
        var timer = null;

        function submitNow() {
            // A changed filter invalidates the current page number.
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

        if (product) {
            product.addEventListener('change', function () {
                window.clearTimeout(timer);
                submitNow();
            });
        }
    });
}());
