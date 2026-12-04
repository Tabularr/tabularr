<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * A cURL handle's check that each loopback connection it opens reaches this machine's Server.
 *
 * It runs through `CURLOPT_PREREQFUNCTION`, after the connection is made and before any byte
 * of the request is sent, so a request that carries a signed token never reaches another
 * program on the port. A connection that leaves this computer is not judged here, because
 * the system cannot say who answers it.
 *
 * One handle keeps its connection alive across requests, and a connection judged once keeps
 * its holder, so the system is asked again only when cURL opens a new one. Each handle needs
 * its own instance for that reason.
 */
final class ServerPortCheck
{
    /** The connection last judged to reach the Server, as `local port>address:port`, or null. */
    private ?string $judged = null;

    /**
     * @param \Closure(mixed): bool|null $isNewConnection Whether the handle's transfer opened a
     *        new connection. Null asks cURL, whose count of connects is 0 on a reused one.
     */
    public function __construct(
        private readonly PortHolder $holder,
        private readonly ?\Closure $isNewConnection = null,
    ) {}

    /**
     * The `CURLOPT_PREREQFUNCTION` callback: `$first`, then this check.
     *
     * A refusal is written into `$refusal`, which `$first` writes too, and the transfer is
     * aborted before any request byte is sent.
     *
     * @param \Closure(mixed, string, string, int, int): int $first
     * @return \Closure(mixed, string, string, int, int): int
     */
    public function hook(\Closure $first, ?string &$refusal): \Closure
    {
        return function (mixed $handle, string $ip, string $localIp, int $port, int $localPort) use ($first, &$refusal): int {
            if ($first($handle, $ip, $localIp, $port, $localPort) !== CURL_PREREQFUNC_OK) {
                return CURL_PREREQFUNC_ABORT;
            }
            $refusal = $this->refusal($handle, $ip, $port, $localPort);

            return $refusal === null ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT;
        };
    }

    /** Why nothing may be sent over the connection from `$localPort` to `$ip`:`$port`, or null. */
    public function refusal(mixed $handle, string $ip, int $port, int $localPort): ?string
    {
        if (!IpRange::isLoopbackAddress($ip)) {
            return null;
        }

        $connection = $localPort . '>' . $ip . ':' . $port;
        if ($connection === $this->judged && !$this->isNew($handle)) {
            return null;
        }

        $this->judged = null;
        $refusal = $this->holder->refusal($ip, $port, $localPort);
        if ($refusal === null) {
            $this->judged = $connection;
        }

        return $refusal;
    }

    private function isNew(mixed $handle): bool
    {
        if ($this->isNewConnection !== null) {
            return ($this->isNewConnection)($handle);
        }

        return !$handle instanceof \CurlHandle || curl_getinfo($handle, CURLINFO_NUM_CONNECTS) !== 0;
    }
}
