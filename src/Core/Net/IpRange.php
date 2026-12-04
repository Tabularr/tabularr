<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * Classifies an IP address and matches it against CIDR blocks.
 *
 * It is the one authority for whether an address is local and whether an address is inside
 * a block. Two callers ask it and have to agree: {@see \App\Web\Security\ClientAddress}
 * decides whether an inbound request skips authentication, and
 * {@see \App\Core\Http\TlsVerificationPolicy} decides whether an outbound HTTPS call relaxes
 * certificate checking. Two subnet tables that disagree would be a security hole, so there
 * is one table here.
 *
 * The class is static and dependency-free with no DI registration, the same shape as
 * {@see \App\Config\SettingsRegistry} and MercureTopics.
 */
final class IpRange
{
    /**
     * The blocks treated as local: loopback, RFC1918 private, link-local and IPv6
     * unique-local.
     *
     * Carrier-grade NAT, 100.64/10, is absent because it is not the operator's own LAN, and
     * trusting an ISP's shared address space would be a hole.
     *
     * @var list<string>
     */
    private const array LOCAL_BLOCKS = [
        '127.0.0.0/8',      // IPv4 loopback
        '10.0.0.0/8',       // RFC1918
        '172.16.0.0/12',    // RFC1918
        '192.168.0.0/16',   // RFC1918
        '169.254.0.0/16',   // IPv4 link-local
        '::1/128',          // IPv6 loopback
        'fe80::/10',        // IPv6 link-local
        'fc00::/7',         // IPv6 unique-local
    ];

    /**
     * The carrier-grade NAT block Tailscale assigns its IPv4 addresses from. It is not in
     * {@see LOCAL_BLOCKS}, so Settings, Security offers it as an allowed network instead.
     * Tailscale's IPv6 range is unique-local and counts already.
     */
    public const string TAILSCALE_BLOCK = '100.64.0.0/10';

    /**
     * The local blocks, for a caller that shows or offers them rather than testing against
     * them. The Trusted Proxies field on Settings, Security fills itself from this list.
     *
     * The blocks a reverse proxy is trusted from and the blocks {@see isLocal()} exempts are
     * one set. Two sets would let "Disabled for Local Addresses" exempt an address whose
     * forwarded header the app refuses to believe.
     *
     * @return list<string>
     */
    public static function localBlocks(): array
    {
        return self::LOCAL_BLOCKS;
    }

    /**
     * Whether an address is on the local network or is the machine itself.
     *
     * An unparseable address is not local. The caller is deciding whether to skip
     * authentication, so an undetermined answer has to read as "not local".
     */
    public static function isLocal(string $ip): bool
    {
        $normalized = self::normalize($ip);
        if ($normalized === null) {
            return false;
        }

        foreach (self::LOCAL_BLOCKS as $block) {
            if (self::matchesCidr($normalized, $block)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a URL host is the local machine itself, meaning `localhost`, anything in
     * 127.0.0.0/8, or IPv6 `::1`.
     *
     * It is narrower than {@see isLocal()}, because it answers whether a browser on another
     * machine would reach the same thing. A LAN address such as 192.168.x.x would and a
     * loopback address would not, so widening this to isLocal() would collapse a working LAN
     * hub URL into a relative path.
     *
     * It takes a host rather than an address because that is what `parse_url()` returns, and
     * parse_url keeps the brackets on an IPv6 host. The RFC-3986 spelling
     * `http://[::1]:3000/` yields the host `[::1]`, so a check against the literal `'::1'`
     * misses the only correct way to write an IPv6 URL. {@see normalize()} strips the
     * brackets, which is why this lives here rather than at each call site.
     */
    public static function isLoopbackHost(string $host): bool
    {
        $candidate = strtolower(trim($host));
        if ($candidate === '') {
            return false;
        }
        if ($candidate === 'localhost') {
            return true;
        }

        return self::isLoopbackAddress($candidate);
    }

    /**
     * Whether an address is the machine itself, meaning 127.0.0.0/8 or IPv6 `::1`.
     *
     * It is {@see isLoopbackHost()} without the `localhost` name, for a caller holding an
     * address rather than a URL host. {@see \App\Web\Security\ClientAddress::isSameMachine()}
     * asks it of `REMOTE_ADDR` to decide whether the browser is on this machine, which is
     * what lets the app offer to play a file in the user's own player.
     *
     * It is narrower than {@see isLocal()}, because a LAN address is another computer, and a
     * menu item that opens a file on this machine from another computer's browser is an
     * action the user cannot see happen.
     *
     * The loopback blocks are named here and nowhere else, for the same reason
     * {@see LOCAL_BLOCKS} is.
     */
    public static function isLoopbackAddress(string $ip): bool
    {
        $normalized = self::normalize($ip);
        if ($normalized === null) {
            return false;
        }

        return self::matchesCidr($normalized, '127.0.0.0/8')
            || self::matchesCidr($normalized, '::1/128');
    }

    /**
     * Whether an address falls inside any of the given CIDR blocks. A bare address counts as
     * a full-length prefix.
     *
     * @param list<string> $blocks
     */
    public static function matchesAny(string $ip, array $blocks): bool
    {
        $normalized = self::normalize($ip);
        if ($normalized === null) {
            return false;
        }

        foreach ($blocks as $block) {
            if (self::matchesCidr($normalized, $block)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Splits a comma-separated or whitespace-separated CIDR list into clean entries. The raw
     * `security_trusted_proxies` setting has that shape.
     *
     * @return list<string>
     */
    public static function parseList(string $raw): array
    {
        $parts = preg_split('/[\s,]+/', trim($raw));
        if ($parts === false) {
            return [];
        }

        return array_values(array_filter($parts, static fn(string $p): bool => $p !== ''));
    }

    /**
     * The entries of a raw block list that no comparison can match, for save-time validation
     * of `security_trusted_proxies`.
     *
     * {@see matchesCidr()} fails closed on these at request time, so a mistyped block
     * disables the exemption it was meant to grant. Refusing the save is the one moment the
     * mistake is visible.
     *
     * @return list<string>
     */
    public static function invalidBlocks(string $raw): array
    {
        $invalid = [];
        foreach (self::parseList($raw) as $block) {
            if (!self::isValidBlock($block)) {
                $invalid[] = $block;
            }
        }

        return $invalid;
    }

    /**
     * Whether a block covers every address of its family, such as `0.0.0.0/0` or `::/0`.
     *
     * `security_allowed_networks` refuses such a block, because it would serve the whole
     * internet without a password.
     */
    public static function coversEveryAddress(string $block): bool
    {
        $block = trim($block);
        $slash = strpos($block, '/');
        if ($slash === false || !self::isValidBlock($block)) {
            return false;
        }

        return (int) substr($block, $slash + 1) === 0;
    }

    /** Whether one CIDR block or bare address would be usable by {@see matchesCidr()}. */
    private static function isValidBlock(string $block): bool
    {
        $slash = strpos($block, '/');
        $network = $slash === false ? $block : substr($block, 0, $slash);
        $normalized = self::normalize($network);
        if ($normalized === null) {
            return false;
        }
        if ($slash === false) {
            return true;
        }

        $prefixPart = substr($block, $slash + 1);
        if ($prefixPart === '' || !ctype_digit($prefixPart)) {
            return false;
        }

        $binary = inet_pton($normalized);
        if ($binary === false) {
            return false;
        }

        return (int) $prefixPart <= strlen($binary) * 8;
    }

    /**
     * Canonicalizes an address for comparison, and returns null when the input is not an IP.
     *
     * It trims, strips a bracketed IPv6 host such as `[::1]` and any `%zone` suffix, and
     * unwraps IPv4-mapped IPv6 so `::ffff:192.168.1.4` becomes `192.168.1.4`. A mapped
     * address is then classified by the IPv4 rules it belongs to.
     */
    public static function normalize(string $ip): ?string
    {
        $candidate = trim($ip);
        if ($candidate === '') {
            return null;
        }

        if (str_starts_with($candidate, '[')) {
            $close = strpos($candidate, ']');
            if ($close !== false) {
                $candidate = substr($candidate, 1, $close - 1);
            }
        }

        // An IPv6 zone index such as fe80::1%eth0 is not part of the address.
        $percent = strpos($candidate, '%');
        if ($percent !== false) {
            $candidate = substr($candidate, 0, $percent);
        }

        if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        // Unwrap IPv4-mapped/compatible IPv6 so ::ffff:10.0.0.1 is seen as 10.0.0.1.
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $candidate, $matches) === 1
            && filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $matches[1];
        }

        return $candidate;
    }

    /**
     * Matches a normalized address against one CIDR block or bare address.
     *
     * A block the parser cannot understand never matches, so a malformed trusted-proxy entry
     * fails closed rather than widening trust.
     */
    private static function matchesCidr(string $normalizedIp, string $block): bool
    {
        $block = trim($block);
        if ($block === '') {
            return false;
        }

        $slash = strpos($block, '/');
        $network = $slash === false ? $block : substr($block, 0, $slash);
        $normalizedNetwork = self::normalize($network);
        if ($normalizedNetwork === null) {
            return false;
        }

        $ipBinary = inet_pton($normalizedIp);
        $networkBinary = inet_pton($normalizedNetwork);
        if ($ipBinary === false || $networkBinary === false) {
            return false;
        }

        // Different families never match (an IPv4 address is not inside fc00::/7).
        if (strlen($ipBinary) !== strlen($networkBinary)) {
            return false;
        }

        $maxBits = strlen($ipBinary) * 8;
        if ($slash === false) {
            return $ipBinary === $networkBinary;
        }

        $prefixPart = substr($block, $slash + 1);
        if ($prefixPart === '' || !ctype_digit($prefixPart)) {
            return false;
        }

        $prefixBits = (int) $prefixPart;
        if ($prefixBits < 0 || $prefixBits > $maxBits) {
            return false;
        }
        if ($prefixBits === 0) {
            return true;
        }

        $wholeBytes = intdiv($prefixBits, 8);
        if ($wholeBytes > 0 && substr($ipBinary, 0, $wholeBytes) !== substr($networkBinary, 0, $wholeBytes)) {
            return false;
        }

        $remainingBits = $prefixBits % 8;
        if ($remainingBits === 0) {
            return true;
        }

        $mask = 0xFF << (8 - $remainingBits) & 0xFF;

        return (ord($ipBinary[$wholeBytes]) & $mask) === (ord($networkBinary[$wholeBytes]) & $mask);
    }
}
