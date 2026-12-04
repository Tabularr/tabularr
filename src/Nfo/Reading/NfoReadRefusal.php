<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** Why an NFO file that is a link was not read. */
enum NfoReadRefusal
{
    /** It leads out of every library and work folder. */
    case LinkLeadsOut;

    /** Where it may lead could not be read. */
    case Unknown;
}
