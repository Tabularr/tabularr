<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/**
 * One row of a right-click menu's selection and the title behind it: a file with the episode or
 * track it holds, or a folder at or below the title's folder.
 */
final readonly class MediaCopyRow
{
    /**
     * @param string $key `file:{id}` or `folder:{path}`, as the menu named the row
     * @param list<array{volume: int|null, number: int, name: string}> $entries in file order, empty for a folder
     * @param list<string> $musicBrainzTrackIds the MusicBrainz track of each track the file holds, in file order
     */
    public function __construct(
        public string $key,
        public int $titleId,
        public array $entries,
        public array $musicBrainzTrackIds = [],
    ) {}
}
