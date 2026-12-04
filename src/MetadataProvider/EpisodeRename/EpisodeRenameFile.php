<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

/** One file of a series with the number it has and the one an episode order gives it. */
final readonly class EpisodeRenameFile
{
    /**
     * @param non-empty-list<int> $episodes The episodes the file holds, in order.
     * @param list<int> $entryIds The media entries of those episodes.
     * @param list<int> $toEpisodes
     * @param string $detail What the state says nothing of, such as the limit a name is over.
     */
    public function __construct(
        public int $mediaFileId,
        public string $path,
        public int $season,
        public array $episodes,
        public array $entryIds,
        public EpisodeRenameState $state = EpisodeRenameState::NotHeld,
        public int $toSeason = 0,
        public array $toEpisodes = [],
        public string $newPath = '',
        public string $detail = '',
        public int $mediaItemId = 0,
    ) {}

    /** The same file in another state, with nothing of its new place kept but the numbers. */
    public function as(EpisodeRenameState $state, string $detail = ''): self
    {
        return new self($this->mediaFileId, $this->path, $this->season, $this->episodes, $this->entryIds, $state, $this->toSeason, $this->toEpisodes, '', $detail, $this->mediaItemId);
    }

    /** @param non-empty-list<int> $episodes */
    public function to(int $season, array $episodes, EpisodeRenameState $state, string $newPath = ''): self
    {
        return new self($this->mediaFileId, $this->path, $this->season, $this->episodes, $this->entryIds, $state, $season, $episodes, $newPath, '', $this->mediaItemId);
    }

    /**
     * The file with the number its name holds, where the library has another one for it.
     *
     * @param non-empty-list<int> $episodes
     */
    public function named(int $season, array $episodes): self
    {
        return new self($this->mediaFileId, $this->path, $season, $episodes, $this->entryIds, EpisodeRenameState::Rename, $this->toSeason, $this->toEpisodes, '', '', $this->mediaItemId);
    }

    /** What it holds. Files that hold the same episodes are versions of one. */
    public function holds(): string
    {
        return implode(',', $this->entryIds);
    }

    /** Whether the series counts it, which is every file outside the specials. */
    public function counts(): bool
    {
        return $this->season > 0;
    }

    /** The number the name holds, such as S02E03-E04. */
    public function number(): string
    {
        return self::spelled($this->season, $this->episodes);
    }

    /** The number the order gives it, or '' where it gives none. */
    public function newNumber(): string
    {
        return $this->toEpisodes === [] ? '' : self::spelled($this->toSeason, $this->toEpisodes);
    }

    /**
     * The places it takes once the run is done.
     *
     * @return list<string>
     */
    public function placesAfter(): array
    {
        return $this->state === EpisodeRenameState::Rename ? self::places($this->toSeason, $this->toEpisodes) : $this->placesNow();
    }

    /** @return list<string> */
    public function placesNow(): array
    {
        return self::places($this->season, $this->episodes);
    }

    /**
     * @param list<int> $episodes
     * @return list<string>
     */
    private static function places(int $season, array $episodes): array
    {
        return array_map(static fn(int $episode): string => $season . ':' . $episode, $episodes);
    }

    /** @param non-empty-list<int> $episodes */
    private static function spelled(int $season, array $episodes): string
    {
        $last = $episodes[count($episodes) - 1];

        return sprintf('S%02dE%02d', $season, $episodes[0]) . (count($episodes) > 1 ? sprintf('-E%02d', $last) : '');
    }
}
