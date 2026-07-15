/**
 * repayments-record.js — debounced search on the counter page.
 *
 * Progressive enhancement only: the search runs in SQL and the Find button
 * submits the same form with JS disabled. CSP-safe (script-src 'self').
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('rp-find-form');
        if (!form) return;

        var q = document.getElementById('rp-find');
        if (!q) return;

        var timer = null;
        q.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(function () { form.submit(); }, 400);
        });
        q.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') window.clearTimeout(timer);
        });
    });
}());
