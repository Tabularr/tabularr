<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Config;
use App\Config\Deployment\ServedPort;
use App\Core\Net\IpRange;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\Cast;
use App\Web\Http\Request;

/**
 * Spots a relay on this computer by the address its visitors ask for.
 *
 * A relay such as socat, `ssh -R` or `netsh interface portproxy` connects from loopback and
 * adds no forwarded header, so its visitors read as this computer. A browser on this computer
 * asks for one of its own names or addresses and the port the app serves, while a relay's
 * visitor asks for the relay's name or port. A browser writes the port whenever it is not its
 * scheme's own, 80 or 443, so a Host with no port is this computer's only when the app serves
 * that port, or when it is a loopback name, which the install summary and the desktop shell's
 * health check write. This computer's host name with no port is what a proxy on port 80 of this
 * computer passes, so it counts as a relay. docs/SECURITY.md "Network access" holds the rule.
 */
final readonly class LoopbackRelay
{
    /** The headers a proxy names its visitor in, which put the request under the proxy rules instead. */
    private const array FORWARDED_HEADERS = ['X-Forwarded-For', 'X-Real-IP', 'Forwarded'];

    public function __construct(
        private ThisMachineNames $thisMachine,
        private Config           $config,
        /** Inside a container the host's names and published port cannot be read, so nothing is judged. */
        private bool             $inContainer,
    ) {}

    /**
     * Whether the visitor is on this computer: a loopback visitor whose request shows no relay.
     *
     * This is the one rule for "a browser on this computer". The claim page, the desktop opener,
     * the desktop menu items and the tray activity route all ask it, because loopback alone also
     * admits the visitors a relay on this computer brings in.
     */
    public function isOnThisComputer(Request $request, ClientAddress $client): bool
    {
        return $client->isSameMachine() && $this->foreignHostOf($request, $client) === null;
    }

    /**
     * {@see isOnThisComputer()} for an answer that goes out before the settings can be read.
     *
     * The served port is unknown here, so only a loopback name or address counts as this
     * computer's own, and a relay that a visitor asks for by another host is spotted.
     *
     * @param array<string, mixed> $server
     */
    public static function isOnThisComputerBeforeSettings(array $server): bool
    {
        $host = ThisMachineNames::canonical(self::split(trim(Cast::toString($server['HTTP_HOST'] ?? '')))[0]);

        return ClientAddress::fromGlobals($server, [])->isSameMachine() && ThisMachineNames::isLoopbackName($host);
    }

    /**
     * The host and port a loopback visitor asked for when they are not this computer's own, or null.
     *
     * Only a request from a loopback peer that names no visitor of its own is judged.
     */
    public function foreignHostOf(Request $request, ClientAddress $client): ?string
    {
        if ($this->inContainer || !IpRange::isLoopbackAddress($client->peerIp) || !$client->isSameMachine()) {
            return null;
        }
        foreach (self::FORWARDED_HEADERS as $header) {
            if (trim((string) $request->getHeader($header, '')) !== '') {
                return null;
            }
        }

        $hostHeader = trim((string) $request->getHeader('Host', ''));
        if ($hostHeader === '') {
            return null;
        }

        [$host, $port] = self::split($hostHeader);
        $servedPort = ServedPort::of($this->config);
        $isServedPort = $port === $servedPort
            || ($port === null && (in_array($servedPort, [80, 443], true) || ThisMachineNames::isLoopbackName(ThisMachineNames::canonical($host))));
        if ($isServedPort && $this->isAskedForFromThisComputer($host)) {
            return null;
        }

        return preg_match('/\A[A-Za-z0-9.:\[\]%_-]{1,255}\z/', $hostHeader) === 1 ? $hostHeader : 'an unreadable address';
    }

    /**
     * Whether a browser on this computer reaches the app from loopback under this host.
     *
     * An address is loopback or nothing, because a connection to one of this computer's other
     * addresses comes from that address, so only a relay brings it in from loopback. A name
     * is any of this computer's own, since a host name may resolve to loopback.
     */
    private function isAskedForFromThisComputer(string $host): bool
    {
        $address = IpRange::normalize($host);
        if ($address !== null) {
            return IpRange::isLoopbackAddress($address);
        }

        return $this->thisMachine->names($host);
    }

    /**
     * A Host header as its host and port, with a null port when none is written.
     *
     * @return array{string, int|null}
     */
    private static function split(string $hostHeader): array
    {
        if (str_starts_with($hostHeader, '[')) {
            $close = strpos($hostHeader, ']');
            if ($close === false) {
                return [$hostHeader, null];
            }
            $rest = substr($hostHeader, $close + 1);

            return [substr($hostHeader, 0, $close + 1), str_starts_with($rest, ':') ? self::port(substr($rest, 1)) : null];
        }

        if (substr_count($hostHeader, ':') === 1) {
            [$host, $port] = explode(':', $hostHeader, 2);

            return [$host, self::port($port)];
        }

        return [$hostHeader, null];
    }

    /** A port number, or 0 when the text is not one, which matches no port the app serves. */
    private static function port(string $text): int
    {
        return preg_match('/\A[0-9]{1,5}\z/', $text) === 1 ? (int) $text : 0;
    }
}
