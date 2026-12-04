<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** What the app did last with a series' `.plexmatch`. */
enum PlexmatchState: string
{
    /** It holds the app's lines. */
    case Written = 'written';

    /** It was emptied, and it stays until Plex has read that. */
    case Emptied = 'emptied';
}
