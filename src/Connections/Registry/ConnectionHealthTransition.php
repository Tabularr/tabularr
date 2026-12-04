<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/** A user-meaningful reachability edge produced by the persisted ledger. */
enum ConnectionHealthTransition
{
    case None;
    case Lost;
    case Restored;
}
