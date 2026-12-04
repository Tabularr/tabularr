<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * One socket that holds a port, which answers what prevents another bind.
 *
 * Listening and bound sockets can block the server. An established connection on the same
 * port does not block it.
 *
 * `processName` is best-effort. Resolving a pid to an image name is a second command, in
 * {@see WindowsPortListenerTable}, that policy can deny on a locked-down box, and the pid
 * alone is actionable, so a failed lookup degrades to an empty name rather than losing the
 * finding.
 */
final readonly class PortListener
{
    public function __construct(
        /** The local address the socket is bound to, as the OS reports it (`0.0.0.0`, `::`, `127.0.0.1`). */
        public string $address,
        public int $port,
        /** The owning process id, or 0 when the OS reported none, as Windows does for some system listeners and macOS for another account's. */
        public int $pid,
        /** The image name, such as `frankenphp.exe`, or '' when it could not be resolved. */
        public string $processName = '',
        /** The full path of the program, or '' when the system did not say. See {@see ProcessImagePath}. */
        public string $path = '',
    ) {}

    /**
     * The program that holds the port, as a phrase that follows "It is", by its full path where the
     * system said it.
     *
     * `pid 0` with no name is a real answer on Windows, where the System process and HTTP.sys
     * reserve ports that way, so it is named rather than hidden.
     */
    public function program(): string
    {
        if ($this->pid === 0) {
            return $this->processName !== '' ? $this->processName : 'Windows itself, which reserves the port';
        }

        $name = $this->path !== '' ? $this->path : $this->processName;

        return sprintf('%s (pid %d)', $name !== '' ? $name : 'a program the system does not name', $this->pid);
    }
}
