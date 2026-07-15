/**
 * auth.js
 *
 * Disables the submit button immediately on submit so a slow connection
 * or an impatient double-click can't fire the login request twice from
 * the client side. This is a UX-layer convenience only — it is NOT the
 * actual double-submission defense (that's the server-side one-time CSRF
 * token in Csrf::verify(), which is authoritative regardless of what the
 * client does). A user with JavaScript disabled is still fully protected.
 */
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('form[data-guard-resubmit]').forEach(function (form) {
        form.addEventListener('submit', function () {
            var button = form.querySelector('button[type="submit"]');
            if (button) {
                button.disabled = true;
                button.dataset.originalText = button.textContent;
                button.textContent = button.dataset.loadingText || 'Please wait…';
            }
        });
    });
});
