<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

use App\Core\Utils\EpisodeCode;

/** One file of a series with the number it has and the one an episode order gives it. */
final readonly class EpisodeRenameFile
{
    /**
     * @param non-empty-list<int> $episodes The episodes the file holds, in order.
     * @param list<int> $entryIds The media entries of those episodes.
     * @param list<int> $toEpisodes
     * @param string $detail What the state says nothing of, such as the limit a name is over.
     * @param string $partsOf The group of files a person chose as the parts of one episode that the file is in, '' for none.
     * @param int $part The part of that episode the file is, 1 for the first, 0 outside a group.
     * @param list<array{int, int}> $numbers Each episode it holds with its own season, where they are of two.
     * @param list<int> $cameFrom The entries its line was on until it last moved, [] for one that never moved.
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
        public string $partsOf = '',
        public int $part = 0,
        public array $numbers = [],
        public array $cameFrom = [],
    ) {}

    /** The same file in another state, with nothing of its new place kept but the numbers. */
    public function as(EpisodeRenameState $state, string $detail = ''): self
    {
        return new self($this->mediaFileId, $this->path, $this->season, $this->episodes, $this->entryIds, $state, $this->toSeason, $this->toEpisodes, '', $detail, $this->mediaItemId, $this->partsOf, $this->part, $this->numbers, $this->cameFrom);
    }

    /** @param non-empty-list<int> $episodes */
    public function to(int $season, array $episodes, EpisodeRenameState $state, string $newPath = ''): self
    {
        return new self($this->mediaFileId, $this->path, $this->season, $this->episodes, $this->entryIds, $state, $season, $episodes, $newPath, '', $this->mediaItemId, $this->partsOf, $this->part, $this->numbers, $this->cameFrom);
    }

    /**
     * The file with the number its name holds, where the library has another one for it.
     *
     * @param non-empty-list<int> $episodes
     */
    public function named(int $season, array $episodes): self
    {
        return new self($this->mediaFileId, $this->path, $season, $episodes, $this->entryIds, EpisodeRenameState::Rename, $this->toSeason, $this->toEpisodes, '', '', $this->mediaItemId, $this->partsOf, $this->part, cameFrom: $this->cameFrom);
    }

    /** The file as part `$part` of the group of parts `$group` a person chose for one episode. */
    public function asPart(string $group, int $part): self
    {
        return new self($this->mediaFileId, $this->path, $this->season, $this->episodes, $this->entryIds, $this->state, $this->toSeason, $this->toEpisodes, $this->newPath, $this->detail, $this->mediaItemId, $group, $part, $this->numbers, $this->cameFrom);
    }

    /**
     * What it holds. Files that hold the same episodes are versions of one, and the files a person
     * chose as the parts of one episode hold it together, so they may share its number.
     */
    public function holds(): string
    {
        return $this->partsOf !== '' ? $this->partsOf : implode(',', $this->entryIds);
    }

    /** Whether it keeps its name only because another file of the series, whose path is {@see $detail}, keeps the number or the name it would take. */
    public function waits(): bool
    {
        return $this->detail !== '' && in_array($this->state, [EpisodeRenameState::Conflict, EpisodeRenameState::NameTaken], true);
    }

    /**
     * Whether it is a version of the episode `$file` still holds and took the number of the order before
     * it, as after a run that stopped between the two.
     */
    public function wentBefore(self $file): bool
    {
        $from = $this->cameFrom;
        $still = $file->entryIds;
        sort($from);
        sort($still);

        return $this->state !== EpisodeRenameState::Rename && $from !== [] && $from === $still;
    }

    /** Whether the series counts it, which is every file outside the specials. */
    public function counts(): bool
    {
        return $this->season > 0;
    }

    /** The number the name holds, such as S02E03-E04, or S02E03, E05 for episodes that do not follow each other. */
    public function number(): string
    {
        return $this->numbers !== [] ? EpisodeCode::ofFile($this->numbers) : self::spelled($this->season, $this->episodes);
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
        return EpisodeCode::ofFile(array_map(static fn(int $episode): array => [$season, $episode], $episodes));
    }
}
