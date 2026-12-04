<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Net\IpRange;
use App\Core\Utils\Cast;

/**
 * The address a request came from, and whether it counts as local.
 *
 * "Disabled for Local Addresses" is only as trustworthy as this class, and the two
 * simple answers fail in opposite directions.
 *
 *  - Believing `X-Forwarded-For` unconditionally lets anyone send
 *    `X-Forwarded-For: 127.0.0.1` and skip authentication. The header is
 *    attacker-controlled, a hint from the network rather than evidence.
 *  - Ignoring it entirely means that the day a reverse proxy is put in front, whether
 *    nginx, Traefik or a Cloudflare tunnel, every request arrives from `127.0.0.1`,
 *    every request looks local, and authentication switches itself off for the whole
 *    internet.
 *
 * So `REMOTE_ADDR` is the only address believed by default. A forwarded header is
 * consulted only when the peer itself is inside a configured `security_trusted_proxies`
 * block, and the result is then the right-most hop that is not itself a trusted proxy,
 * because a client can forge the left-hand entries by sending its own
 * `X-Forwarded-For`. `X-Forwarded-For` and the RFC 7239 `Forwarded` header's `for=` are
 * both read, and a trusted proxy whose forwarded address cannot be read, or whose two
 * headers name different clients, is never local. A peer outside that list that sends a
 * forwarded header anyway is never local, so a proxy nobody listed refuses outside
 * visitors rather than serving them as the proxy's own address.
 *
 * {@see fromGlobals()} constructs it from globals, and every field is explicit in the
 * constructor so tests never touch `$_SERVER`. Reading `$_SERVER` here follows
 * `WebKernel::isHttpsRequest()`, because {@see \App\Web\Http\Request} carries headers
 * and body rather than server params.
 */
final readonly class ClientAddress
{
    /** The forwarded headers whose presence on an untrusted peer marks a request as relayed. */
    private const array FORWARDED_HEADERS = ['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED'];

    /** What {@see resolveForwarded()} returns for a forwarded address that cannot be read. */
    private const string UNREADABLE = '';

    public function __construct(
        /** The resolved client IP, or '' when it could not be determined. */
        public string $ip,
        /** The direct peer, before any forwarded-header resolution. */
        public string $peerIp,
        /**
         * Whether a peer outside `security_trusted_proxies` sent a forwarded header. Such a
         * peer is a proxy nobody listed, or a client forging the header, so the request is
         * not local whatever the peer's own address is.
         */
        public bool   $forwardedByUntrustedPeer = false,
        /**
         * Whether the peer is the container runtime's relay, which every visitor arrives
         * through. It stays local for Network Access and never skips a password.
         * {@see RelayedVisitors} decides it.
         */
        public bool   $relayedByRuntime = false,
        /**
         * Whether a trusted proxy forwarded the request without an address that can be read,
         * such as `for=unknown`, or with two headers that name different clients. The request
         * is not local, and {@see $ip} stays the peer so the sign-in throttle still counts it.
         */
        public bool   $forwardedAddressUnreadable = false,
    ) {}

    /**
     * Resolve the client address from the current request's server parameters.
     *
     * @param array<string, mixed> $server Defaults to `$_SERVER`.
     * @param list<string> $trustedProxies CIDR blocks whose forwarded headers are believed.
     */
    public static function fromGlobals(array $server, array $trustedProxies): self
    {
        $peer = IpRange::normalize(Cast::toString($server['REMOTE_ADDR'] ?? '')) ?? '';
        if ($peer === '' || $trustedProxies === [] || !IpRange::matchesAny($peer, $trustedProxies)) {
            return new self($peer, $peer, self::carriesForwardedHeader($server));
        }

        $forwarded = self::resolveForwarded($server, $trustedProxies);
        if ($forwarded === self::UNREADABLE) {
            return new self($peer, $peer, forwardedAddressUnreadable: true);
        }

        return new self($forwarded ?? $peer, $peer);
    }

    /**
     * Whether the client is on the local network.
     *
     * An unresolvable address is not local, and neither is a request relayed by an
     * untrusted peer. Where the answer decides whether authentication may be skipped, an
     * unknown answer has to mean no.
     */
    public function isLocal(): bool
    {
        return $this->resolved() && IpRange::isLocal($this->ip);
    }

    /**
     * Whether the client is inside one of the given CIDR blocks, on the terms of
     * {@see isLocal()}. {@see NetworkAccessGuard} asks it of `security_allowed_networks`.
     *
     * @param list<string> $blocks
     */
    public function isInside(array $blocks): bool
    {
        return $this->resolved() && IpRange::matchesAny($this->ip, $blocks);
    }

    /**
     * Whether the browser making this request is on the machine the app runs on.
     *
     * The desktop shell can hand a file to the user's own player, their "Open with"
     * chooser and their file manager, because the window and the server are the same
     * computer. A browser tab pointed at this machine's app is in the same position, and
     * this is how it says so. context-menu.css keys those three items on
     * `is-desktop-shell`, which only TabularrShell.exe sets, so the class on `<html>`
     * decides what is offered and the server re-asks this before acting on any of them.
     *
     * It is loopback and not {@see isLocal()}. That one is the LAN, and a LAN address is a
     * different computer, so offering it "play this in your default player" would start a
     * player on the server in a session nobody is looking at. Loopback is the one address
     * that cannot be anywhere else.
     *
     * It reads {@see $ip} rather than {@see $peerIp}, which is what makes a reverse proxy
     * safe. With `security_trusted_proxies` configured, a proxy on this host resolves to
     * the real client's address, so a remote visitor arriving through it reads as remote.
     * With no proxies configured the two are the same value, and a forwarded header from
     * that loopback peer means a proxy nobody listed relayed someone else, so it is never
     * this machine, as {@see isLocal()} says. The residual case is a relay on this host
     * that adds no header, which docs/SECURITY.md "Known residual gaps" names.
     */
    public function isSameMachine(): bool
    {
        return $this->resolved() && IpRange::isLoopbackAddress($this->ip);
    }

    /**
     * Whether {@see $ip} is the address the request came from, on the terms of {@see isLocal()}:
     * neither a peer outside `security_trusted_proxies` that forwarded it nor a trusted proxy whose
     * forwarded address cannot be read. The Tabularr Metadata Provider asks it before it gives a request
     * the allowance of the Plex connection at that address.
     */
    public function isKnown(): bool
    {
        return $this->resolved();
    }

    /** Whether {@see $ip} names the visitor, which every locality answer needs before it says yes. */
    private function resolved(): bool
    {
        return !$this->forwardedByUntrustedPeer && !$this->forwardedAddressUnreadable && $this->ip !== '';
    }

    /** A never-empty label for log lines. */
    public function forLog(): string
    {
        return $this->ip !== '' ? $this->ip : 'unknown';
    }

    /**
     * Whether the request carries a non-blank `X-Forwarded-For`, `X-Real-IP` or `Forwarded`.
     *
     * @param array<string, mixed> $server
     */
    private static function carriesForwardedHeader(array $server): bool
    {
        foreach (self::FORWARDED_HEADERS as $header) {
            if (trim(Cast::toString($server[$header] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The client a trusted proxy names, null when its headers name none, or
     * {@see UNREADABLE}.
     *
     * `X-Forwarded-For` and `Forwarded` are each walked right to left to the first hop that
     * is not a trusted proxy. When both are sent they must agree, because a proxy that sets
     * one passes a client's forged copy of the other through. `X-Real-IP` is the client only
     * when neither is sent. Sent beside them, it must agree with them too, unless it names a
     * trusted proxy, as an inner proxy writes the outer one's address.
     *
     * @param array<string, mixed> $server
     * @param list<string> $trustedProxies
     */
    private static function resolveForwarded(array $server, array $trustedProxies): ?string
    {
        $client = self::resolveForwardedChains($server, $trustedProxies);
        $realIp = trim(Cast::toString($server['HTTP_X_REAL_IP'] ?? ''));
        if ($client === self::UNREADABLE || $realIp === '' || !self::sendsForwardedChain($server)) {
            return $client;
        }

        $named = IpRange::normalize(self::stripPort($realIp));
        if ($named === null) {
            return self::UNREADABLE;
        }

        return $named === $client || IpRange::matchesAny($named, $trustedProxies) ? $client : self::UNREADABLE;
    }

    /**
     * Whether the request carries a non-blank `X-Forwarded-For` or `Forwarded`.
     *
     * @param array<string, mixed> $server
     */
    private static function sendsForwardedChain(array $server): bool
    {
        return trim(Cast::toString($server['HTTP_X_FORWARDED_FOR'] ?? '')) !== ''
            || trim(Cast::toString($server['HTTP_FORWARDED'] ?? '')) !== '';
    }

    /**
     * The client `X-Forwarded-For` and `Forwarded` name, or `X-Real-IP` when neither is sent.
     *
     * @param array<string, mixed> $server
     * @param list<string> $trustedProxies
     */
    private static function resolveForwardedChains(array $server, array $trustedProxies): ?string
    {
        $chains = [];
        $forwardedFor = trim(Cast::toString($server['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwardedFor !== '') {
            $chains[] = array_map(self::stripPort(...), explode(',', $forwardedFor));
        }
        $forwarded = trim(Cast::toString($server['HTTP_FORWARDED'] ?? ''));
        if ($forwarded !== '') {
            $chains[] = self::forwardedForHops($forwarded);
        }

        if ($chains === []) {
            $realIp = trim(Cast::toString($server['HTTP_X_REAL_IP'] ?? ''));
            if ($realIp === '') {
                return null;
            }

            return IpRange::normalize(self::stripPort($realIp)) ?? self::UNREADABLE;
        }

        $clients = array_map(
            static fn(array $hops): ?string => self::rightmostUntrustedHop($hops, $trustedProxies),
            $chains,
        );
        if (count($clients) === 2 && $clients[0] !== $clients[1]) {
            return self::UNREADABLE;
        }

        return $clients[0];
    }

    /**
     * The right-most hop that is not a trusted proxy, null when every hop is one, or
     * {@see UNREADABLE} when a hop met on the way is not an address.
     *
     * @param list<string> $hops
     * @param list<string> $trustedProxies
     */
    private static function rightmostUntrustedHop(array $hops, array $trustedProxies): ?string
    {
        foreach (array_reverse($hops) as $hop) {
            $normalized = IpRange::normalize($hop);
            if ($normalized === null) {
                return self::UNREADABLE;
            }
            if (!IpRange::matchesAny($normalized, $trustedProxies)) {
                return $normalized;
            }
        }

        return null;
    }

    /**
     * The `for=` value of each element of an RFC 7239 `Forwarded` header, in order.
     *
     * An element without `for=` gives an empty hop, which reads as unreadable. A quoted
     * value loses its quotes and its port, so `for="[2001:db8::17]:4711"` gives the address.
     *
     * @return list<string>
     */
    private static function forwardedForHops(string $header): array
    {
        $hops = [];
        foreach (self::splitOutsideQuotes($header, ',') as $element) {
            $hop = '';
            foreach (self::splitOutsideQuotes($element, ';') as $pair) {
                $equals = strpos($pair, '=');
                if ($equals === false || strtolower(trim(substr($pair, 0, $equals))) !== 'for') {
                    continue;
                }
                $hop = self::stripPort(trim(trim(substr($pair, $equals + 1)), '"'));
            }
            $hops[] = $hop;
        }

        return $hops;
    }

    /**
     * Splits a header value on a separator that is not inside a quoted string.
     *
     * @return list<string>
     */
    private static function splitOutsideQuotes(string $value, string $separator): array
    {
        $parts = [];
        $current = '';
        $quoted = false;
        foreach (str_split($value) as $character) {
            if ($character === '"') {
                $quoted = !$quoted;
            }
            if ($character === $separator && !$quoted) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $character;
        }
        $parts[] = $current;

        return $parts;
    }

    /**
     * Drops a `:port` suffix from an `ip:port` hop. It applies only to IPv4-shaped and
     * bracketed IPv6 entries, because a bare `::1` is all colons and survives intact.
     */
    private static function stripPort(string $hop): string
    {
        $trimmed = trim($hop);
        if ($trimmed === '') {
            return '';
        }

        if (str_starts_with($trimmed, '[')) {
            $close = strpos($trimmed, ']');
            return $close === false ? $trimmed : substr($trimmed, 0, $close + 1);
        }

        if (substr_count($trimmed, ':') !== 1) {
            return $trimmed;
        }

        return substr($trimmed, 0, (int) strpos($trimmed, ':'));
    }
}
