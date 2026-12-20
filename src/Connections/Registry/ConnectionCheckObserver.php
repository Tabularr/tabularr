<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * Hears each check of the connection monitor once the ledger holds its result, so the runs that met
 * an outage before the monitor found it are judged by what it found, and the open pages show it.
 */
interface ConnectionCheckObserver
{
    /** The monitor asked a connection, and `$change` is what that changed about which are unavailable. */
    public function checked(ConnectionHealthTransition $change): void;
}
