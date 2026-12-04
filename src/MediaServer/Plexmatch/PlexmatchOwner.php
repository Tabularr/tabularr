<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** Whose a series' `.plexmatch` is, by the hash of what it holds now. */
enum PlexmatchOwner: string
{
    case Nobody = 'nobody';
    case App = 'app';
    case SomeoneElse = 'someone_else';
}
