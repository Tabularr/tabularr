<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * The system's TCP socket table for one port, and whether an owner in it is this Server.
 *
 * {@see PortHolder} judges a connection by it. Each platform reads its own table.
 */
interface PortSocketTable
{
    /**
     * Every listener on `$port` and every established connection whose local port is `$port`.
     *
     * Null means the table could not be read, so a socket in it would go unseen.
     *
     * @return list<PortSocket>|null
     */
    public function onPort(int $port): ?array;

    /** Whether the account or process that owns a socket in this table is this Server. */
    public function isServer(int $owner): bool;
}
