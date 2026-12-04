<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * One TCP socket on a port, as the system's socket table lists it, with the account or process that owns it.
 *
 * It belongs to a uid on Linux and to a process id on Windows. {@see PortSocketTable::isServer()}
 * reads it the way its own table wrote it.
 */
final readonly class PortSocket
{
    public function __construct(
        public bool $listening,
        public string $localAddress,
        public int $localPort,
        public string $remoteAddress,
        public int $remotePort,
        public int $owner,
    ) {}
}
