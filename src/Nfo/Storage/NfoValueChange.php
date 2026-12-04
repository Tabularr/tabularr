<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

/** What a read of a file changed in what it says. */
enum NfoValueChange
{
    case Same;

    /** It says more, or something else of a field that a merge empties once no source gives it. */
    case Gained;

    /** It names another value, or none, of a field that a merge keeps once no source gives it. */
    case Went;
}
