<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * The episodes one file holds, as {@see SplitEpisodeResolver} found them.
 *
 * Each list runs in the order the parts are cut. A title is the one a media manager or Plex
 * stored for the episode, and it is empty when nothing stored one, which leaves the part to
 * take its title from the file name. An absolute number is the one the scan or Sonarr stored,
 * and null when none is.
 */
final readonly class SplitEpisodes
{
    /**
     * @param int|null $season Null when nothing states one.
     * @param list<int> $numbers The episode numbers.
     * @param list<string> $titles The stored title of each episode, or an empty string.
     * @param list<int|null> $absoluteNumbers The stored absolute number of each episode, or null.
     */
    public function __construct(
        public ?int  $season,
        public array $numbers,
        public array $titles = [],
        public array $absoluteNumbers = [],
    ) {}
}
