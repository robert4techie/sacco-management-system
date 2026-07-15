<?php

declare(strict_types=1);

/**
 * flash.php
 *
 * One-time session-backed messages for the classic POST -> redirect ->
 * GET pattern (used throughout this codebase specifically to prevent
 * double form submission via browser refresh/back-button — the action
 * file never renders a response directly, it always redirects, so
 * refreshing the resulting page just re-fetches the GET view rather than
 * resubmitting the form).
 *
 * flash_get() removes the message after reading it, so it displays
 * exactly once.
 */

function flash_set(string $key, mixed $value): void
{
    $_SESSION['_flash'][$key] = $value;
}

function flash_get(string $key): mixed
{
    $value = $_SESSION['_flash'][$key] ?? null;
    unset($_SESSION['_flash'][$key]);
    return $value;
}

function flash_has(string $key): bool
{
    return isset($_SESSION['_flash'][$key]);
}
