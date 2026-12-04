<?php

declare(strict_types=1);

namespace App\Core\Net;

use App\Core\Platform\HostPlatform;

/**
 * Whether the program at the other end of a loopback connection is this machine's Server.
 *
 * Any account on the machine may listen on the app's port while the Server is down, or beside
 * it on an address the Server does not hold. A request signed for the Server's own hub would
 * then reach that account. So before one is sent, the system is asked who owns the server
 * side of the connection and every listener on its port, and the request goes only when each
 * one is the Server. The desktop window asks the same question in `desktop/src/listener.rs`.
 *
 * On Linux the owners are uids, read from `/proc/net`. On Windows they are processes, read
 * through iphlpapi. On macOS they are this account's own sockets, read from the kernel through
 * libproc, because macOS hides every other account's.
 */
final readonly class PortHolder
{
    /** @param PortSocketTable|null $table Null where the system is not asked, which trusts every connection. */
    public function __construct(
        private ?PortSocketTable $table,
    ) {}

    /** This host's own socket table. */
    public static function tableForThisHost(): PortSocketTable
    {
        $platform = HostPlatform::current();

        return self::tableFor($platform, $platform === HostPlatform::MacOs && LibprocPortSocketTable::available());
    }

    /**
     * The socket table of a platform. A Mac asks the kernel through FFI, and `lsof` only where
     * FFI cannot reach libproc, because `lsof` waits on a silent share as {@see LibprocPortSocketTable} says.
     */
    public static function tableFor(HostPlatform $platform, bool $macKernelReadable): PortSocketTable
    {
        return match ($platform) {
            HostPlatform::Windows => new IpHelperPortSocketTable(),
            HostPlatform::MacOs => $macKernelReadable ? new LibprocPortSocketTable() : new LsofPortSocketTable(),
            HostPlatform::Linux, HostPlatform::Other => new ProcPortSocketTable(),
        };
    }

    /**
     * True when the server side of the connection from `$clientPort` to `$port`, and every
     * listener on `$port`, belongs to this Server.
     *
     * A table that cannot be read answers false, because the socket it hides could be
     * another program's.
     */
    public function serves(int $port, int $clientPort): bool
    {
        if ($this->table === null) {
            return true;
        }

        $sockets = $this->table->onPort($port);
        if ($sockets === null) {
            return false;
        }

        return self::judge($sockets, $port, $clientPort, $this->table->isServer(...));
    }

    /**
     * Why nothing may be sent over the connection from `$localPort` to `$ip`:`$port`, or null.
     *
     * A connection that leaves this computer is not judged, because the system cannot say who
     * answers it.
     */
    public function refusal(string $ip, int $port, int $localPort): ?string
    {
        if (!IpRange::isLoopbackAddress($ip) || $this->serves($port, $localPort)) {
            return null;
        }

        return 'Another program holds port ' . $port . ' on this computer, so nothing was sent to it.';
    }

    /**
     * The judgment itself, over a table already read.
     *
     * The listeners alone are not enough, because a program can accept a connection and close
     * its listener before the Server binds. The server side alone is not enough either,
     * because a port the Server shares sends other connections to the other program.
     *
     * @param list<PortSocket> $sockets
     * @param \Closure(int): bool $isServer
     */
    public static function judge(array $sockets, int $port, int $clientPort, \Closure $isServer): bool
    {
        $owners = [];
        $listeners = 0;
        $ends = 0;
        foreach ($sockets as $socket) {
            if ($socket->localPort !== $port) {
                continue;
            }
            if ($socket->listening) {
                $listeners++;
                $owners[$socket->owner] = true;
                continue;
            }
            if ($socket->remotePort === $clientPort
                && IpRange::isLoopbackAddress($socket->localAddress)
                && IpRange::isLoopbackAddress($socket->remoteAddress)
            ) {
                $ends++;
                $owners[$socket->owner] = true;
            }
        }
        if ($listeners === 0 || $ends === 0) {
            return false;
        }

        foreach (array_keys($owners) as $owner) {
            if (!$isServer($owner)) {
                return false;
            }
        }

        return true;
    }
}
