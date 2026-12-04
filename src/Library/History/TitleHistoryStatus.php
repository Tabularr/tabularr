<?php

declare(strict_types=1);

namespace App\Library\History;

/**
 * Whether a title the history lists still has its files.
 *
 * A title is Removed when none of its files has a live version anywhere, a work folder
 * included, so a title and its files never disagree. It is Library Removed when every one of
 * its files went because its library or library path left the app, which may leave the files
 * on disk.
 */
enum TitleHistoryStatus: string
{
    case Here = 'here';
    case PartlyRemoved = 'partly_removed';
    case Removed = 'removed';
    case LibraryRemoved = 'library_removed';

    /**
     * The status of a title from its file counts.
     *
     * `$filesLive` counts the title's live files in libraries and work folders,
     * `$filesRemoved` the listed files whose item has no live version, and
     * `$filesLibraryRemoved` those of them a library or library path removal ended.
     */
    public static function fromCounts(int $filesLive, int $filesRemoved, int $filesLibraryRemoved): self
    {
        if ($filesLive === 0) {
            return $filesRemoved > 0 && $filesLibraryRemoved === $filesRemoved ? self::LibraryRemoved : self::Removed;
        }

        return $filesRemoved > 0 ? self::PartlyRemoved : self::Here;
    }
}
