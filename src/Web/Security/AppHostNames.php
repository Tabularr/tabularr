<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Config;
use App\Core\AppAddress;
use App\Core\Net\IpRange;
use App\Core\Net\ThisMachineNames;

/**
 * Whether a request's `Host` names this app.
 *
 * A page under a name that resolves to the app is same-origin with it in a browser, so only the
 * app's own names are served. They are every IP literal, `localhost` and `*.localhost`, this
 * computer's names, the host of Tabularr Address, the names in {@see SETTING}, and any name a listed
 * trusted proxy forwards. docs/SECURITY.md "Host names" holds the rule.
 */
final readonly class AppHostNames
{
    /** The config.json key that lists the extra names, comma-separated. */
    public const string SETTING = 'security_allowed_host_names';

    /** The longest host name DNS allows. */
    private const int MAX_LENGTH = 253;

    public function __construct(
        private ThisMachineNames $thisMachine,
        private Config           $config,
        private AppAddress       $appAddress,
        /** Inside a container the host's names cannot be read, so only the other sources count. */
        private bool             $inContainer,
    ) {}

    /**
     * Whether `$hostHeader` names this app. A request with no `Host` asks for no name, and a
     * request a listed trusted proxy forwards carries the name that proxy answers to.
     */
    public function accepts(string $hostHeader, bool $fromTrustedProxy): bool
    {
        return $this->acceptsUnder($hostHeader, $fromTrustedProxy, $this->allowed());
    }

    /**
     * {@see accepts()} with `$allowed` in place of the saved {@see SETTING}, so a save can ask
     * about a list it has not written yet.
     *
     * @param list<string> $allowed
     */
    public function acceptsUnder(string $hostHeader, bool $fromTrustedProxy, array $allowed): bool
    {
        if (trim($hostHeader) === '' || $fromTrustedProxy) {
            return true;
        }

        $host = self::hostOf($hostHeader);
        if ($host === '') {
            return false;
        }
        if (IpRange::normalize($host) !== null || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }
        if (!$this->inContainer && $this->thisMachine->names($host)) {
            return true;
        }

        return $host === $this->appAddressHost() || in_array($host, $allowed, true);
    }

    /**
     * Whether an `Origin` is this app's own page.
     *
     * Tabularr Address's own scheme, host and port always count, because a proxy that sends its own
     * `Host` leaves that the one way to name the page. Otherwise, when `Host` carries a port, the
     * origin's port must equal it, a missing one read as 80 or 443 by scheme, because another
     * service on the same host is another port. The host is then the request's own, or one of the
     * app's names. An address counts only as loopback or this computer's own, because any web
     * server has an address of its own to serve a page from.
     */
    public function acceptsOrigin(string $scheme, string $originHost, ?int $originPort, string $hostHeader): bool
    {
        $host = self::hostOf($originHost);
        if ($host === '') {
            return false;
        }
        $port = $originPort ?? self::defaultPort($scheme);
        if ($this->isAppAddressOrigin($scheme, $host, $port)) {
            return true;
        }
        $hostPort = self::portOf($hostHeader);
        if ($hostPort !== null && $hostPort !== $port) {
            return false;
        }
        if ($host === self::hostOf($hostHeader)) {
            return true;
        }
        if (IpRange::normalize($host) !== null) {
            return IpRange::isLoopbackAddress($host) || (!$this->inContainer && $this->thisMachine->names($host));
        }

        return $this->acceptsUnder($host, false, $this->allowed());
    }

    /**
     * The names {@see SETTING} lists, in {@see hostOf()} form.
     *
     * @return list<string>
     */
    public function allowed(): array
    {
        return self::parseList($this->config->fileSettingString(self::SETTING));
    }

    /**
     * The host of a `Host` header in the one spelling the lists hold, without its port, or ''
     * when it is not a host name or an address.
     */
    public static function hostOf(string $hostHeader): string
    {
        $hostHeader = trim($hostHeader);
        if (str_starts_with($hostHeader, '[')) {
            $close = strpos($hostHeader, ']');
            $address = $close === false ? null : IpRange::normalize(substr($hostHeader, 1, $close - 1));

            return $address ?? '';
        }
        if (substr_count($hostHeader, ':') === 1) {
            $hostHeader = explode(':', $hostHeader, 2)[0];
        }

        $host = ThisMachineNames::canonical($hostHeader);

        return IpRange::normalize($host) !== null || self::isHostName($host) ? $host : '';
    }

    /** The port a `Host` header names, or null when it names none or names it unreadably. */
    public static function portOf(string $hostHeader): ?int
    {
        $hostHeader = trim($hostHeader);
        if (str_starts_with($hostHeader, '[')) {
            $close = strpos($hostHeader, ']');
            $rest = $close === false ? '' : substr($hostHeader, $close + 1);
            $port = str_starts_with($rest, ':') ? substr($rest, 1) : '';
        } else {
            $port = substr_count($hostHeader, ':') === 1 ? explode(':', $hostHeader, 2)[1] : '';
        }

        return preg_match('/\A\d{1,5}\z/', $port) === 1 && (int) $port <= 65535 ? (int) $port : null;
    }

    /** The port a URL with no port of its own reaches: 443 for `https`, 80 for anything else. */
    public static function defaultPort(string $scheme): int
    {
        return strtolower($scheme) === 'https' ? 443 : 80;
    }

    /**
     * The entries of a comma-separated list, each in {@see hostOf()} form, with any entry that
     * is not a host name dropped.
     *
     * @return list<string>
     */
    public static function parseList(string $raw): array
    {
        $names = [];
        foreach (explode(',', $raw) as $entry) {
            $name = ThisMachineNames::canonical($entry);
            if (self::isHostName($name)) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The entries of a comma-separated list that are not host names, as typed.
     *
     * @return list<string>
     */
    public static function invalidEntries(string $raw): array
    {
        $invalid = [];
        foreach (explode(',', $raw) as $entry) {
            $entry = trim($entry);
            if ($entry !== '' && !self::isHostName(ThisMachineNames::canonical($entry))) {
                $invalid[] = $entry;
            }
        }

        return $invalid;
    }

    /** `$raw` with `$name` added at its end, unless the list holds it already. */
    public static function withName(string $raw, string $name): string
    {
        $names = self::parseList($raw);
        if (!in_array($name, $names, true)) {
            $names[] = $name;
        }

        return implode(', ', $names);
    }

    /** Whether `$host` is a DNS host name: dot-separated labels of letters, digits and hyphens. */
    public static function isHostName(string $host): bool
    {
        if ($host === '' || strlen($host) > self::MAX_LENGTH) {
            return false;
        }

        return preg_match('/\A[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?)*\z/', $host) === 1;
    }

    /** Whether an origin of `$scheme`, `$host` in {@see hostOf()} form and `$port` is Tabularr Address's own. */
    private function isAppAddressOrigin(string $scheme, string $host, int $port): bool
    {
        $base = $this->appAddress->base();
        if ($base === '' || $host !== $this->appAddressHost()) {
            return false;
        }
        $baseScheme = strtolower((string) parse_url($base, PHP_URL_SCHEME));
        $basePort = parse_url($base, PHP_URL_PORT);

        return $baseScheme === strtolower($scheme) && (is_int($basePort) ? $basePort : self::defaultPort($baseScheme)) === $port;
    }

    /** The host of Tabularr Address, or '' when none is set. */
    private function appAddressHost(): string
    {
        $base = $this->appAddress->base();
        if ($base === '') {
            return '';
        }
        $host = parse_url($base, PHP_URL_HOST);

        return is_string($host) ? self::hostOf($host) : '';
    }
}
