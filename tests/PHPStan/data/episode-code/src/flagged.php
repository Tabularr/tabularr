<?php

declare(strict_types=1);

namespace App\Web\Presenters\Fixture;

/** Flagged: each method builds an episode code by hand. */
final class HandBuiltEpisodeCodes
{
    public function episode(int $season, int $episode): string
    {
        return sprintf('S%02dE%02d', $season, $episode);
    }

    public function double(int $last): string
    {
        return sprintf('-E%02d', $last);
    }

    public function padded(int $episode): string
    {
        return 'E' . str_pad((string) $episode, 2, '0', STR_PAD_LEFT);
    }

    public function crossed(int $season, int $episode): string
    {
        return sprintf('%02d x %02d', $season, $episode);
    }
}
