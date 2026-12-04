<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * Linux's TCP socket table, read from `/proc/net/tcp` and `/proc/net/tcp6`, with each socket's uid.
 *
 * The Server runs as the `tabularr` user under systemd, or as one account in a container or a
 * development checkout, and every process of it runs as that one account. So an owner is the
 * Server when it is this process's own uid or the package's `tabularr` user. Root is trusted
 * too, as Docker's proxy for a published port is, because root can replace the Server anyway.
 *
 * The tables are namespace-local, which is what is wanted: inside a container they list the
 * container's own sockets.
 */
final readonly class ProcPortSocketTable implements PortSocketTable
{
    /** The account the Linux package's unit runs the Server as. See `deploy/linux/tabularr.service`. */
    private const string SERVER_USER = 'tabularr';

    /** The TCP state Linux writes for a listening socket. */
    private const string STATE_LISTEN = '0A';

    /** The TCP state Linux writes for an established connection. */
    private const string STATE_ESTABLISHED = '01';

    public function __construct(
        private string $procRoot = '/proc',
        private string $passwdFile = '/etc/passwd',
    ) {}

    public function onPort(int $port): ?array
    {
        $sockets = [];
        foreach (['/net/tcp', '/net/tcp6'] as $name) {
            $path = $this->procRoot . $name;
            // A kernel without IPv6 has no tcp6 and no socket on it. A table that exists and
            // cannot be read would hide its sockets, so the whole answer is withheld.
            if (!file_exists($path)) {
                continue;
            }
            $text = @file_get_contents($path);
            if (!is_string($text)) {
                return null;
            }
            foreach (self::rows($text, $port) as $socket) {
                $sockets[] = $socket;
            }
        }

        return $sockets;
    }

    public function isServer(int $owner): bool
    {
        if ($owner < 0) {
            return false;
        }

        return $owner === 0 || $owner === $this->ownUid() || $owner === $this->serverUserUid();
    }

    /**
     * The listeners and established connections on `$port` in one table's text.
     *
     * @return list<PortSocket>
     */
    public static function rows(string $text, int $port): array
    {
        $sockets = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            if (count($fields) < 8 || !str_ends_with($fields[0], ':')) {
                continue;
            }
            [$localAddress, $localPort] = self::address($fields[1]);
            if ($localPort !== $port) {
                continue;
            }
            $state = strtoupper($fields[3]);
            if ($state !== self::STATE_LISTEN && $state !== self::STATE_ESTABLISHED) {
                continue;
            }
            [$remoteAddress, $remotePort] = self::address($fields[2]);
            if (!ctype_digit($fields[7])) {
                continue;
            }
            $sockets[] = new PortSocket($state === self::STATE_LISTEN, $localAddress, $localPort, $remoteAddress, $remotePort, (int) $fields[7]);
        }

        return $sockets;
    }

    /**
     * An `ADDRESS:PORT` field as text and a number.
     *
     * The kernel writes each 32-bit word of the address in host byte order, so on x86 and ARM
     * `0100007F` is 127.0.0.1. The port is written big-endian.
     *
     * @return array{0: string, 1: int}
     */
    private static function address(string $field): array
    {
        $colon = strrpos($field, ':');
        if ($colon === false) {
            return ['', -1];
        }
        $hex = substr($field, 0, $colon);
        $port = hexdec(substr($field, $colon + 1));
        $bytes = '';
        foreach (str_split($hex, 8) as $word) {
            $packed = @hex2bin($word);
            if (!is_string($packed) || strlen($packed) !== 4) {
                return ['', -1];
            }
            $bytes .= strrev($packed);
        }
        $text = strlen($bytes) === 4 || strlen($bytes) === 16 ? inet_ntop($bytes) : false;

        return [is_string($text) ? $text : '', is_int($port) ? $port : -1];
    }

    /** This process's effective uid, from `/proc/self/status`, or -1 when it cannot be read. */
    private function ownUid(): int
    {
        $status = @file_get_contents($this->procRoot . '/self/status');
        if (is_string($status) && preg_match('/^Uid:\s+\d+\s+(\d+)/m', $status, $match) === 1) {
            return (int) $match[1];
        }

        return -1;
    }

    /** The uid of the package's Server user, or -1 when this machine has none. */
    private function serverUserUid(): int
    {
        $passwd = @file_get_contents($this->passwdFile);
        if (is_string($passwd) && preg_match('/^' . self::SERVER_USER . ':[^:]*:(\d+):/m', $passwd, $match) === 1) {
            return (int) $match[1];
        }

        return -1;
    }
}
