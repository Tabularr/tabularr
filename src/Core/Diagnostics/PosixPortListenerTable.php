<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\ExecutableSearch;

/**
 * The {@see PortListenerTable} for Linux and its relatives, through `ss -Hltnp`.
 *
 * It uses `ss` rather than `netstat`, which is not installed by default on a modern Debian
 * because it lives in the optional `net-tools` package, and the deployment this app ships to
 * is a Debian package. `lsof` would also do and is equally not guaranteed.
 *
 * Every flag matters. `-H` drops the header so there is no line to skip, `-l` restricts to
 * listening sockets so the kernel does the reasoning the Windows parser has to do about
 * peers, `-t` restricts to TCP, `-n` keeps ports numeric, without which `ss` prints
 * `http-alt` for 8080 and the port column stops being a number, and `-p` adds the owning
 * process, which is the part that needs privilege.
 *
 * A process name comes back only for a socket the caller owns, unless the caller is root.
 * The install path runs as root through a `postinst` and the service runs as its own user,
 * so the common cases are covered. Where they are not, the pid is still reported and the
 * name is empty, as on Windows.
 */
final class PosixPortListenerTable implements PortListenerTable
{
    /** The holder of a socket whose owner `ss` did not name, because another account owns it. */
    private const string UNSEEN_OWNER = "a program this account cannot see, such as another user's";

    public function __construct(
        private readonly CommandOutputReader $reader,
        private readonly ProcessImagePath $paths = new ProcessImagePath(),
    ) {}

    /**
     * @return Result<list<PortListener>>
     */
    public function listenersOn(int $port): Result
    {
        $output = $this->reader->read(CommandLine::create('ss')->with('-Hltnp'));
        if ($output->isFailure()) {
            return Result::commandFailure(
                (new ExecutableSearch())->whyNotExecutable('ss') !== null
                    ? 'ss is not installed'
                    : 'Could not read the TCP listener table: ' . $output->getMessage(),
            );
        }

        $listeners = array_map(
            fn(PortListener $listener): PortListener => new PortListener(
                $listener->address,
                $listener->port,
                $listener->pid,
                $listener->processName,
                $this->paths->of($listener->pid),
            ),
            $this->parse($output->getValue(), $port),
        );

        return Result::successWithArray($listeners);
    }

    /**
     * Picks the rows for `$port` out of `ss -Hltnp` output.
     *
     * A row looks like:
     *
     * ```
     * LISTEN 0 4096 0.0.0.0:7676 0.0.0.0:* users:(("frankenphp",pid=812,fd=9))
     * LISTEN 0 4096    [::1]:631      [::]:*
     * ```
     *
     * It is public for the reason the Windows parser is. The interesting rows, an
     * unprivileged read with no `users:(...)` at all and an IPv6 literal, are not ones a
     * given box can be relied on to produce while the test runs.
     *
     * @return list<PortListener>
     */
    public function parse(string $ssOutput, int $port): array
    {
        $listeners = [];

        foreach (preg_split('/\R/', $ssOutput) ?: [] as $line) {
            // The columns are State, Recv-Q, Send-Q, Local Address:Port, Peer Address:Port
            // and an optional Process, whose name may hold spaces.
            $fields = preg_split('/\s+/', trim($line), 6) ?: [];
            if (count($fields) < 5 || strcasecmp($fields[0], 'LISTEN') !== 0) {
                continue;
            }

            $local = $this->splitAddress($fields[3]);
            if ($local === null || $local[1] !== $port) {
                continue;
            }

            foreach ($this->owners($fields[5] ?? '') as [$name, $pid]) {
                $listeners[] = new PortListener($local[0], $local[1], $pid, $name);
            }
        }

        return $listeners;
    }

    /**
     * Splits `0.0.0.0:7676`, `[::]:7676` or `*:7676` into an address and a port.
     *
     * It takes the last colon rather than the first, as the Windows parser does, and `ss`
     * prints a bare IPv6 literal in brackets for the same reason.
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
     * Pulls each name and pid out of `users:(("frankenphp",pid=812,fd=9))`.
     *
     * A socket a child inherited lists every process holding it, as
     * `users:(("ss",pid=54334,fd=4),("php",pid=54330,fd=4))`, so each one is a holder.
     * The field is absent when `ss` ran without the privilege to see the owning user, which
     * is not an error. The socket is still a real conflict, held by a program this account
     * cannot see, and it is named so, as {@see MacOsPortListenerTable} names one.
     *
     * A program names itself, so a name ends at its pid rather than at a quote, and what a terminal
     * would act on is left out of it.
     *
     * @return non-empty-list<array{0: string, 1: int}>
     */
    private function owners(string $processField): array
    {
        preg_match_all('/\("(.*?)",pid=(\d+)/', $processField, $matches, PREG_SET_ORDER);
        $owners = array_map(
            static fn(array $match): array => [(string) preg_replace('/[^\x20-\x7E\x80-\xFF]|\xC2[\x80-\x9F]/', '', $match[1]), (int) $match[2]],
            $matches,
        );

        return $owners === [] ? [[self::UNSEEN_OWNER, 0]] : $owners;
    }
}
