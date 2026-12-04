<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

/** The titles and episodes whose values left with a file, where another file may take over. */
final readonly class NfoLostValues
{
    /**
     * @param list<int> $titleIds
     * @param list<int> $entryIds
     * @param list<int> $sharingTitleIds the albums whose files name a release that a file which left named too
     */
    public function __construct(
        public array $titleIds,
        public array $entryIds,
        public array $sharingTitleIds = [],
    ) {}
}
