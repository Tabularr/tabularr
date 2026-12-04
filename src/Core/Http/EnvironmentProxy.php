<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Net\IpRange;

/**
 * Whether a proxy from the server's environment carries a request, and where it would go.
 *
 * libcurl reads `http_proxy`, `https_proxy`, `all_proxy` and `no_proxy` from the process
 * environment, and a request it sends through a proxy connects to the proxy's address. The
 * address the destination hook sees is then the proxy's, so the request's own host is looked
 * up here and judged instead. The rules follow libcurl 8's: `http_proxy` only in lower case,
 * every other name in either case, an empty value counts as unset, and a value is read as it
 * stands, spaces included.
 *
 * Every rule here errs one way. A request libcurl might send through the proxy counts as
 * proxied, because judging a direct request on its host's addresses refuses more and lets
 * nothing through, while missing a proxied one judges only the proxy.
 */
final class EnvironmentProxy
{
    /** The variables libcurl reads, in the order it reads them. */
    private const array NAMES = ['http_proxy', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'];

    /** libcurl 7.86.0, the first to read `no_proxy` by the rules {@see excluded()} follows. */
    private const int LIBCURL_NO_PROXY_RULES = 0x075600;

    /**
     * @param array<string, string> $environment the proxy variables, by name
     * @param \Closure(string): list<string> $lookUp the addresses a host name resolves to
     */
    public function __construct(
        private readonly array    $environment,
        private readonly \Closure $lookUp,
    ) {}

    /**
     * The proxy variables of this process, with names resolved through the system resolver.
     *
     * A libcurl older than 7.86 splits `no_proxy` by other rules and reads no address block,
     * so under one `no_proxy` is left out and every request counts as proxied.
     */
    public static function ofThisProcess(): self
    {
        $version = curl_version();
        $readsNoProxy = is_array($version) && $version['version_number'] >= self::LIBCURL_NO_PROXY_RULES;
        $environment = [];
        foreach (self::NAMES as $name) {
            if (!$readsNoProxy && strcasecmp($name, 'no_proxy') === 0) {
                continue;
            }
            // The process environment itself, which is what libcurl reads, not the SAPI's copy.
            $value = getenv($name, true);
            if (is_string($value) && $value !== '') {
                $environment[$name] = $value;
            }
        }

        return new self($environment, self::resolve(...));
    }

    /** Whether libcurl sends a request for `$url` through a proxy from the environment. */
    public function carries(string $url): bool
    {
        $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));
        $host = self::hostOf($url);
        if ($scheme === '' || $host === '') {
            return false;
        }

        $named = $scheme === 'http'
            ? $this->value('http_proxy')
            : $this->value($scheme . '_proxy', strtoupper($scheme) . '_PROXY');
        if ($named === '' && $this->value('all_proxy', 'ALL_PROXY') === '') {
            return false;
        }

        return !$this->excluded((string) parse_url($url, PHP_URL_HOST));
    }

    /**
     * The addresses the host of `$url` resolves to on this computer, each in
     * {@see IpRange::normalize()} form. An address literal is its own answer.
     *
     * @return list<string>
     */
    public function addressesOf(string $url): array
    {
        $host = self::hostOf($url);
        if ($host === '') {
            return [];
        }

        $literal = IpRange::normalize($host);

        return $literal !== null ? [$literal] : ($this->lookUp)($host);
    }

    /** The host of a URL in lower case, with no IPv6 brackets and no trailing dot. */
    private static function hostOf(string $url): string
    {
        return rtrim(strtolower(trim((string) (parse_url($url, PHP_URL_HOST) ?? ''), '[]')), '.');
    }

    /**
     * Whether `no_proxy` names `$host`, the host as a URL writes it, as libcurl 8 reads it.
     *
     * Only a value of exactly `*` names every host. The value is read entry by entry, and an
     * entry is followed by spaces or tabs and then a comma. The first entry with no comma
     * after it is the last one read, so a list split by spaces alone names its first entry.
     */
    private function excluded(string $host): bool
    {
        $noProxy = $this->value('no_proxy', 'NO_PROXY');
        if ($noProxy === '') {
            return false;
        }
        if ($noProxy === '*') {
            return true;
        }

        $length = strlen($noProxy);
        $at = 0;
        while ($at < $length) {
            $at += strspn($noProxy, " \t", $at);
            $entry = substr($noProxy, $at, strcspn($noProxy, " \t,", $at));
            $at += strlen($entry);
            if ($entry !== '' && self::names($entry, $host)) {
                return true;
            }

            $at += strspn($noProxy, " \t", $at);
            if ($at >= $length || $noProxy[$at] !== ',') {
                return false;
            }
            $at += strspn($noProxy, ',', $at);
        }

        return false;
    }

    /**
     * Whether one `no_proxy` entry names `$host`, as libcurl 8 decides it.
     *
     * An IPv6 host in brackets is named by an IPv6 address or block, a dotted IPv4 host by an
     * IPv4 address or block, and nothing else, so an IPv4 entry never names an IPv4-mapped
     * host. A host name is named by an entry it equals or ends with after a dot, ignoring
     * case, one trailing dot on each and one leading dot on the entry.
     */
    private static function names(string $entry, string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $address = self::ipv6Bytes(substr($host, 1, -1));

            return $address !== null && self::inBlock($address, $entry, 128, self::ipv6Bytes(...));
        }

        $address = self::ipv4Bytes($host);
        if ($address !== null) {
            return self::inBlock($address, $entry, 32, self::ipv4Bytes(...));
        }

        $name = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
        if (str_ends_with($entry, '.')) {
            $entry = substr($entry, 0, -1);
        }
        if (str_starts_with($entry, '.')) {
            $entry = substr($entry, 1);
        }

        $tail = strlen($name) - strlen($entry);
        if ($tail === 0) {
            return strcasecmp($entry, $name) === 0;
        }

        return $tail > 0 && $name[$tail - 1] === '.' && strcasecmp(substr($name, $tail), $entry) === 0;
    }

    /**
     * Whether an entry, an address with an optional `/bits`, covers `$address`.
     *
     * Bits of 0 or none mean the address alone, and more bits than the family has name
     * nothing, as libcurl's CIDR match reads them.
     *
     * @param \Closure(string): ?string $parse the entry's address in the host's family, as bytes
     */
    private static function inBlock(string $address, string $entry, int $width, \Closure $parse): bool
    {
        $slash = strpos($entry, '/');
        $bits = $slash === false ? 0 : (int) substr($entry, $slash + 1);
        $network = $parse($slash === false ? $entry : substr($entry, 0, $slash));
        if ($network === null || $bits < 0 || $bits > $width) {
            return false;
        }

        $bits = $bits === 0 ? $width : $bits;
        $whole = intdiv($bits, 8);
        $rest = $bits % 8;
        if (strncmp($address, $network, $whole) !== 0) {
            return false;
        }

        return $rest === 0 || ((ord($address[$whole]) ^ ord($network[$whole])) & (0xff << (8 - $rest)) & 0xff) === 0;
    }

    /** The four bytes of a dotted IPv4 address with no leading zeros, or null. */
    private static function ipv4Bytes(string $text): ?string
    {
        if (preg_match('/^(?:(?:0|[1-9]\d{0,2})\.){3}(?:0|[1-9]\d{0,2})$/D', $text) !== 1) {
            return null;
        }

        $octets = array_map(intval(...), explode('.', $text));
        foreach ($octets as $octet) {
            if ($octet > 255) {
                return null;
            }
        }

        return pack('C4', ...$octets);
    }

    /** The sixteen bytes of an IPv6 address, or null. */
    private static function ipv6Bytes(string $text): ?string
    {
        $bytes = str_contains($text, ':') ? inet_pton($text) : false;

        return is_string($bytes) && strlen($bytes) === 16 ? $bytes : null;
    }

    /** The first of the named variables that is set, or an empty string. */
    private function value(string ...$names): string
    {
        foreach ($names as $name) {
            $value = $this->environment[$name] ?? '';
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * The IPv4 and IPv6 addresses a name resolves to, or an empty list when it resolves to none.
     *
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        $addresses = gethostbynamel($host);
        $found = is_array($addresses) ? $addresses : [];

        // A failed lookup raises a warning, which here only means the name has no IPv6 address.
        set_error_handler(static fn(): bool => true);
        try {
            $records = dns_get_record($host, DNS_AAAA);
        } finally {
            restore_error_handler();
        }

        foreach (is_array($records) ? $records : [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $found[] = $record['ipv6'];
            }
        }

        $normalized = array_filter(array_map(IpRange::normalize(...), $found), static fn(?string $a): bool => $a !== null);

        return array_values(array_unique($normalized));
    }
}
