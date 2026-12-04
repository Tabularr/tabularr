<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Models\Result;
use App\Core\Net\LibprocPortSocketTable;
use App\Core\Process\CommandLine;

/**
 * The {@see PortListenerTable} for macOS, through the kernel's list of this account's own
 * sockets and then a bind of each wildcard.
 *
 * Inside the app no tool lists every socket. macOS 27 hides every socket a process does not own
 * from the `net.inet.tcp.pcblist_n` table `netstat` reads while an ad-hoc signed process is among
 * its living ancestors. FrankenPHP's macOS build is ad-hoc signed, so every `netstat` the app
 * starts prints only its headers and exits 0. Measured on 2026-11-10: the same reader saw the
 * whole table once its ad-hoc parent had exited, and under a Developer ID signed parent.
 *
 * So the table names the listeners of the signed-in user's own processes, read from the kernel
 * through libproc in {@see LibprocPortSocketTable::listenersOn()}, which covers a second copy of
 * the app and a server a person started. When that is nothing, it binds the two wildcards the
 * server binds, and a bind refused with `EADDRINUSE` is a holder the app cannot name, such as a
 * program running as root or as another user. `lsof` is asked only where FFI cannot reach
 * libproc, because it reads every open file of the account, so a file on a share whose server
 * has gone silent holds it in the kernel until macOS unmounts the share, and the start waited
 * with it. `lsof` lists to an account only that account's own sockets, as libproc does, so it
 * never named a holder that the kernel's list leaves out, which the bind finds.
 *
 * The bind is sound here and not on Windows, which the interface's docblock records. With
 * `SO_REUSEADDR` set, as Go sets it, macOS refuses the wildcard bind over a wildcard listener
 * and over any other account's listener, a loopback-only one included. It allows it over the
 * same account's loopback-only listener, which the kernel's list names first.
 */
final class MacOsPortListenerTable implements PortListenerTable
{
    /** The wildcards the server binds: Caddy's `:port` listens on both families. */
    private const array WILDCARDS = ['0.0.0.0', '::'];

    /** @var \Closure(string, int): bool */
    private readonly \Closure $addressInUse;

    /** @var \Closure(int): (list<array{pid: int, address: string, name: string}>|null) */
    private readonly \Closure $ownListeners;

    /**
     * @param (\Closure(string, int): bool)|null $addressInUse whether binding the address and port fails with `EADDRINUSE`
     * @param (\Closure(int): (list<array{pid: int, address: string, name: string}>|null))|null $ownListeners this account's listeners on a port, or null where the kernel cannot be read
     */
    public function __construct(
        private readonly CommandOutputReader $reader,
        ?\Closure $addressInUse = null,
        ?\Closure $ownListeners = null,
    ) {
        $this->addressInUse = $addressInUse ?? self::bindRefused(...);
        $this->ownListeners = $ownListeners ?? static fn(int $port): ?array => LibprocPortSocketTable::listenersOn($port);
    }

    /**
     * @return Result<list<PortListener>>
     */
    public function listenersOn(int $port): Result
    {
        $own = ($this->ownListeners)($port);
        if ($own !== null) {
            $listeners = array_map(
                static fn(array $listener): PortListener => new PortListener($listener['address'], $port, $listener['pid'], $listener['name']),
                $own,
            );
        } else {
            $output = $this->reader->read(
                CommandLine::create('lsof')->with('-nP', '-iTCP:' . $port, '-sTCP:LISTEN', '-F', 'pcn'),
                [1],
            );
            if ($output->isFailure()) {
                return Result::commandFailure('Could not read the TCP listener table: ' . $output->getMessage());
            }
            $listeners = $this->parse($output->getValue(), $port);
        }
        if ($listeners !== []) {
            return Result::successWithArray($listeners);
        }

        foreach (self::WILDCARDS as $address) {
            if (($this->addressInUse)($address, $port)) {
                $shown = str_contains($address, ':') ? '[' . $address . ']' : $address;
                $listeners[] = new PortListener($shown, $port, 0, "a program this account cannot see, such as another user's");
            }
        }

        return Result::successWithArray($listeners);
    }

    /**
     * Picks the listeners on `$port` out of `lsof -F pcn` output.
     *
     * Each process starts with a `p<pid>` line and its `c<name>` line, and each of its sockets
     * follows as an `f<fd>` line and an `n<address>:<port>` line. A wildcard address reads `*`.
     *
     * @return list<PortListener>
     */
    public function parse(string $lsofOutput, int $port): array
    {
        $listeners = [];
        $pid = 0;
        $name = '';

        foreach (preg_split('/\R/', $lsofOutput) ?: [] as $line) {
            $field = substr($line, 0, 1);
            $value = substr($line, 1);
            if ($field === 'p' && ctype_digit($value)) {
                $pid = (int) $value;
                $name = '';
            } elseif ($field === 'c') {
                $name = $value;
            } elseif ($field === 'n') {
                $separator = strrpos($value, ':');
                if ($separator === false || $separator === 0) {
                    continue;
                }
                $socketPort = substr($value, $separator + 1);
                if (!ctype_digit($socketPort) || (int) $socketPort !== $port) {
                    continue;
                }
                $listeners[] = new PortListener(substr($value, 0, $separator), $port, $pid, $name);
            }
        }

        return $listeners;
    }

    /** Binds the address the way Go does and reports whether the port is taken. */
    private static function bindRefused(string $address, int $port): bool
    {
        if (!function_exists('socket_create')) {
            return false;
        }
        $socket = socket_create(str_contains($address, ':') ? AF_INET6 : AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            return false;
        }
        if (str_contains($address, ':')) {
            socket_set_option($socket, IPPROTO_IPV6, IPV6_V6ONLY, 0);
        }
        socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
        $refused = !@socket_bind($socket, $address, $port) && socket_last_error($socket) === SOCKET_EADDRINUSE;
        socket_close($socket);

        return $refused;
    }
}
