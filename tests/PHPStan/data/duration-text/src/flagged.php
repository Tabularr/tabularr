<?php

declare(strict_types=1);

namespace App\Web\Presenters\Fixture;

/** Flagged: each method writes a span by hand. */
final class HandWrittenSpans
{
    public function clock(int $seconds): string
    {
        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }

    public function elapsed(int $seconds): string
    {
        return intdiv($seconds, 3600) . 'h ' . ($seconds % 60) . 'm';
    }

    public function left(int $remaining): string
    {
        return '~' . floor($remaining / 60) . 'm left';
    }

    public function runtime(float $seconds): string
    {
        return (int) round($seconds / 60) . ' min';
    }
}
