<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Models\Result;

/**
 * Which sockets are already listening on a port, as the host reports them.
 *
 * It enumerates rather than probing with a bind. Binding the port and treating failure as
 * taken is wrong on Windows, and it fails in the direction that matters, reporting the port
 * free when it is not.
 *
 * Measured on a Windows 10 host under PHP 8.5, with a second PHP process holding the port
 * and a `stream_socket_client()` to it accepted throughout:
 *
 * ```
 * holder: stream_socket_server('tcp://0.0.0.0:8321')      -> holding, serving connections
 * probe:  stream_socket_server('tcp://0.0.0.0:8321')      -> succeeded
 * probe:  stream_socket_server('tcp://127.0.0.1:8321')    -> succeeded
 * probe:  .NET TcpListener(Any, 8321)                     -> AddressAlreadyInUse
 * probe:  .NET TcpListener(Any, 8321) ExclusiveAddressUse -> AddressAlreadyInUse
 * ```
 *
 * PHP sets `SO_REUSEADDR` on a server socket, and on Windows that option means taking the
 * port from whoever has it rather than the POSIX reuse of a TIME_WAIT address. PHP therefore
 * binds a port the actual server refuses, because Caddy goes through Go, which does not set
 * it. A bind probe written in PHP is false reassurance here, and a successful probe takes
 * the port from a live server for as long as it holds it.
 *
 * It is the mistake the zombie-listener wedge in `docs/PROCESS_LIFECYCLE.md` records:
 * whether a port can be rebound is the wrong question on Windows, and asking the operating
 * system who is listening is the form of the question with a reliable answer.
 *
 * An empty list means nothing is listening, which is the only claim this makes. It does not
 * promise the bind will succeed, because a firewall policy, an HTTP.sys URL reservation or a
 * Windows excluded port range can refuse one with no listener present. A failure Result
 * means the host could not be asked, or answered with a table that could not be read, and a
 * caller does not read it as free.
 */
interface PortListenerTable
{
    /**
     * The sockets in LISTEN on `$port`, across every local address.
     *
     * @return Result<list<PortListener>>
     */
    public function listenersOn(int $port): Result;
}
