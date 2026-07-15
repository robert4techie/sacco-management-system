<?php

declare(strict_types=1);

/**
 * includes/components/status_badge.php
 *
 * A small reusable UI partial for the coloured status pills used across the
 * staff app (member status, loan status, expense status, …). Centralising the
 * colour mapping here keeps the pills consistent instead of each page
 * hard-coding its own hex values.
 *
 * Usage:
 *   render_status_badge('active');
 *   render_status_badge('pending_approval', 'Pending');   // custom label
 */

if (!function_exists('render_status_badge')) {
    /**
     * Echoes a coloured status pill for the given status key.
     */
    function render_status_badge(string $status, ?string $label = null): void
    {
        static $palette = [
            'active'           => ['#e6f4ea', '#0b7a44'],
            'disbursed'        => ['#e6f4ea', '#0b7a44'],
            'approved'         => ['#e6f0fd', '#1d5bb5'],
            'paid'             => ['#e6f4ea', '#0b7a44'],
            'pending'          => ['#fdf6e6', '#9a7b1d'],
            'pending_approval' => ['#fdf6e6', '#9a7b1d'],
            'tentative'        => ['#fdf6e6', '#9a7b1d'],
            'suspended'        => ['#fde6e6', '#b51d1d'],
            'rejected'         => ['#fde6e6', '#b51d1d'],
            'inactive'         => ['#f0f0f0', '#888888'],
            'closed'           => ['#eef0ee', '#555555'],
        ];

        [$bg, $fg] = $palette[$status] ?? ['#eef0ee', '#555555'];
        $text = $label ?? ucwords(str_replace('_', ' ', $status));

        printf(
            '<span style="display:inline-block; padding:3px 10px; border-radius:20px; font-size:12px; font-weight:600; background:%s; color:%s;">%s</span>',
            htmlspecialchars($bg, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($fg, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
        );
    }
}
