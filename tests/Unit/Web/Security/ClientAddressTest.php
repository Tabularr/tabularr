<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\ClientAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The single most security-critical piece of the auth gate.
 *
 * "Authentication Required: Disabled for Local Addresses" is exactly as trustworthy
 * as this class. Believe a forged `X-Forwarded-For` and anyone on the internet skips
 * the login page by sending one header; ignore a legitimate one and putting any
 * reverse proxy in front makes every request look local, which disables
 * authentication for everybody.
 *
 * Every test here is one of those two failures.
 */
final class ClientAddressTest extends TestCase
{
    /** The attack: a public client claiming to be on the loopback interface. */
    public function testAForgedForwardedHeaderFromAnUntrustedPeerIsIgnored(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1'],
            [],
        );

        self::assertSame('203.0.113.9', $address->ip);
        self::assertFalse($address->isLocal(), 'A spoofed X-Forwarded-For must never make a remote client look local.');
    }

    /** Same attack, aimed at an RFC1918 address instead of loopback. */
    public function testAForgedPrivateForwardedHeaderIsIgnored(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '192.168.1.50'],
            [],
        );

        self::assertFalse($address->isLocal());
    }

    /**
     * Even with a trusted-proxy list configured, a peer that is NOT one of them gets
     * no say. Otherwise configuring one proxy would trust the whole world.
     */
    public function testForwardedHeaderIsIgnoredWhenThePeerIsNotATrustedProxy(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '10.0.0.5'],
            ['192.168.1.10/32'],
        );

        self::assertSame('203.0.113.9', $address->ip);
    }

    /** @return iterable<string, array{string, string}> */
    public static function forwardedHeaders(): iterable
    {
        yield 'X-Forwarded-For' => ['HTTP_X_FORWARDED_FOR', '203.0.113.9'];
        yield 'X-Real-IP'       => ['HTTP_X_REAL_IP', '203.0.113.9'];
        yield 'Forwarded'       => ['HTTP_FORWARDED', 'for=203.0.113.9'];
    }

    /**
     * A LAN peer that relays for somebody without being a trusted proxy is not local.
     *
     * It is a proxy nobody listed, or a LAN client forging the header. Either way its own
     * address says nothing about where the request began.
     */
    #[DataProvider('forwardedHeaders')]
    public function testARelayedRequestFromAnUntrustedLanPeerIsNotLocal(string $header, string $value): void
    {
        $address = ClientAddress::fromGlobals(['REMOTE_ADDR' => '192.168.1.20', $header => $value], []);

        self::assertSame('192.168.1.20', $address->ip, 'The header is still not believed.');
        self::assertTrue($address->forwardedByUntrustedPeer);
        self::assertFalse($address->isLocal());
        self::assertFalse($address->isInside(['192.168.1.0/24']));
    }

    /** The same holds with a trusted-proxy list that does not name the peer. */
    public function testAPeerOutsideTheTrustedListIsFlagged(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '192.168.1.20', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1'],
            ['10.0.0.0/8'],
        );

        self::assertTrue($address->forwardedByUntrustedPeer);
        self::assertFalse($address->isLocal());
    }

    /** A blank header claims no address, so it marks nothing. */
    public function testABlankForwardedHeaderIsNotARelay(): void
    {
        $address = ClientAddress::fromGlobals(['REMOTE_ADDR' => '192.168.1.20', 'HTTP_X_FORWARDED_FOR' => "  \t "], []);

        self::assertFalse($address->forwardedByUntrustedPeer);
        self::assertTrue($address->isLocal());
    }

    /** A trusted proxy's header is read, and the request is not flagged. */
    public function testATrustedProxyIsNotFlagged(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '192.168.1.10', 'HTTP_X_FORWARDED_FOR' => '192.168.1.20'],
            ['192.168.1.10/32'],
        );

        self::assertFalse($address->forwardedByUntrustedPeer);
        self::assertTrue($address->isLocal());
    }

    /** `isInside()` matches the resolved address against the given blocks. */
    public function testIsInsideMatchesTheGivenBlocks(): void
    {
        $tailscale = ClientAddress::fromGlobals(['REMOTE_ADDR' => '100.101.102.103'], []);

        self::assertFalse($tailscale->isLocal());
        self::assertTrue($tailscale->isInside(['100.64.0.0/10']));
        self::assertFalse($tailscale->isInside([]));
        self::assertFalse(ClientAddress::fromGlobals([], [])->isInside(['0.0.0.0/0']), 'No address is inside nothing.');
    }

    /** The legitimate case: a configured proxy reporting its real client. */
    public function testForwardedHeaderIsHonoredFromATrustedProxy(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '192.168.1.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'],
            ['192.168.1.0/24'],
        );

        self::assertSame('203.0.113.9', $address->ip);
        self::assertSame('192.168.1.10', $address->peerIp);
        self::assertFalse($address->isLocal(), 'The real client is public even though the proxy is not.');
    }

    /**
     * A chain is read right-to-left, skipping hops that are themselves trusted. The
     * left-hand entries are the ones a client can invent by sending its own header,
     * so the right-most untrusted hop is the closest thing to the truth available.
     */
    public function testTheRightmostUntrustedHopWins(): void
    {
        $address = ClientAddress::fromGlobals(
            [
                'REMOTE_ADDR'          => '192.168.1.10',
                // The client forged "1.1.1.1"; the two proxies appended the truth.
                'HTTP_X_FORWARDED_FOR' => '1.1.1.1, 203.0.113.9, 192.168.1.11',
            ],
            ['192.168.1.0/24'],
        );

        self::assertSame('203.0.113.9', $address->ip);
    }

    /**
     * An EMPTY `X-Forwarded-For` is "no chain", not "a chain of nothing".
     *
     * nginx's `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;` emits the
     * header unconditionally, and a proxy in front of it that sends nothing leaves a
     * blank (or whitespace) value behind. Reading that as a present-but-unresolvable
     * chain blinds the `X-Real-IP` fallback the very same proxy sets, and every request
     * through it collapses to the proxy's own address. Which under "Disabled for Local
     * Addresses" is the address that skips the login page.
     *
     * Kills `ClientAddress.php:128:UnwrapTrim`.
     */
    public function testAWhitespaceOnlyForwardedForFallsThroughToXRealIp(): void
    {
        $address = ClientAddress::fromGlobals(
            [
                'REMOTE_ADDR'          => '192.168.1.10',
                'HTTP_X_FORWARDED_FOR' => "  \t ",
                'HTTP_X_REAL_IP'       => '198.51.100.1',
            ],
            ['192.168.1.0/24'],
        );

        self::assertSame('198.51.100.1', $address->ip);
    }

    /**
     * A chain that is all proxies does not let `X-Real-IP` nominate a client, and an
     * `X-Real-IP` naming a visitor beside it makes the visitor unreadable rather than the peer.
     *
     * The counterpart to {@see testFallsBackToThePeerWhenTheWholeChainIsTrusted()}, with
     * the header that test leaves out.
     */
    public function testAFullyTrustedChainDoesNotFallThroughToXRealIp(): void
    {
        $address = ClientAddress::fromGlobals(
            [
                'REMOTE_ADDR'          => '192.168.1.10',
                'HTTP_X_FORWARDED_FOR' => '192.168.1.11, 192.168.1.12',
                'HTTP_X_REAL_IP'       => '203.0.113.9',
            ],
            ['192.168.1.0/24'],
        );

        self::assertSame('192.168.1.10', $address->ip, 'The peer stays the address the throttle counts.');
        self::assertTrue($address->forwardedAddressUnreadable);
        self::assertFalse($address->isLocal());
    }

    /** `X-Real-IP` names the visitor alone, and beside a chain it has to name the same one. */
    public function testXRealIpIsTheVisitorOnlyWhenNoForwardedForIsPresent(): void
    {
        $agreeing = ClientAddress::fromGlobals(
            [
                'REMOTE_ADDR'          => '192.168.1.10',
                'HTTP_X_FORWARDED_FOR' => '10.0.0.5, 203.0.113.9',
                'HTTP_X_REAL_IP'       => '203.0.113.9',
            ],
            ['192.168.1.0/24'],
        );
        self::assertSame('203.0.113.9', $agreeing->ip);
        self::assertFalse($agreeing->forwardedAddressUnreadable);

        $disagreeing = ClientAddress::fromGlobals(
            [
                'REMOTE_ADDR'          => '192.168.1.10',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
                'HTTP_X_REAL_IP'       => '198.51.100.1',
            ],
            ['192.168.1.0/24'],
        );
        self::assertTrue($disagreeing->forwardedAddressUnreadable);
        self::assertSame('192.168.1.10', $disagreeing->ip);

        $realIpOnly = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '192.168.1.10', 'HTTP_X_REAL_IP' => '198.51.100.1'],
            ['192.168.1.0/24'],
        );
        self::assertSame('198.51.100.1', $realIpOnly->ip);
    }

    /**
     * When every hop in the chain is a trusted proxy there is no client address to
     * report, so the peer stands. Never a blank that some later `=== ''` treats
     * as "unknown, let them in".
     */
    public function testFallsBackToThePeerWhenTheWholeChainIsTrusted(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '192.168.1.10', 'HTTP_X_FORWARDED_FOR' => '192.168.1.11, 192.168.1.12'],
            ['192.168.1.0/24'],
        );

        self::assertSame('192.168.1.10', $address->ip);
    }

    /** @return list<array{string, bool}> */
    public static function localityProvider(): array
    {
        return [
            ['127.0.0.1', true],
            ['127.1.2.3', true],
            ['10.0.0.1', true],
            ['172.16.0.1', true],
            ['172.31.255.255', true],
            ['192.168.1.4', true],
            ['169.254.10.1', true],
            ['::1', true],
            ['fe80::1', true],
            ['fd12:3456::1', true],
            // IPv4-mapped IPv6 must be classified by its IPv4 rules.
            ['::ffff:192.168.1.4', true],
            ['::ffff:8.8.8.8', false],
            // Just outside the RFC1918 blocks. The classic off-by-one.
            ['172.15.255.255', false],
            ['172.32.0.1', false],
            ['192.169.1.1', false],
            ['11.0.0.1', false],
            ['8.8.8.8', false],
            ['203.0.113.9', false],
            // Carrier-grade NAT is the ISP's network, not the operator's LAN.
            ['100.64.0.1', false],
            ['2001:4860:4860::8888', false],
        ];
    }

    #[DataProvider('localityProvider')]
    public function testLocalityClassification(string $ip, bool $expectedLocal): void
    {
        $address = ClientAddress::fromGlobals(['REMOTE_ADDR' => $ip], []);

        self::assertSame($expectedLocal, $address->isLocal(), $ip . ' locality');
    }

    /**
     * An address we cannot parse is not local. The caller is deciding whether to skip
     * authentication, so "I could not tell" has to mean no.
     */
    public function testAnUnparseableAddressIsNotLocal(): void
    {
        foreach (['', 'not-an-ip', '999.999.999.999', 'localhost'] as $garbage) {
            $address = ClientAddress::fromGlobals(['REMOTE_ADDR' => $garbage], []);
            self::assertFalse($address->isLocal(), sprintf('"%s" must not read as local.', $garbage));
        }
    }

    public function testAMissingRemoteAddrIsNotLocal(): void
    {
        $address = ClientAddress::fromGlobals([], []);

        self::assertSame('', $address->ip);
        self::assertFalse($address->isLocal());
        self::assertSame('unknown', $address->forLog());
    }

    /** Hops arrive as `ip:port` from some proxies; a bare IPv6 must survive intact. */
    public function testPortSuffixesAreStrippedWithoutBreakingIpv6(): void
    {
        $ipv4 = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '192.168.1.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9:51234'],
            ['192.168.1.0/24'],
        );
        self::assertSame('203.0.113.9', $ipv4->ip);

        $ipv6 = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '192.168.1.10', 'HTTP_X_FORWARDED_FOR' => '2001:db8::1'],
            ['192.168.1.0/24'],
        );
        self::assertSame('2001:db8::1', $ipv6->ip);

        $bracketed = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '192.168.1.10', 'HTTP_X_FORWARDED_FOR' => '[2001:db8::1]:443'],
            ['192.168.1.0/24'],
        );
        self::assertSame('2001:db8::1', $bracketed->ip);
    }

    /** A malformed trusted-proxy entry must not widen trust. */
    public function testAMalformedTrustedProxyEntryDoesNotMatch(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1'],
            ['not-a-cidr', '10.0.0.0/999', ''],
        );

        self::assertSame('203.0.113.9', $address->ip, 'Garbage in trusted_proxies must never trust the peer.');
    }

    /**
     * "SAME MACHINE" IS NARROWER THAN "LOCAL", AND THE DIFFERENCE IS A WHOLE LAN.
     *
     * `isSameMachine()` is what lets the row context menu offer a plain browser tab the three
     * desktop actions. Play this in your own player, Open with, show it in the file manager.
     * which `DesktopOpenController` performs by starting a program on the SERVER. That is only
     * ever sensible when the browser is the server: a LAN address is a different computer, and
     * a click there would open a video player on a screen in another room, with no way for the
     * person who clicked to see it happen or stop it.
     *
     * So every RFC1918 address that `isLocal()` correctly admits has to be refused here.
     */
    public function testSameMachineIsLoopbackOnlyAndNotMerelyLocal(): void
    {
        foreach (['127.0.0.1', '127.0.0.53', '::1'] as $loopback) {
            $address = ClientAddress::fromGlobals(['REMOTE_ADDR' => $loopback], []);
            self::assertTrue($address->isSameMachine(), $loopback . ' is this machine.');
        }

        foreach (['192.168.1.50', '10.0.0.4', '172.16.5.5', 'fe80::1', '203.0.113.9', ''] as $elsewhere) {
            $address = ClientAddress::fromGlobals(['REMOTE_ADDR' => $elsewhere], []);
            self::assertFalse(
                $address->isSameMachine(),
                ($elsewhere === '' ? '(no address)' : $elsewhere) . ' is another computer.',
            );
        }

        // And the LAN ones really are `isLocal()`. Otherwise this test would be passing for
        // the wrong reason and would go on passing if the two were collapsed into one.
        self::assertTrue(
            ClientAddress::fromGlobals(['REMOTE_ADDR' => '192.168.1.50'], [])->isLocal(),
            'A LAN address is local, which is exactly why isSameMachine() has to be separate.',
        );
    }

    /**
     * THE REVERSE-PROXY CASE, which is the one that would hand the menu to the internet.
     *
     * A proxy on this same host makes every request arrive from 127.0.0.1. Read off the PEER
     * that would say "same machine" for every visitor on earth; read off the resolved client
     * Which is what this does. A remote visitor arriving through a trusted proxy correctly
     * reads as remote.
     */
    public function testAProxyOnThisHostDoesNotMakeEveryVisitorLookLikeThisMachine(): void
    {
        $remote = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'],
            ['127.0.0.0/8'],
        );

        self::assertSame('127.0.0.1', $remote->peerIp, 'The proxy really is on this host.');
        self::assertFalse(
            $remote->isSameMachine(),
            'A visitor forwarded by a local proxy is not sitting at this computer.',
        );

        // The genuine local browser still is, through the same proxy: it has no forwarded
        // header of its own beyond the loopback address the proxy reports for it.
        $local = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1'],
            ['127.0.0.0/8'],
        );

        self::assertTrue($local->isSameMachine());
    }

    /**
     * With no Trusted Proxies, a loopback peer that sends a forwarded header is a proxy
     * nobody listed relaying someone else, so it is not this machine either.
     */
    public function testAnUnlistedProxyOnThisHostIsNotThisMachine(): void
    {
        $relayed = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'],
            [],
        );

        self::assertTrue($relayed->forwardedByUntrustedPeer);
        self::assertFalse($relayed->isSameMachine());
        self::assertTrue(ClientAddress::fromGlobals(['REMOTE_ADDR' => '127.0.0.1'], [])->isSameMachine());
    }

    /** @return iterable<string, array{string, string}> */
    public static function forwardedForValues(): iterable
    {
        yield 'plain' => ['for=203.0.113.9', '203.0.113.9'];
        yield 'with proto and by' => ['for=203.0.113.9;proto=https;by=192.168.1.10', '203.0.113.9'];
        yield 'quoted with a port' => ['for="203.0.113.9:47011"', '203.0.113.9'];
        yield 'bracketed IPv6 with a port' => ['for="[2001:db8:cafe::17]:4711"', '2001:db8:cafe::17'];
        yield 'key in capitals' => ['For=203.0.113.9', '203.0.113.9'];
        yield 'forged left-hand element' => ['for=10.0.0.5, for=203.0.113.9', '203.0.113.9'];
        yield 'trusted hop on the right' => ['for=203.0.113.9, for=192.168.1.11', '203.0.113.9'];
        yield 'local visitor' => ['for=192.168.1.20', '192.168.1.20'];
    }

    /** A trusted proxy that sends only RFC 7239 `Forwarded` names its visitor with `for=`. */
    #[DataProvider('forwardedForValues')]
    public function testATrustedProxysForwardedHeaderNamesTheVisitor(string $header, string $expected): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '192.168.1.10', 'HTTP_FORWARDED' => $header],
            ['192.168.1.10/32', '192.168.1.11/32'],
        );

        self::assertSame($expected, $address->ip);
        self::assertSame('192.168.1.10', $address->peerIp);
        self::assertFalse($address->forwardedAddressUnreadable);
    }

    /** A visitor from outside behind a `Forwarded`-only proxy on this host is not local. */
    public function testAnOutsideVisitorBehindAForwardedOnlyProxyIsNotLocal(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_FORWARDED' => 'for=203.0.113.50;proto=http'],
            ['127.0.0.1/32'],
        );

        self::assertSame('203.0.113.50', $address->ip);
        self::assertFalse($address->isLocal());
        self::assertFalse($address->isSameMachine());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function unreadableForwards(): iterable
    {
        yield 'for=unknown' => [['HTTP_FORWARDED' => 'for=unknown']];
        yield 'obfuscated identifier' => [['HTTP_FORWARDED' => 'for=_hidden']];
        yield 'element without for' => [['HTTP_FORWARDED' => 'proto=https;by=192.168.1.10']];
        yield 'unreadable hop on the right' => [['HTTP_FORWARDED' => 'for=192.168.1.20, for=unknown']];
        yield 'garbage in X-Forwarded-For' => [['HTTP_X_FORWARDED_FOR' => '192.168.1.20, unknown']];
        yield 'empty X-Forwarded-For hop' => [['HTTP_X_FORWARDED_FOR' => '192.168.1.20,']];
        yield 'garbage X-Real-IP' => [['HTTP_X_REAL_IP' => 'unknown']];
        yield 'two headers naming different visitors' => [[
            'HTTP_X_FORWARDED_FOR' => '192.168.1.20',
            'HTTP_FORWARDED'       => 'for=203.0.113.9',
        ]];
        yield 'one header naming no visitor beside one that does' => [[
            'HTTP_X_FORWARDED_FOR' => '192.168.1.11',
            'HTTP_FORWARDED'       => 'for=203.0.113.9',
        ]];
        yield 'a LAN address forged through a proxy that sets X-Real-IP alone' => [[
            'HTTP_X_FORWARDED_FOR' => '192.168.1.20',
            'HTTP_X_REAL_IP'       => '203.0.113.9',
        ]];
        yield 'a trusted address forged through a proxy that sets X-Real-IP alone' => [[
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
            'HTTP_X_REAL_IP'       => '203.0.113.9',
        ]];
        yield 'a forged Forwarded through a proxy that sets X-Real-IP alone' => [[
            'HTTP_FORWARDED' => 'for=192.168.1.20',
            'HTTP_X_REAL_IP' => '203.0.113.9:5000',
        ]];
        yield 'garbage X-Real-IP beside X-Forwarded-For' => [[
            'HTTP_X_FORWARDED_FOR' => '192.168.1.20',
            'HTTP_X_REAL_IP'       => 'unknown',
        ]];
    }

    /** An inner proxy writes the outer proxy's address in `X-Real-IP`, which names no visitor. */
    public function testAnXRealIpNamingATrustedProxyLeavesTheChainsVisitor(): void
    {
        $address = ClientAddress::fromGlobals(
            [
                'REMOTE_ADDR'          => '127.0.0.1',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 192.168.1.11',
                'HTTP_X_REAL_IP'       => '192.168.1.11',
            ],
            ['127.0.0.1/32', '192.168.1.11/32'],
        );

        self::assertSame('203.0.113.9', $address->ip);
        self::assertFalse($address->forwardedAddressUnreadable);
    }

    /**
     * A trusted proxy's request whose visitor cannot be read is not local, and keeps the
     * peer as its address so the sign-in throttle still has something to count.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('unreadableForwards')]
    public function testATrustedProxysUnreadableForwardIsNotLocal(array $headers): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '127.0.0.1', ...$headers],
            ['127.0.0.1/32', '192.168.1.11/32'],
        );

        self::assertTrue($address->forwardedAddressUnreadable);
        self::assertSame('127.0.0.1', $address->ip);
        self::assertFalse($address->forwardedByUntrustedPeer);
        self::assertFalse($address->isLocal());
        self::assertFalse($address->isSameMachine());
        self::assertFalse($address->isInside(['127.0.0.0/8']));
    }

    /** Two headers that name the same visitor are read as one. */
    public function testTwoHeadersThatAgreeNameTheirVisitor(): void
    {
        $address = ClientAddress::fromGlobals(
            [
                'REMOTE_ADDR'          => '127.0.0.1',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
                'HTTP_FORWARDED'       => 'for="203.0.113.9:5000";proto=https',
            ],
            ['127.0.0.1/32'],
        );

        self::assertSame('203.0.113.9', $address->ip);
        self::assertFalse($address->forwardedAddressUnreadable);
    }

    /** A blank `Forwarded` beside a readable `X-Forwarded-For` is no second header. */
    public function testABlankForwardedHeaderIsNotASecondHeader(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '192.168.1.20', 'HTTP_FORWARDED' => '  '],
            ['127.0.0.1/32'],
        );

        self::assertSame('192.168.1.20', $address->ip);
        self::assertTrue($address->isLocal());
    }

    /** A quoted comma belongs to its value and does not start a new element. */
    public function testAQuotedCommaDoesNotSplitAnElement(): void
    {
        $address = ClientAddress::fromGlobals(
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_FORWARDED' => 'for=203.0.113.9;host="a,b"'],
            ['127.0.0.1/32'],
        );

        self::assertSame('203.0.113.9', $address->ip);
    }
}
