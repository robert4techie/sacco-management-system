<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Paginator
 *
 * Computes safe LIMIT/OFFSET values from a user-supplied page number,
 * clamping rather than trusting it directly — a raw `?page=` value could
 * otherwise be negative, non-numeric, or astronomically large (all cheap
 * ways to make a query slow or throw). The page number that comes back
 * out via `currentPage()` is always the clamped, safe value, so a view
 * rendering "Page X of Y" never shows a value that couldn't have produced
 * the results on screen.
 */
final class Paginator
{
    private int $currentPage;
    private int $perPage;
    private int $totalCount;
    private int $totalPages;

    private function __construct(int $currentPage, int $perPage, int $totalCount)
    {
        $this->perPage = $perPage;
        $this->totalCount = $totalCount;
        $this->totalPages = max(1, (int) ceil($totalCount / $perPage));
        $this->currentPage = max(1, min($currentPage, $this->totalPages));
    }

    public static function fromRequest(int $totalCount, int $perPage = 20, string $queryParam = 'page'): self
    {
        $requested = filter_input(INPUT_GET, $queryParam, FILTER_VALIDATE_INT) ?: 1;
        return new self($requested, $perPage, $totalCount);
    }

    public function limit(): int
    {
        return $this->perPage;
    }

    public function offset(): int
    {
        return ($this->currentPage - 1) * $this->perPage;
    }

    public function currentPage(): int
    {
        return $this->currentPage;
    }

    public function totalPages(): int
    {
        return $this->totalPages;
    }

    public function totalCount(): int
    {
        return $this->totalCount;
    }

    public function hasPrevious(): bool
    {
        return $this->currentPage > 1;
    }

    public function hasNext(): bool
    {
        return $this->currentPage < $this->totalPages;
    }
}
