<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** Why Fill Missing Tags leaves somebody else's file as it is. */
enum NfoFillRefusal
{
    /** The reader does not read the whole file, so a tag could land in the wrong place. */
    case NotWhole;

    /** Its encoding is one whose bytes Tabularr does not write back. */
    case Encoding;

    /** A value holds a character the file's encoding cannot. */
    case Characters;
}
