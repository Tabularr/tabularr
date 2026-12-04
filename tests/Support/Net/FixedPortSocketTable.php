<?php

declare(strict_types=1);

namespace Tests\Support\Net;

use App\Core\Net\PortSocket;
use App\Core\Net\PortSocketTable;

/** A socket table in which one owner holds the port, and owner 1 alone is the Server. */
final class FixedPortSocketTable implements PortSocketTable
{
    public const int SERVER = 1;

    public const int OTHER_PROGRAM = 2;

    public function __construct(
        private readonly int $holder,
    ) {}

    public function onPort(int $port): array
    {
        return [
            new PortSocket(true, '127.0.0.1', $port, '', 0, $this->holder),
            new PortSocket(true, '::1', $port, '', 0, $this->holder),
            new PortSocket(false, '127.0.0.1', $port, '127.0.0.1', 50000, $this->holder),
        ];
    }

    public function isServer(int $owner): bool
    {
        return $owner === self::SERVER;
    }
}
