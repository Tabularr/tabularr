<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;

/**
 * The {@see PortListenerTable} for Windows, through {@see IpHelperTcpListeners} or `netstat`, and
 * `tasklist` for the image names.
 *
 * The iphlpapi table is asked first and `netstat` only where FFI cannot answer, because
 * `netstat` prints a table without its listeners and exits 0 when the table changes while
 * it reads it. A `netstat` answer with no listening row at all is therefore a failure, never
 * a free port. A read that lost only some listeners cannot be told from a true one.
 * `tasklist` is the pid to image-name lookup {@see \App\Core\Utils\ProcessUtils} already
 * relies on.
 *
 * Only `netstat` reports a socket that is bound and not listening, which blocks the
 * server's bind as a listener does. With `$asksForBoundSockets`, an iphlpapi read that
 * finds no listener on the port is followed by `netstat -q` reads for such a row. Those
 * reads can only miss a row, never invent one, so a failed or misread one is taken as no
 * bound socket.
 *
 * `netstat -p TCP` lists IPv4 alone, and a socket on `[::]` refuses the server as one on
 * `0.0.0.0` does, so IPv6 is a read of its own.
 */
final class WindowsPortListenerTable implements PortListenerTable
{
    public function __construct(
        private readonly CommandOutputReader $reader,
        private readonly IpHelperTcpListeners $ipHelper,
        private readonly bool $asksForBoundSockets = false,
        private readonly ProcessImagePath $paths = new ProcessImagePath(),
    ) {}

    /**
     * @return Result<list<PortListener>>
     */
    public function listenersOn(int $port): Result
    {
        $found = $this->ipHelper->onPort($port);
        if ($found === null) {
            $found = $this->readNetstat($port);
            if ($found instanceof Result) {
                return $found;
            }
        } elseif ($found === [] && $this->asksForBoundSockets) {
            $found = $this->boundSocketsOn($port);
        }

        // One tasklist per distinct pid rather than per row. A server bound to both stacks
        // shows up as two rows, `0.0.0.0:7676` and `[::]:7676`, owned by the same process,
        // so a per-row loop spawns the lookup twice for one answer, on the install path
        // where every process spawn is latency an operator watches. The map is local rather
        // than an instance property, because this class stays free of the per-instance
        // caches NoInstanceConfigCacheRule prevents.
        $namesByPid = [];
        $pathsByPid = [];
        $listeners = [];
        foreach ($found as $listener) {
            if (!array_key_exists($listener->pid, $namesByPid)) {
                $namesByPid[$listener->pid] = $this->imageName($listener->pid);
                $pathsByPid[$listener->pid] = $this->paths->of($listener->pid);
            }
            $listeners[] = new PortListener(
                $listener->address,
                $listener->port,
                $listener->pid,
                $namesByPid[$listener->pid],
                $pathsByPid[$listener->pid],
            );
        }

        return Result::successWithArray($listeners);
    }

    /**
     * The rows `netstat` reports on `$port`, or the failure that says it could not tell.
     *
     * @return list<PortListener>|Result<list<PortListener>>
     */
    private function readNetstat(int $port): array|Result
    {
        $output = $this->netstat('TCP');
        if ($output->isFailure()) {
            return Result::commandFailure('Could not read the Windows TCP table: ' . $output->getMessage());
        }
        if (!$this->listsAListener($output->getValue())) {
            return Result::commandFailure('Could not read the Windows TCP table: netstat listed no listening socket at all, which a running Windows always has.');
        }

        return $this->parse($output->getValue(), $port) ?: $this->rowsOn('TCPv6', $port);
    }

    /**
     * The sockets `netstat -q` reports on `$port` after iphlpapi found no listener there.
     *
     * @return list<PortListener>
     */
    private function boundSocketsOn(int $port): array
    {
        return $this->rowsOn('TCP', $port) ?: $this->rowsOn('TCPv6', $port);
    }

    /**
     * The rows `netstat` lists on `$port` in one address family. A failed read, or one that changed
     * under `netstat`, answers none. A Windows without IPv6 lists no IPv6 row at all.
     *
     * @return list<PortListener>
     */
    private function rowsOn(string $protocol, int $port): array
    {
        $output = $this->netstat($protocol);

        return $output->isFailure() ? [] : $this->parse($output->getValue(), $port);
    }

    /** @return Result<string> */
    private function netstat(string $protocol): Result
    {
        return $this->reader->read(CommandLine::create('netstat')->with('-q', '-ano', '-p', $protocol));
    }

    /**
     * Whether `netstat` output holds at least one listening socket, on any port.
     *
     * A table that changes while `netstat` reads it comes back with no rows, or with its
     * bound rows and no listening row, and exits 0 either way. Beside a host opening and
     * closing connections fast, that was 6 of 28 reads with `-q`. A row on another port is
     * the evidence that the read reached the listeners, because Windows always has some.
     */
    private function listsAListener(string $netstatOutput): bool
    {
        foreach (preg_split('/\R/', $netstatOutput) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            if (count($fields) >= 5 && strcasecmp($fields[0], 'TCP') === 0
                && strcasecmp($fields[3], 'BOUND') !== 0 && $this->isBlockingRow($fields[2], $fields[3])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Picks listening and bound rows for `$port` out of `netstat -q -ano` output.
     *
     * It is public so it can be driven from a captured fixture. The branch that matters is
     * one this machine may not produce on demand, such as an IPv6 listener or a pid-0 system
     * reservation, and a parser tested only against whatever happens to be running is tested
     * against nothing in particular.
     *
     * The state column is localized and the foreign address is not. `netstat` prints its
     * state names in the system language, `LISTENING` on an English Windows and `ABHÖREN` on
     * a German one, so keying on that word alone finds zero listeners on the machines the app
     * is deployed to abroad and reports every port free. A listening TCP socket has no peer,
     * so the foreign-address column reads `0.0.0.0:0` or `[::]:0` and nothing else does. That
     * is the primary test, and the English state name is accepted as a second one.
     *
     * @return list<PortListener> With `processName` not yet resolved.
     */
    public function parse(string $netstatOutput, int $port): array
    {
        $listeners = [];

        foreach (preg_split('/\R/', $netstatOutput) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            // The columns are Proto, Local Address, Foreign Address, State and PID.
            if (count($fields) < 5 || strcasecmp($fields[0], 'TCP') !== 0) {
                continue;
            }

            if (!$this->isBlockingRow($fields[2], $fields[3])) {
                continue;
            }

            $local = $this->splitAddress($fields[1]);
            if ($local === null || $local[1] !== $port) {
                continue;
            }

            if (!ctype_digit($fields[4])) {
                continue;
            }

            $listeners[] = new PortListener($local[0], $local[1], (int) $fields[4]);
        }

        return $listeners;
    }

    /** A row is a listener when it has no peer, which holds in every locale, or says so in English. */
    private function isBlockingRow(string $foreignAddress, string $state): bool
    {
        if (strcasecmp($state, 'LISTENING') === 0 || strcasecmp($state, 'BOUND') === 0) {
            return true;
        }

        $foreign = $this->splitAddress($foreignAddress);

        return $foreign !== null && $foreign[1] === 0;
    }

    /**
     * Splits `0.0.0.0:7676`, `[::]:7676` or `[fe80::1%12]:7676` into an address and a port.
     *
     * It splits at the last colon rather than the first, because an IPv6 literal is full of
     * them. `parse_url()` does not help either, because it returns the host still wrapped in
     * its brackets, which this codebase has hit before.
     *
     * @return array{0: string, 1: int}|null
     */
    private function splitAddress(string $value): ?array
    {
        $separator = strrpos($value, ':');
        if ($separator === false) {
            return null;
        }

        $address = substr($value, 0, $separator);
        $port = substr($value, $separator + 1);
        if ($address === '' || !ctype_digit($port)) {
            return null;
        }

        return [$address, (int) $port];
    }

    /**
     * Resolves a pid to its image name, or `''` when it cannot be resolved.
     *
     * It is best-effort. `tasklist` can be denied by policy, and the process may have exited
     * between the two commands. Neither is a reason to lose the finding, because the pid and
     * the address are what the operator acts on.
     *
     * The failure is rendered rather than swallowed. `''` makes
     * {@see PortListener::program()} say that the name could not be determined rather than
     * give a wrong one. This class has no
     * logger to report to, because it runs before a container exists, as
     * {@see CommandOutputReader} describes, and the user-visible degradation is the report.
     */
    private function imageName(int $pid): string
    {
        if ($pid <= 0) {
            return '';
        }

        $output = $this->reader->read(
            CommandLine::create('tasklist')->with('/FI', 'PID eq ' . $pid, '/FO', 'CSV', '/NH'),
        );
        if ($output->isFailure()) {
            return '';
        }

        // A row reads `"php.exe","28636","Console","1","20,472 K"`, and when nothing
        // matched, an INFO line that is not CSV. A leading quote is the whole test.
        $first = strtok(trim($output->getValue()), "\r\n");
        if (!is_string($first) || !str_starts_with($first, '"')) {
            return '';
        }

        $name = strtok(substr($first, 1), '"');

        return is_string($name) ? $name : '';
    }
}
