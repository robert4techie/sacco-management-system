<?php

declare(strict_types=1);

/**
 * includes/auth_check.php
 *
 * The gate every authenticated staff page passes through.
 *
 * WHAT WAS WRONG. require_login() used to check the SESSION and nothing else:
 *
 *     if (!SessionManager::isAuthenticated()) { redirect to login; }
 *
 * It never re-read the users table. So once a person was logged in, nothing an
 * administrator did could reach them until they happened to log out:
 *
 *   - SUSPENDING a user did nothing to their live session. A cashier dismissed for
 *     theft stayed logged in and went on handling money. The admin saw "they can no
 *     longer sign in" — true, and worthless, because he never had to sign in again.
 *
 *   - DEMOTING a user did nothing. The session carried the role_id captured at login,
 *     so they kept every old permission. The demotion was cosmetic.
 *
 *   - RESETTING a compromised account's password did nothing to the attacker, who was
 *     already inside.
 *
 * Security that only applies at the front door is not security. The building has to
 * check the badge every time, not once on the way in.
 *
 * SO EVERY REQUEST NOW RE-VALIDATES:
 *
 *   1. Does this user still exist, in THIS tenant?
 *   2. Are they still active?  (suspended -> ejected immediately)
 *   3. Have their sessions been revoked since they logged in?  (password reset)
 *   4. What is their role RIGHT NOW? -> refreshed into the session, so a role change
 *      takes effect on their very next click, with no logout required.
 *
 * That costs one indexed primary-key lookup per request. Every real system pays it.
 */

use App\Core\Database;
use App\Core\SessionManager;

/**
 * Requires an authenticated, still-valid staff session.
 */
function require_login(): void
{
    if (!SessionManager::isAuthenticated()) {
        header('Location: /auth/login');
        exit;
    }

    $userId = SessionManager::userId();
    if ($userId === null) {
        SessionManager::logout();
        header('Location: /auth/login');
        exit;
    }

    // The live truth about this user, right now — not what was true at login.
    // Tenant-scoped, so a session can never be carried across SACCOs.
    // NOTE: sessions_invalidated_at is fetched as a UNIX TIMESTAMP, computed by MySQL.
    //
    // Do NOT select the raw DATETIME and parse it with strtotime(). PHP would interpret
    // it in PHP's timezone, while MySQL wrote it in MySQL's. In production APP_TIMEZONE
    // is Africa/Kampala and the database server is almost always UTC — so a timestamp
    // MySQL wrote as "now" would be read by PHP as THREE HOURS EARLIER, the check below
    // would silently never fire, and a suspended user or an attacker in a
    // password-reset account would stay logged in. The bug would look like nothing at
    // all: no error, no log line, just security that quietly does not work.
    //
    // Asking MySQL for the epoch seconds removes both clocks from the equation.
    $user = Database::scoped(
        'SELECT id, role_id, status,
                UNIX_TIMESTAMP(sessions_invalidated_at) AS invalidated_ts
         FROM users
         WHERE id = :id AND {tenant_scope}',
        ['id' => $userId]
    )->fetch();

    // Gone, or belongs to another tenant.
    if ($user === false) {
        SessionManager::logout();
        header('Location: /auth/login?reason=session_invalid');
        exit;
    }

    // Suspended. This is the whole point: the moment an administrator suspends
    // someone, their NEXT CLICK ends the session — not their next login, which may
    // never come.
    if ($user['status'] !== 'active') {
        SessionManager::logout();
        header('Location: /auth/login?reason=suspended');
        exit;
    }

    // Sessions explicitly revoked after this one was authenticated — an admin password
    // reset, for example. An attacker sitting inside a compromised account is ejected
    // the moment the password is reset, which is what a reset is FOR.
    if ($user['invalidated_ts'] !== null) {
        $authenticatedAt = (int) ($_SESSION['authenticated_at'] ?? 0);
        if ((int) $user['invalidated_ts'] > $authenticatedAt) {
            SessionManager::logout();
            header('Location: /auth/login?reason=session_revoked');
            exit;
        }
    }

    // Refresh the role from the database, so a role change applies on the user's very
    // next click without forcing a logout. Every permission check that follows reads
    // this value.
    $_SESSION['role_id'] = (int) $user['role_id'];
}
