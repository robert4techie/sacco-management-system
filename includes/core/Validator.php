<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Validator
 *
 * Fluent validation over a raw input array (typically $_POST). Two
 * separate concerns are handled deliberately separately:
 *
 *   - Validation (this class): is the input acceptable? Collects errors
 *     without throwing, so the caller can re-render a form with every
 *     field's error shown at once rather than one-at-a-time.
 *   - Sanitization/escaping: this class does NOT HTML-escape values —
 *     that is the template/view layer's job at output time (see
 *     includes/functions.php::e()). Escaping at validation time and
 *     again at output time leads to double-escaped ampersands and is a
 *     common source of display bugs; escape exactly once, at output.
 *
 * validated() returns only the fields that were explicitly declared via
 * required()/optional() — this is a deliberate allowlist, not a filtered
 * copy of $_POST, which is the standard defense against Mass Assignment
 * (a request adding an unexpected field like `role_id` or `tenant_id`
 * can never reach a database write through this class).
 */
final class Validator
{
    private array $input;
    private array $errors = [];
    private array $validated = [];
    private ?string $currentField = null;

    public function __construct(array $input)
    {
        $this->input = $input;
    }

    public function required(string $field, ?string $label = null): self
    {
        $this->currentField = $field;
        $value = $this->input[$field] ?? null;

        if ($value === null || (is_string($value) && trim($value) === '')) {
            $this->addError($field, ($label ?? $this->humanize($field)) . ' is required.');
            return $this;
        }

        $this->validated[$field] = is_string($value) ? trim($value) : $value;
        return $this;
    }

    public function optional(string $field): self
    {
        $this->currentField = $field;
        $value = $this->input[$field] ?? null;

        if ($value !== null && $value !== '') {
            $this->validated[$field] = is_string($value) ? trim($value) : $value;
        } elseif (array_key_exists($field, $this->input)) {
            $this->validated[$field] = null;
        }

        return $this;
    }

    public function email(?string $field = null): self
    {
        $field ??= $this->currentField;
        if (!isset($this->validated[$field])) {
            return $this;
        }
        if (!filter_var($this->validated[$field], FILTER_VALIDATE_EMAIL)) {
            $this->addError($field, 'Enter a valid email address.');
        }
        return $this;
    }

    public function phone(?string $field = null): self
    {
        $field ??= $this->currentField;
        if (!isset($this->validated[$field])) {
            return $this;
        }
        // Accepts +country codes and digits/spaces/hyphens; deliberately
        // permissive on formatting since SMS gateways normalize this —
        // this is a sanity check, not a strict E.164 parser.
        if (!preg_match('/^\+?[0-9\s\-]{7,20}$/', $this->validated[$field])) {
            $this->addError($field, 'Enter a valid phone number.');
        }
        return $this;
    }

    public function maxLength(string $field, int $max): self
    {
        if (isset($this->validated[$field]) && mb_strlen((string) $this->validated[$field]) > $max) {
            $this->addError($field, $this->humanize($field) . " must be {$max} characters or fewer.");
        }
        return $this;
    }

    public function minLength(string $field, int $min): self
    {
        if (isset($this->validated[$field]) && mb_strlen((string) $this->validated[$field]) < $min) {
            $this->addError($field, $this->humanize($field) . " must be at least {$min} characters.");
        }
        return $this;
    }

    public function numeric(string $field): self
    {
        if (isset($this->validated[$field]) && !is_numeric($this->validated[$field])) {
            $this->addError($field, $this->humanize($field) . ' must be a number.');
        }
        return $this;
    }

    public function in(string $field, array $allowed): self
    {
        if (isset($this->validated[$field]) && !in_array($this->validated[$field], $allowed, true)) {
            $this->addError($field, $this->humanize($field) . ' is not a valid option.');
        }
        return $this;
    }

    /**
     * Registers a custom check. $callback receives the current value (or
     * null) and returns true if valid.
     */
    public function custom(string $field, callable $callback, string $message): self
    {
        $value = $this->validated[$field] ?? null;
        if (!$callback($value)) {
            $this->addError($field, $message);
        }
        return $this;
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function validated(): array
    {
        return $this->validated;
    }

    private function addError(string $field, string $message): void
    {
        $this->errors[$field] = $message;
        unset($this->validated[$field]);
    }

    private function humanize(string $field): string
    {
        return ucfirst(str_replace('_', ' ', $field));
    }
}
