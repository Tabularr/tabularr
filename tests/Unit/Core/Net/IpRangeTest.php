<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\IpRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Save-time validation of a trusted-proxy list.
 *
 * The request-time comparisons ({@see IpRange::matchesAny()}, {@see IpRange::isLocal()})
 * are exercised end-to-end by ClientAddressTest; this file covers the one entry point
 * that exists purely so the Security page can refuse a typo instead of letting it
 * silently disable the exemption it was meant to grant.
 */
final class IpRangeTest extends TestCase
{
    public function testWellFormedBlocksProduceNoComplaints(): void
    {
        self::assertSame([], IpRange::invalidBlocks(''));
        self::assertSame([], IpRange::invalidBlocks('10.0.0.0/8'));
        self::assertSame([], IpRange::invalidBlocks('192.168.1.1'));
        self::assertSame([], IpRange::invalidBlocks("172.16.0.0/12, 192.168.0.0/16\n::1/128"));
        self::assertSame([], IpRange::invalidBlocks('fe80::/10 2001:db8::1'));
        // /0 is degenerate ("trust everyone") but it IS parseable, and matchesCidr
        // honors it. Validation only refuses what could never match.
        self::assertSame([], IpRange::invalidBlocks('0.0.0.0/0'));
    }

    /** @return array<string, array{string, string}> */
    public static function invalidEntryProvider(): array
    {
        return [
            'not an address at all'         => ['chicken', 'chicken'],
            'hostname, not an IP'           => ['proxy.local', 'proxy.local'],
            'IPv4 prefix too long'          => ['10.0.0.0/33', '10.0.0.0/33'],
            'IPv6 prefix too long'          => ['::1/129', '::1/129'],
            'empty prefix'                  => ['10.0.0.0/', '10.0.0.0/'],
            'non-numeric prefix'            => ['10.0.0.0/x', '10.0.0.0/x'],
            'negative prefix'               => ['10.0.0.0/-1', '10.0.0.0/-1'],
            'octet out of range'            => ['300.0.0.1', '300.0.0.1'],
        ];
    }

    #[DataProvider('invalidEntryProvider')]
    public function testAnUnparseableEntryIsNamedInTheComplaint(string $raw, string $expected): void
    {
        self::assertSame([$expected], IpRange::invalidBlocks($raw));
    }

    /** The good entries stay silent; only the offenders are reported, in input order. */
    public function testAMixedListReportsOnlyTheOffenders(): void
    {
        self::assertSame(
            ['chicken', '10.0.0.0/99'],
            IpRange::invalidBlocks('192.168.0.0/16, chicken, ::1, 10.0.0.0/99'),
        );
    }

    /** @return array<string, array{string, bool}> */
    public static function everyAddressProvider(): array
    {
        return [
            'IPv4 catch-all'              => ['0.0.0.0/0', true],
            'IPv6 catch-all'              => ['::/0', true],
            'any network with prefix 0'   => ['10.1.2.3/0', true],
            'padded with spaces'          => [' 0.0.0.0/0 ', true],
            'the widest real block'       => ['0.0.0.0/1', false],
            'a bare address'              => ['0.0.0.0', false],
            'an unparseable prefix'       => ['0.0.0.0/x', false],
            'the Tailscale block'         => [IpRange::TAILSCALE_BLOCK, false],
        ];
    }

    #[DataProvider('everyAddressProvider')]
    public function testABlockWithPrefixZeroCoversEveryAddress(string $block, bool $expected): void
    {
        self::assertSame($expected, IpRange::coversEveryAddress($block));
    }

    //  isLoopbackHost()

    /**
     * The four Mercure call sites that used to answer this themselves all took a
     * `parse_url(..., PHP_URL_HOST)` result, so the input here is a URL *host*. Which
     * for IPv6 arrives bracketed. Each row is a spelling a user could plausibly put in
     * `MERCURE_HUB_URL`.
     */
    #[DataProvider('loopbackHostProvider')]
    public function testAHostIsClassifiedAsLoopbackOrNot(string $host, bool $expected): void
    {
        self::assertSame($expected, IpRange::isLoopbackHost($host));
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function loopbackHostProvider(): iterable
    {
        yield 'localhost'                  => ['localhost', true];
        yield 'localhost, mixed case'      => ['LOCALHOST', true];
        yield 'localhost with whitespace'  => ["  localhost\t", true];
        yield 'ipv4 loopback'              => ['127.0.0.1', true];
        yield 'the rest of 127/8'          => ['127.1.2.3', true];
        yield 'the top of 127/8'           => ['127.255.255.254', true];
        // parse_url returns the brackets; the bare form only appears for a malformed URL.
        yield 'bracketed ipv6 loopback'    => ['[::1]', true];
        yield 'bare ipv6 loopback'         => ['::1', true];
        yield 'ipv6 loopback, long form'   => ['0:0:0:0:0:0:0:1', true];
        // Unwrapped by normalize() to the IPv4 rules it actually belongs to.
        yield 'ipv4-mapped loopback'       => ['[::ffff:127.0.0.1]', true];

        yield 'empty'                      => ['', false];
        yield 'the unspecified address'    => ['0.0.0.0', false];
        // A LAN host IS reachable from another machine, so it must not collapse to a
        // relative URL the way a loopback host does. This is why isLoopbackHost() is
        // deliberately narrower than isLocal().
        yield 'rfc1918 lan address'        => ['192.168.1.4', false];
        yield 'link-local'                 => ['169.254.1.1', false];
        yield 'public hostname'            => ['mercure.example.com', false];
        // The old prefix test said true for this. It is a registrable domain, not 127/8.
        yield 'hostname starting "127."'   => ['127.example.com', false];
        yield 'adjacent to 127/8'          => ['128.0.0.1', false];
        yield 'just below 127/8'           => ['126.255.255.255', false];
        yield 'routable ipv6'              => ['[2001:db8::1]', false];
        yield 'ipv6 link-local'            => ['[fe80::1]', false];
    }

    /**
     * isLoopbackHost() must stay STRICTLY narrower than isLocal(). They answer
     * different questions. "is this machine?" versus "is this the local network?".
     * and collapsing them would, at the Mercure call sites, rewrite a working LAN hub
     * URL into a same-origin path that only resolves on the server itself.
     */
    public function testEveryLoopbackHostIsAlsoLocalButNotTheOtherWayAround(): void
    {
        $loopbackCount = 0;
        foreach (self::loopbackHostProvider() as [$host, $isLoopback]) {
            if (!$isLoopback) {
                continue;
            }
            $loopbackCount++;
            if (strtolower(trim($host)) === 'localhost') {
                continue; // a name, not an address. IsLocal() takes addresses only
            }
            $normalized = IpRange::normalize($host);
            self::assertIsString($normalized, $host . ' should normalize to an address.');
            self::assertTrue(IpRange::isLocal($normalized), $host . ' is loopback but not local.');
        }
        self::assertGreaterThanOrEqual(8, $loopbackCount, 'The provider stopped yielding loopback hosts.');

        // The converse: a LAN address is local but must NOT be loopback.
        self::assertTrue(IpRange::isLocal('192.168.1.4'));
        self::assertFalse(IpRange::isLoopbackHost('192.168.1.4'));
    }
}
