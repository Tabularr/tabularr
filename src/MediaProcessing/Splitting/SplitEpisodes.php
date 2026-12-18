<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * The episodes one file holds, as {@see SplitEpisodeResolver} found them.
 *
 * Each list runs in the order the parts are cut. A title is the episode's name Tabularr stores,
 * which the merge takes from a media manager, an NFO file, a media server, or a metadata
 * provider, and it is empty when none gave one, which leaves the part to take its title from
 * the file name. An absolute number is the one the scan or Sonarr stored,
 * and null when none is. A runtime is the one Tabularr stores for the episode, in seconds, and
 * null when none is.
 */
final readonly class SplitEpisodes
{
    /**
     * @param int|null $season Null when nothing states one.
     * @param list<int> $numbers The episode numbers.
     * @param list<string> $titles The stored title of each episode, or an empty string.
     * @param list<int|null> $absoluteNumbers The stored absolute number of each episode, or null.
     * @param list<float|null> $runtimes The stored runtime of each episode in seconds, or null.
     */
    public function __construct(
        public ?int  $season,
        public array $numbers,
        public array $titles = [],
        public array $absoluteNumbers = [],
        public array $runtimes = [],
    ) {}
}
