<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** One video of a series as the planner reads it. */
final readonly class PlexmatchSourceFile
{
    /**
     * @param string $path Its path in the series folder, with forward slashes.
     * @param list<int> $entryIds The episodes it holds, by entry id.
     * @param list<string> $ownPlaces The numbers it has without a line, as `season:number`.
     * @param bool $named Whether its name states them. Plex is told the number of one whose name does not.
     */
    public function __construct(public string $path, public array $entryIds, public array $ownPlaces, public bool $named = true) {}

    public function holdsOneEpisode(): bool
    {
        return count($this->entryIds) === 1 && count($this->ownPlaces) < 2;
    }
}
