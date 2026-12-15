<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/**
 * One media entry of a series, as the sources beside the metadata provider describe it.
 *
 * The name and the date are the media manager's. `$fileName` is read for both where the manager
 * gives neither. `$serverIds` holds the provider's own episode ids a media server matched it to,
 * and `$convertedId` the id the provider answered for another provider's id of it, the episode TMDB
 * links to a TheTVDB episode, kept only while that TheTVDB episode is the one the entry's TheTVDB
 * match is sure of. For a file Sonarr manages it is TMDB's link to the episode Sonarr has it on.
 *
 * `$managed` says that Sonarr lists the entry's file, so it is on the episode Sonarr's import put it
 * on, which is sure whatever the file's own name says. `$sonarrSeason` and `$sonarrNumber` are that
 * episode's numbers where Sonarr links the file to another episode than the one its file name
 * numbers, as where Sonarr kept a release's own file name, and the name and the date are then that
 * episode's. See docs/METADATA_PROVIDERS.md "A file Sonarr manages".
 */
final readonly class FileEpisode
{
    /**
     * @param list<int> $itemIds The items that hold it, so entries of one file are told apart.
     * @param list<string> $serverIds
     */
    public function __construct(
        public int $entryId,
        public ?int $seasonNumber,
        public int $number,
        public ?int $absoluteNumber = null,
        public string $name = '',
        public ?string $date = null,
        public ?float $seconds = null,
        public array $itemIds = [],
        public string $fileName = '',
        public array $serverIds = [],
        public string $convertedId = '',
        public bool $managed = false,
        public ?int $sonarrSeason = null,
        public ?int $sonarrNumber = null,
    ) {}

    /** The season of the episode Sonarr has the file on, which is its own where Sonarr links it to no other. */
    public function sonarrSeason(): ?int
    {
        return $this->sonarrNumber === null ? $this->seasonNumber : $this->sonarrSeason;
    }

    /** The number of the episode Sonarr has the file on, which is its own where Sonarr links it to no other. */
    public function sonarrNumber(): int
    {
        return $this->sonarrNumber ?? $this->number;
    }

    /** The same episode without the media manager's name and date, so the file's name is read for both. */
    public function withoutManager(): self
    {
        return new self(
            $this->entryId,
            $this->seasonNumber,
            $this->number,
            $this->absoluteNumber,
            '',
            null,
            $this->seconds,
            $this->itemIds,
            $this->fileName,
            $this->serverIds,
            $this->convertedId,
            $this->managed,
            $this->sonarrSeason,
            $this->sonarrNumber,
        );
    }

    /**
     * The same episode, with what names it on one provider.
     *
     * @param list<string> $serverIds
     */
    public function withIds(array $serverIds, string $convertedId): self
    {
        return $serverIds === $this->serverIds && $convertedId === $this->convertedId ? $this : new self(
            $this->entryId,
            $this->seasonNumber,
            $this->number,
            $this->absoluteNumber,
            $this->name,
            $this->date,
            $this->seconds,
            $this->itemIds,
            $this->fileName,
            $serverIds,
            $convertedId,
            $this->managed,
            $this->sonarrSeason,
            $this->sonarrNumber,
        );
    }
}
