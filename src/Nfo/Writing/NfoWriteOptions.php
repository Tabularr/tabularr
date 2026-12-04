<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** How a run writes NFO files. */
final readonly class NfoWriteOptions
{
    /**
     * @param bool $movieNfo Whether a movie with a folder of its own gets `movie.nfo`, rather than a file named after its video.
     * @param bool $replacesOthers Whether a file somebody else wrote goes to the trash for another.
     * @param list<string> $without The sources no value may come from.
     * @param bool $writesChangedIds Whether an id that changed since the first write replaces it.
     * @param bool $ownOnly Whether only files Tabularr wrote are written, and no other.
     * @param list<string> $expiring The sources whose values may stand in a file only while a row of theirs holds them.
     * @param bool $fillsOthers Whether a file somebody else wrote gets the tags it lacks, and keeps every other byte.
     * @param bool $posters Whether the public addresses of the posters of TMDB and TheTVDB are written.
     */
    public function __construct(
        public bool $movieNfo = false,
        public bool $replacesOthers = false,
        public array $without = [],
        public bool $writesChangedIds = false,
        public bool $ownOnly = false,
        public array $expiring = [],
        public bool $fillsOthers = false,
        public bool $posters = false,
    ) {}
}
