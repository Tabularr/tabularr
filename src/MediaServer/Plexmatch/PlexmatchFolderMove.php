<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** A series folder whose every episode a run moves to one other folder, at the same places below it. */
final readonly class PlexmatchFolderMove
{
    /** @param bool $byLink Whether the folder moves by its link, which takes its files along. */
    public function __construct(public string $from, public string $to, public bool $byLink) {}
}
