<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

/**
 * The direction of a sort rule that does not rank by a list.
 *
 * Descending and ascending order a number, such as channels or bitrate. First and last place
 * the tracks that have a role, such as forced, before or after the rest.
 */
enum SortDirection: string
{
    case Descending = 'descending';
    case Ascending = 'ascending';
    case First = 'first';
    case Last = 'last';
}
