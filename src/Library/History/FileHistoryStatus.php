<?php

declare(strict_types=1);

namespace App\Library\History;

/**
 * Whether a file the history lists is still in the library.
 *
 * A file is judged by its logical file, the media item, so a file a task converted, renamed or
 * replaced is Here while its item keeps a live version.
 */
enum FileHistoryStatus: string
{
    case Here = 'here';
    case Removed = 'removed';
    case LibraryRemoved = 'library_removed';
}
