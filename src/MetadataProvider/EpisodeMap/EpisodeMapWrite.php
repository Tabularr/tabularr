<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/**
 * What one series' map changes for one provider row: the entries whose match is new or other than
 * the stored one, the season numbers whose files are the provider's own, and the order's counts.
 */
final readonly class EpisodeMapWrite
{
    /**
     * @param EpisodeMapTitle $title The row as it was read, whose key has to stand for the write to be kept.
     * @param array<int, EpisodeMatch> $matches Keyed by entry id.
     * @param list<int> $joinedSeasons
     * @param array<int, true> $setAside The entries of files Sonarr manages whose stored match is a person's
     *                                   answer, which the new match sets aside, keyed by entry id.
     */
    public function __construct(
        public EpisodeMapTitle $title,
        public string $mapKey,
        public array $matches,
        public array $joinedSeasons,
        public int $atNumber,
        public int $atAnother,
        public int $withoutMatch,
        public int $toReview,
        public ?bool $newestFits = null,
        public int $atSpecial = 0,
        public array $setAside = [],
    ) {}

    /** Whether every file outside the specials is the episode of its own number. */
    public function fits(): bool
    {
        return $this->atAnother === 0 && $this->withoutMatch === 0 && $this->toReview === 0;
    }
}
