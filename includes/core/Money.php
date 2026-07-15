<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;

/**
 * Money
 *
 * Immutable value object wrapping an integer amount in minor units (e.g.
 * cents). All arithmetic happens on integers — this class exists
 * specifically so that no other part of the codebase is ever tempted to
 * do `$a + $b` on raw floats for currency, which silently accumulates
 * rounding error over thousands of transactions.
 *
 * Construction from a decimal string (as typed by a user, e.g. "150000.50")
 * is the ONLY place float-like input is parsed, and it's done via string
 * manipulation rather than casting to (float) first, to avoid the
 * precision loss floats introduce before you even reach the rounding step.
 */
final class Money
{
    private function __construct(
        private int $minorUnits,
        private string $currencyCode,
        private int $decimalPlaces
    ) {
    }

    public static function fromMinorUnits(int $minorUnits, string $currencyCode, int $decimalPlaces = 2): self
    {
        return new self($minorUnits, strtoupper($currencyCode), $decimalPlaces);
    }

    /**
     * Parses user-entered decimal input (e.g. from a form field) into
     * minor units without ever casting through float.
     *
     * @throws InvalidArgumentException on malformed input
     */
    public static function fromDecimalString(string $input, string $currencyCode, int $decimalPlaces = 2): self
    {
        $input = trim($input);
        if (!preg_match('/^\d+(\.\d+)?$/', $input)) {
            throw new InvalidArgumentException("Invalid amount: {$input}");
        }

        [$whole, $fraction] = array_pad(explode('.', $input, 2), 2, '0');
        $fraction = str_pad(substr($fraction, 0, $decimalPlaces), $decimalPlaces, '0', STR_PAD_RIGHT);

        $minorUnits = ((int) $whole) * (10 ** $decimalPlaces) + (int) $fraction;

        return new self($minorUnits, strtoupper($currencyCode), $decimalPlaces);
    }

    public function minorUnits(): int
    {
        return $this->minorUnits;
    }

    public function add(Money $other): self
    {
        $this->assertSameCurrency($other);
        return new self($this->minorUnits + $other->minorUnits, $this->currencyCode, $this->decimalPlaces);
    }

    public function subtract(Money $other): self
    {
        $this->assertSameCurrency($other);
        return new self($this->minorUnits - $other->minorUnits, $this->currencyCode, $this->decimalPlaces);
    }

    public function isNegative(): bool
    {
        return $this->minorUnits < 0;
    }

    public function isGreaterThan(Money $other): bool
    {
        $this->assertSameCurrency($other);
        return $this->minorUnits > $other->minorUnits;
    }

    /**
     * Splits an amount into $parts as evenly as possible with no lost
     * minor units (the classic "how do you divide 100 by 3 evenly"
     * problem) — the remainder is distributed one minor unit at a time to
     * the first N parts, so summing the results always reconstructs the
     * original amount exactly. Used for dividend distribution.
     */
    /**
     * Splits this amount into $parts as-equal-as-possible pieces, lossless
     * (the pieces always sum back to the original to the minor unit). Thin
     * wrapper over allocate() with equal ratios — used for loan schedules
     * where principal/interest is spread evenly across installments.
     *
     * @return self[]
     */
    public function allocateEvenly(int $parts): array
    {
        if ($parts < 1) {
            throw new InvalidArgumentException('Parts must be at least 1.');
        }
        return $this->allocate(array_fill(0, $parts, 1));
    }

    public function allocate(array $ratios): array
    {
        $totalRatio = array_sum($ratios);
        if ($totalRatio <= 0) {
            throw new InvalidArgumentException('Ratios must sum to a positive number.');
        }

        $remainder = $this->minorUnits;
        $results = [];

        foreach ($ratios as $i => $ratio) {
            $share = intdiv($this->minorUnits * (int) $ratio, (int) $totalRatio);
            $results[$i] = $share;
            $remainder -= $share;
        }

        // Distribute any leftover minor units (from integer division
        // truncation) one at a time so the total always reconciles exactly.
        $i = 0;
        $keys = array_keys($results);
        while ($remainder > 0 && $keys !== []) {
            $results[$keys[$i % count($keys)]]++;
            $remainder--;
            $i++;
        }

        return array_map(
            fn (int $minor) => self::fromMinorUnits($minor, $this->currencyCode, $this->decimalPlaces),
            $results
        );
    }

    public function format(): string
    {
        $divisor = 10 ** $this->decimalPlaces;
        $whole = intdiv($this->minorUnits, $divisor);
        $fraction = abs($this->minorUnits % $divisor);

        $formattedWhole = number_format($whole);

        return $this->decimalPlaces > 0
            ? "{$this->currencyCode} {$formattedWhole}." . str_pad((string) $fraction, $this->decimalPlaces, '0', STR_PAD_LEFT)
            : "{$this->currencyCode} {$formattedWhole}";
    }

    private function assertSameCurrency(Money $other): void
    {
        if ($this->currencyCode !== $other->currencyCode) {
            throw new InvalidArgumentException(
                "Cannot combine {$this->currencyCode} with {$other->currencyCode}."
            );
        }
    }
}
