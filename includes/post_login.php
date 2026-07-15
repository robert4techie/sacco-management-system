<?php

declare(strict_types=1);

/**
 * post_login.php
 *
 * Shared by both login completion points (direct login, and the 2FA
 * challenge completion) so the "must change password" gate can never be
 * bypassed by one of the two paths forgetting to check it — there is
 * exactly one function that decides where a freshly-authenticated user
 * lands, called from exactly two places.
 */

function complete_login_redirect(bool $mustChangePassword): never
{
    $_SESSION['must_change_password'] = $mustChangePassword;

    if ($mustChangePassword) {
        redirect_to('/auth/change_password');
    }

    redirect_to('/dashboard');
}
