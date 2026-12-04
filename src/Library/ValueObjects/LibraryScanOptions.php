<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

class LibraryScanOptions
{
    public function __construct(
        private readonly string $episodeRangePattern,
    ) {}

    public function getEpisodeRangePattern(): string
    {
        return $this->episodeRangePattern;
    }
}
