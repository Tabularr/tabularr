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
     * @param array<int, list<EpisodeCopy>> $copies By entry, an entry with no copy left out. A copy
     *        of a file of two episodes is under both entries.
     */
    public function __construct(
        public array $files,
        public array $copies = [],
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
