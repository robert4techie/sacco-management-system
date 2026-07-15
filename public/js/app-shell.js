/**
 * app-shell.js — sidebar, user dropdown, and logout-confirm behaviour.
 *
 * Served from the app's own origin so it satisfies the strict CSP
 * (script-src 'self'); no inline script is used anywhere in the shell.
 * Progressive enhancement: if this file fails to load, the sidebar is still
 * visible (CSS docks it on desktop) and every link still works — only the
 * collapse/dropdown niceties are lost.
 */
(function() {
    'use strict';

    document.addEventListener('DOMContentLoaded', function() {
        var hamburger = document.getElementById('sc-hamburger');
        var sidebar = document.getElementById('sc-sidebar');
        var overlay = document.getElementById('sc-overlay');
        var userBtn = document.getElementById('sc-user-btn');
        var userDrop = document.getElementById('sc-user-dropdown');
        var userChev = document.getElementById('sc-user-chevron');
        var userMenu = document.getElementById('sc-user-menu');
        var modal = document.getElementById('sc-logout-modal');
        var mCancel = document.getElementById('sc-modal-cancel');
        var mConfirm = document.getElementById('sc-modal-confirm');
        var pendingLogoutForm = null;

        /* ── Sidebar drawer (mobile) ─────────────────────────────── */
        function openSidebar() {
            if (!sidebar) return;
            sidebar.classList.add('active');
            document.body.classList.add('sc-nav-open');
            if (overlay) overlay.classList.add('active');
            if (hamburger) hamburger.setAttribute('aria-expanded', 'true');
        }

        function closeSidebar() {
            if (!sidebar) return;
            sidebar.classList.remove('active');
            document.body.classList.remove('sc-nav-open');
            if (overlay && (!modal || !modal.classList.contains('open'))) {
                overlay.classList.remove('active');
            }
            if (hamburger) hamburger.setAttribute('aria-expanded', 'false');
        }
        if (hamburger) {
            hamburger.addEventListener('click', function() {
                sidebar.classList.contains('active') ? closeSidebar() : openSidebar();
            });
        }
        if (overlay) {
            overlay.addEventListener('click', function() {
                if (modal && modal.classList.contains('open')) { hideModal(); } else { closeSidebar(); }
            });
        }

        /* ── Collapsible submenu accordion ───────────────────────── */
        var submenuItems = document.querySelectorAll('.sc-has-submenu');
        submenuItems.forEach(function(item) {
            var trigger = item.querySelector('.sc-nav-link');
            if (!trigger) return;
            trigger.addEventListener('click', function(e) {
                e.preventDefault();
                submenuItems.forEach(function(sib) {
                    if (sib !== item) sib.classList.remove('open');
                });
                item.classList.toggle('open');
            });
        });

        /* ── User dropdown ───────────────────────────────────────── */
        if (userBtn && userDrop) {
            userBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                var open = userDrop.classList.toggle('open');
                userBtn.setAttribute('aria-expanded', String(open));
                if (userChev) userChev.classList.toggle('open', open);
            });
        }
        document.addEventListener('click', function(e) {
            if (userMenu && userDrop && !userMenu.contains(e.target)) {
                userDrop.classList.remove('open');
                userBtn.setAttribute('aria-expanded', 'false');
                if (userChev) userChev.classList.remove('open');
            }
            if (sidebar && sidebar.classList.contains('active') &&
                !sidebar.contains(e.target) &&
                hamburger && !hamburger.contains(e.target)) {
                closeSidebar();
            }
        });

        /* ── Logout confirmation ─────────────────────────────────── */
        function showModal(form) {
            pendingLogoutForm = form;
            if (modal) modal.classList.add('open');
            if (overlay) overlay.classList.add('active');
            if (sidebar) sidebar.classList.remove('active');
            document.body.classList.remove('sc-nav-open');
            if (mCancel) mCancel.focus();
        }

        function hideModal() {
            if (modal) modal.classList.remove('open');
            if (overlay) overlay.classList.remove('active');
            pendingLogoutForm = null;
        }
        document.querySelectorAll('.sc-logout-trigger').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                showModal(btn.closest('form'));
            });
        });
        if (mCancel) mCancel.addEventListener('click', hideModal);
        if (mConfirm) mConfirm.addEventListener('click', function() {
            if (pendingLogoutForm) pendingLogoutForm.submit();
        });

        /* ── Escape closes things ────────────────────────────────── */
        document.addEventListener('keydown', function(e) {
            if (e.key !== 'Escape') return;
            if (modal && modal.classList.contains('open')) hideModal();
            if (userDrop && userDrop.classList.contains('open')) {
                userDrop.classList.remove('open');
                userBtn.setAttribute('aria-expanded', 'false');
                if (userChev) userChev.classList.remove('open');
            }
        });
    });
}());