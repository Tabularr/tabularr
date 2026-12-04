<?php

declare(strict_types=1);

namespace App\Core\Net;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Process\CommandLine;

/**
 * The sockets this account's own processes hold on a port on macOS, read with `lsof`.
 *
 * macOS shows an account only its own processes' sockets: `lsof` lists no other account's, and
 * `netstat` lists none at all from under the ad-hoc signed FrankenPHP of the Homebrew install,
 * as {@see \App\Core\Diagnostics\MacOsPortListenerTable} records. That is enough here, because
 * {@see PortHolder::judge()} needs a listener and the server side of the connection to be found,
 * and a connection another account accepted has no server side among this account's sockets, so
 * it is refused. The Server runs as the signed-in user on both Mac shapes, so every socket this
 * table lists is this account's, and each one's owner is this account's uid.
 */
final readonly class LsofPortSocketTable implements PortSocketTable
{
    /** macOS's own `lsof`, named by its path so that no folder on PATH can stand in for it. */
    private const string LSOF = '/usr/sbin/lsof';

    public function __construct(
        private CommandOutputReader $reader = new CommandOutputReader(),
        private int $ownUid = -1,
    ) {}

    public function onPort(int $port): ?array
    {
        $uid = $this->uid();
        if ($uid < 0) {
            return null;
        }
        // lsof exits 1 when no socket matched, which is an empty table rather than a failure.
        $output = $this->reader->read(
            CommandLine::create(self::LSOF)->with('-nP', '-a', '-u', (string) $uid, '-iTCP:' . $port, '-F', 'pnT'),
            [1],
            SettingsRegistry::PORT_TABLE_READ_LIMIT_SECONDS,
        );
        if ($output->isFailure()) {
            return null;
        }

        return self::rows($output->getValue(), $port, $uid);
    }

    public function isServer(int $owner): bool
    {
        $uid = $this->uid();

        return $uid >= 0 && $owner === $uid;
    }

    /**
     * The listeners and established connections on `$port` in `lsof -F pnT` output, each owned by `$owner`.
     *
     * Each socket is an `n` line, `*:7676` or `127.0.0.1:7676` for a listener and
     * `LOCAL->REMOTE` for a connection, with IPv6 addresses in brackets, followed by its `TST=`
     * state line. A socket whose state never arrives is left out.
     *
     * @return list<PortSocket>
     */
    public static function rows(string $text, int $port, int $owner): array
    {
        $sockets = [];
        $name = null;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $field = substr($line, 0, 1);
            if ($field === 'p' || $field === 'f') {
                $name = null;
                continue;
            }
            if ($field === 'n') {
                $name = substr($line, 1);
                continue;
            }
            if ($name === null || !str_starts_with($line, 'TST=')) {
                continue;
            }
            $state = substr($line, 4);
            $ends = explode('->', $name);
            $name = null;
            [$localAddress, $localPort] = self::address($ends[0]);
            if ($localPort !== $port) {
                continue;
            }
            if ($state === 'LISTEN' && count($ends) === 1) {
                $sockets[] = new PortSocket(true, $localAddress, $localPort, '', -1, $owner);
            } elseif ($state === 'ESTABLISHED' && count($ends) === 2) {
                [$remoteAddress, $remotePort] = self::address($ends[1]);
                $sockets[] = new PortSocket(false, $localAddress, $localPort, $remoteAddress, $remotePort, $owner);
            }
        }

        return $sockets;
    }

    /**
     * An `ADDRESS:PORT` end as `lsof` writes it, with an IPv6 address in brackets and `*` for every address.
     *
     * @return array{0: string, 1: int}
     */
    private static function address(string $end): array
    {
        $colon = strrpos($end, ':');
        if ($colon === false || !ctype_digit(substr($end, $colon + 1))) {
            return ['', -1];
        }
        $address = substr($end, 0, $colon);
        if (str_starts_with($address, '[') && str_ends_with($address, ']')) {
            $address = substr($address, 1, -1);
        }

        return [$address, (int) substr($end, $colon + 1)];
    }

    /** This process's effective uid, or the one the constructor was given. */
    private function uid(): int
    {
        if ($this->ownUid >= 0) {
            return $this->ownUid;
        }

        return function_exists('posix_geteuid') ? posix_geteuid() : -1;
    }
}
