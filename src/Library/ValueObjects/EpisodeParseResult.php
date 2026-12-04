<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

class EpisodeParseResult
{
    /**
     * @param list<int> $episodes
     * @param list<int> $absoluteNumbers
     */
    public function __construct(
        private readonly ?int  $season,
        private readonly array $episodes,
        private readonly array $absoluteNumbers = [],
    ) {}

    public function getSeason(): ?int
    {
        return $this->season;
    }

    /** @return list<int> */
    public function getEpisodes(): array
    {
        return $this->episodes;
    }

    public function getPrimaryEpisode(): ?int
    {
        return $this->episodes[0] ?? null;
    }

    /** @return list<int> */
    public function getAbsoluteNumbers(): array
    {
        return $this->absoluteNumbers;
    }
}
