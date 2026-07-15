<?php

declare(strict_types=1);

/**
 * csrf.php
 *
 * Procedural helpers over App\Core\Csrf, kept thin and function-based so
 * action/view files can use a one-line call rather than importing the
 * class everywhere. All real logic lives in the class.
 */

use App\Core\Csrf;

/**
 * Call from a view when rendering a <form>. Outputs a ready-to-use hidden
 * input. $intent should be unique per form purpose (e.g. "login",
 * "members.register") — using the same intent for two different forms on
 * one page means submitting either invalidates the other.
 */
function csrf_field(string $intent = 'default'): string
{
    $token = Csrf::token($intent);
    return '<input type="hidden" name="_csrf_token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Call at the top of every POST action file. Throws on failure — see
 * Csrf::verify() for why this never returns a boolean for the caller to
 * (potentially) ignore.
 */
function verify_csrf_token(?string $submittedToken, string $intent = 'default'): void
{
    Csrf::verify($intent, $submittedToken);
}
