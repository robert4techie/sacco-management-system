<?php

declare(strict_types=1);

/**
 * functions.php
 *
 * Small set of global helpers autoloaded on every request (see
 * composer.json autoload.files). Kept deliberately minimal — anything
 * more substantial belongs in a proper class under includes/core/.
 */

/**
 * e()
 *
 * THE single point where dynamic content is escaped for HTML output.
 * Every view file in src/ must wrap variable output in e() rather than
 * printing it directly — this is the project's primary defense against
 * stored/reflected XSS. ENT_QUOTES escapes both single and double quotes
 * (so escaped output is safe inside both `attr="..."` and `attr='...'`),
 * and the explicit UTF-8 charset avoids a legacy PHP behavior where
 * htmlspecialchars() silently returns an empty string on invalid
 * multi-byte input instead of escaping it.
 */
function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Repopulates a form field from the last failed submission (stored via
 * flash_set('old_input', $_POST) in the action file) so a validation
 * error doesn't force the user to retype the entire form.
 */
function old(string $field, string $default = ''): string
{
    static $oldInput = null;
    if ($oldInput === null) {
        $oldInput = flash_get('old_input') ?? [];
    }
    return e($oldInput[$field] ?? $default);
}

/**
 * Validation error helper for views: returns the error message for
 * $field if present, or an empty string.
 */
function validation_error(string $field): string
{
    static $errors = null;
    if ($errors === null) {
        $errors = flash_get('errors') ?? [];
    }
    return isset($errors[$field]) ? e($errors[$field]) : '';
}

/**
 * Safe internal redirect. Deliberately does NOT accept an arbitrary URL
 * from user input (e.g. a "redirect_to" query parameter) — that pattern
 * is exactly how Open Redirect vulnerabilities happen. Only ever call
 * this with a hardcoded, application-defined path.
 */
function redirect_to(string $path): never
{
    header('Location: ' . $path, true, 302);
    exit;
}
