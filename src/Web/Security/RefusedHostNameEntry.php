<?php

declare(strict_types=1);

namespace App\Web\Security;

/** What recording a refused host name did to the list the Security page shows. */
enum RefusedHostNameEntry
{
    /** The list held the name already, or could not be written. */
    case Known;

    /** The name joined a list with room for it. */
    case Added;

    /** The name joined a full list, and the oldest name left it. */
    case AddedPastLimit;
}
