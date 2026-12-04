<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * What one media server's library folders say about one library path.
 *
 * The values are the strings `POST /settings/libraries/media-server-folders` answers with,
 * which the path dialog reads.
 */
enum MediaServerFolderState: string
{
    /** The path is one of the server's folders or sits inside one. */
    case Holds = 'holds';

    /** One of the server's folders sits inside the path, and none holds all of it. */
    case HoldsPart = 'holds part';

    /** No folder of the server overlaps the path. */
    case HoldsNone = 'holds none';

    /** The server did not say which folders it holds. */
    case Unknown = 'unknown';
}
