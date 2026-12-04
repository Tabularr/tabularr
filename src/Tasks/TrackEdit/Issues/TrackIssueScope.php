<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

/** Defines an issue classification independently of presentation. */
enum TrackIssueScope: string
{
    case Selection = 'selection';
    case File = 'file';
    case Tracks = 'tracks';
}
