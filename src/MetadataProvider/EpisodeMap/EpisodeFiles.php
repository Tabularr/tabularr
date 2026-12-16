<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/**
 * The media entries of a series as the episode map reads them, {@see EpisodeMapRepository::filesAndCopies()},
 * with the further copies of each episode's file. A series where no episode has a copy has none.
 */
final readonly class EpisodeFiles
{
    /**
     * @param list<FileEpisode> $files
     * @param array<int, list<EpisodeCopy>> $copies By entry, an entry with no copy left out.
     * @param bool $waits Whether a copy has no title to be compared with yet, because Sonarr gives its
     *        episode none and the order Tabularr numbers the series by holds no match of the series
     *        until its map is first built, so the map is built once more after that.
     */
    public function __construct(
        public array $files,
        public array $copies = [],
        public bool $waits = false,
    ) {}

    /**
     * The entries with a copy named for another episode, whose match a person has to judge on every
     * order, because one of the episode's files may hold another episode.
     *
     * @return array<int, true>
     */
    public function doubted(): array
    {
        $doubted = [];
        foreach ($this->copies as $entryId => $copies) {
            if (array_any($copies, static fn(EpisodeCopy $copy): bool => $copy->namesOther)) {
                $doubted[$entryId] = true;
            }
        }

        return $doubted;
    }
}
