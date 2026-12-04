<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Config\Config;
use App\Config\Deployment\ServedPort;
use App\Core\Net\IpRange;
use App\Core\Net\PortHolder;
use App\Core\Net\ThisMachineNames;

/**
 * Decides which addresses an outbound request may connect to.
 *
 * Two rules hold, and they are fixed in code with no setting. Every request is refused at a
 * link-local, cloud metadata, unspecified, multicast or broadcast address. A request is also
 * refused at this app's own port on any address of this computer, unless the caller is the
 * app calling itself. Loopback and LAN addresses stay reachable, because Servarr, Plex and a
 * notification service on the same host or the LAN are the app's ordinary setup.
 *
 * The check runs on the address cURL connected to, through `CURLOPT_PREREQFUNCTION`, so it
 * holds after name resolution, on every redirect hop and against a name that rebinds. A URL
 * whose host is an address literal is also judged before anything connects. When a proxy
 * from the environment carries the request, the address cURL connected to is the proxy's,
 * so the request's own host is looked up and every address it resolves to is judged too.
 * `docs/SECURITY.md` "Outbound requests" lists what stays reachable.
 *
 * The app calling itself carries its own credential, so on loopback that connection must also
 * reach this Server, which {@see PortHolder} asks of the system.
 */
final class OutboundDestinationPolicy
{
    /**
     * The blocks no request may reach, each with the phrase that names it in a refusal.
     *
     * The metadata addresses come first, so a refusal names the more specific reason.
     *
     * @var array<string, string>
     */
    private const array ALWAYS_REFUSED = [
        '169.254.169.254/32' => 'a cloud metadata address',
        '169.254.170.2/32'   => 'a cloud metadata address',
        '100.100.100.200/32' => 'a cloud metadata address',
        'fd00:ec2::254/128'  => 'a cloud metadata address',
        '169.254.0.0/16'     => 'a link-local address',
        'fe80::/10'          => 'a link-local address',
        '0.0.0.0/8'          => 'an unspecified address',
        '::/128'             => 'an unspecified address',
        '224.0.0.0/4'        => 'a multicast address',
        'ff00::/8'           => 'a multicast address',
        '255.255.255.255/32' => 'a broadcast address',
    ];

    /** The NAT64 prefix whose last 32 bits carry an IPv4 address. */
    private const string NAT64_PREFIX = "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00";

    /** The IPv4-mapped IPv6 prefix. */
    private const string MAPPED_PREFIX = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";

    public function __construct(
        private readonly Config           $config,
        private readonly ThisMachineNames $thisMachine,
        private readonly PortHolder       $portHolder,
    ) {}

    /**
     * Why no request may connect to `$ip`, or null when one may.
     *
     * `$localIp` is the address the connection left from, which equals `$ip` for a connection
     * to this computer that the cached address list has not caught up with.
     */
    public function refusal(string $ip, string $localIp, int $port, bool $mayReachThisApp): ?string
    {
        $address = self::embeddedIpv4(IpRange::normalize($ip) ?? trim($ip));
        $always = self::alwaysRefusedReason($address);
        if ($always !== null) {
            return $always;
        }

        if ($mayReachThisApp || $port !== ServedPort::of($this->config)) {
            return null;
        }

        $local = IpRange::normalize($localIp);
        $isThisComputer = IpRange::isLoopbackAddress($address)
            || ($local !== null && $local === $address)
            || $this->thisMachine->names($address);

        return $isThisComputer
            ? sprintf('Tabularr sends no request to %s port %d, which is its own port on this computer.', $address, $port)
            : null;
    }

    /**
     * Why no request may go to `$url`, judged before anything connects, or null.
     *
     * Only an address literal is judged here. A name is judged once cURL has resolved it and
     * connected, by the hook {@see hook()} returns.
     */
    public function refusalForUrl(string $url, bool $mayReachThisApp): ?string
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $address = IpRange::normalize($host);
        if ($address === null) {
            return null;
        }

        $port = parse_url($url, PHP_URL_PORT);
        $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? 'http'));

        return $this->refusal($address, '', is_int($port) ? $port : ($scheme === 'https' ? 443 : 80), $mayReachThisApp);
    }

    /**
     * Why no request may go through a proxy to `$url`, or null when one may.
     *
     * Every address the host resolves to on this computer is judged, because the proxy may
     * reach any of them. A host that resolves to none cannot be judged, so it is refused.
     */
    public function refusalBehindProxy(string $url, EnvironmentProxy $proxy, bool $mayReachThisApp): ?string
    {
        $addresses = $proxy->addressesOf($url);
        if ($addresses === []) {
            return self::unresolvedBehindProxy($url);
        }

        $port = parse_url($url, PHP_URL_PORT);
        $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? 'http'));
        foreach ($addresses as $address) {
            $refusal = $this->refusal($address, '', is_int($port) ? $port : ($scheme === 'https' ? 443 : 80), $mayReachThisApp);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * The `CURLOPT_PREREQFUNCTION` callback that applies both rules to each connection.
     *
     * A refusal is written into `$refusal`, and the callback aborts the transfer before any
     * request byte is sent. When the app calls itself, a loopback connection goes ahead only
     * while this Server holds the port, because the request carries the app's own credential.
     * Such a request is rare, so the system is asked on each one.
     *
     * @return \Closure(mixed, string, string, int, int): int
     */
    public function hook(bool $mayReachThisApp, ?string &$refusal): \Closure
    {
        return function (mixed $_handle, string $ip, string $localIp, int $port, int $localPort) use ($mayReachThisApp, &$refusal): int {
            $refusal = $this->refusal($ip, $localIp, $port, $mayReachThisApp)
                ?? ($mayReachThisApp ? $this->portHolder->refusal($ip, $port, $localPort) : null);

            return $refusal === null ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT;
        };
    }

    /**
     * The `CURLOPT_PREREQFUNCTION` callback for a raw cURL caller, which applies the first rule.
     *
     * A refusal is written into `$refusal`, as {@see hook()} does. A hop a proxy from the
     * environment carries is also judged on every address its host resolves to. A loopback
     * host is not, because these callers keep loopback off the proxy.
     *
     * @return \Closure(mixed, string, string, int, int): int
     */
    public static function alwaysRefusedHook(?string &$refusal, ?EnvironmentProxy $proxy = null): \Closure
    {
        $proxy ??= EnvironmentProxy::ofThisProcess();

        return static function (mixed $handle, string $ip, string $_localIp, int $_port, int $_localPort) use (&$refusal, $proxy): int {
            $refusal = self::alwaysRefusedReason(self::embeddedIpv4(IpRange::normalize($ip) ?? trim($ip)));
            $url = $handle instanceof \CurlHandle ? (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL) : '';
            if ($refusal === null && !IpRange::isLoopbackHost((string) (parse_url($url, PHP_URL_HOST) ?? '')) && $proxy->carries($url)) {
                $refusal = self::alwaysRefusedBehindProxy($url, $proxy);
            }

            return $refusal === null ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT;
        };
    }

    /** Why no request may go through a proxy to `$url` on any port, or null. */
    private static function alwaysRefusedBehindProxy(string $url, EnvironmentProxy $proxy): ?string
    {
        $addresses = $proxy->addressesOf($url);
        if ($addresses === []) {
            return self::unresolvedBehindProxy($url);
        }

        foreach ($addresses as $address) {
            $reason = self::alwaysRefusedReason(self::embeddedIpv4($address));
            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /** The refusal of a proxied request whose host this computer cannot resolve. */
    private static function unresolvedBehindProxy(string $url): string
    {
        return sprintf(
            'Tabularr sends no request through a proxy to %s, because this computer cannot look up the name to check where it leads.',
            (string) (parse_url($url, PHP_URL_HOST) ?? ''),
        );
    }

    /** Why no request may reach `$address` on any port, or null. */
    private static function alwaysRefusedReason(string $address): ?string
    {
        foreach (self::ALWAYS_REFUSED as $block => $phrase) {
            if (IpRange::matchesAny($address, [$block])) {
                return sprintf('Tabularr sends no request to %s, which is %s.', $address, $phrase);
            }
        }

        return null;
    }

    /**
     * The IPv4 address an IPv4-mapped or NAT64 IPv6 address carries, or the address unchanged.
     *
     * Both forms reach the IPv4 address they carry, so each is judged as that address.
     */
    private static function embeddedIpv4(string $address): string
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $address;
        }

        $binary = inet_pton($address);
        if (!is_string($binary) || strlen($binary) !== 16) {
            return $address;
        }

        $prefix = substr($binary, 0, 12);
        if ($prefix !== self::NAT64_PREFIX && $prefix !== self::MAPPED_PREFIX) {
            return $address;
        }

        $ipv4 = inet_ntop(substr($binary, 12));

        return is_string($ipv4) ? $ipv4 : $address;
    }
}
