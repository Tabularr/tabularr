<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** What becomes of one tag of an NFO file. */
enum NfoTagChange: string
{
    case Changed = 'changed';
    case Added = 'added';
    case Removed = 'removed';
    case Kept = 'kept';
    case Same = 'same';
}
