<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** What came of one series. */
enum PlexmatchResultKind: string
{
    case Refused = 'refused';
    case Would = 'would';
    case Done = 'done';
    case Failed = 'failed';

    /** The run may not change the series now, for a reason the caller gave. */
    case Held = 'held';
}
