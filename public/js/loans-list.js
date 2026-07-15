/**
 * loans-list.js — debounced search for the loan book.
 *
 * Progressive enhancement only: search, status filtering, pagination and tenant
 * scoping are all authoritative in SQL. With JS off the Search button submits the
 * same form and the status chips are plain links. CSP-safe (script-src 'self',
 * no inline handlers).
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('ln-filter-form');
        if (!form) return;

        var q = document.getElementById('ln-q');
        var timer = null;

        if (!q) return;

        q.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                // A changed search invalidates the current page number.
                var page = form.querySelector('input[name="page"]');
                if (page) page.remove();
                form.submit();
            }, 400);
        });

        q.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') window.clearTimeout(timer);
        });
    });
}());
