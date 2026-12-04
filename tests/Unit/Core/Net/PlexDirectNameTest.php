<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\PlexDirectName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A `plex.direct` name gives up the IPv4 address its first label spells, and any other name
 * gives up nothing, with no lookup either way.
 */
final class PlexDirectNameTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function names(): iterable
    {
        yield 'a LAN address' => ['192-168-1-30.0123456789abcdef0123456789abcdef.plex.direct', '192.168.1.30'];
        yield 'upper case' => ['192-168-1-30.ABC.PLEX.DIRECT', '192.168.1.30'];
        yield 'a trailing dot' => ['10-0-0-5.abc.plex.direct.', '10.0.0.5'];
        yield 'two trailing dots' => ['10-0-0-5.abc.plex.direct..', null];
        yield 'a trailing newline' => ["10-0-0-5.abc.plex.direct
", null];
        yield 'a trailing dot and newline' => ["10-0-0-5.abc.plex.direct.
", null];
        yield 'an IPv6 address' => ['2001-db8--1.abc.plex.direct', null];
        yield 'a port' => ['10-0-0-5.abc.plex.direct:32400', null];
        yield 'an octet past 255' => ['192-168-1-300.abc.plex.direct', null];
        yield 'a leading zero' => ['192-168-001-30.abc.plex.direct', null];
        yield 'three octets' => ['192-168-1.abc.plex.direct', null];
        yield 'no server id' => ['192-168-1-30.plex.direct', null];
        yield 'two labels before the id' => ['x.192-168-1-30.abc.plex.direct', null];
        yield 'another domain' => ['192-168-1-30.abc.plex.direct.example', null];
        yield 'a plain name' => ['plex.lan', null];
        yield 'an address literal' => ['192.168.1.30', null];
    }

    #[DataProvider('names')]
    public function testAddressOfReadsOnlyAPlexDirectName(string $host, ?string $expected): void
    {
        self::assertSame($expected, PlexDirectName::addressOf($host));
    }

    public function testAddressNamedByReadsALiteralOrAPlexDirectName(): void
    {
        self::assertSame('192.168.1.30', PlexDirectName::addressNamedBy('192.168.1.30'));
        self::assertSame('192.168.1.30', PlexDirectName::addressNamedBy('[::ffff:192.168.1.30]'));
        self::assertSame('192.168.1.30', PlexDirectName::addressNamedBy('192-168-1-30.abc.plex.direct'));
        self::assertNull(PlexDirectName::addressNamedBy('plex.lan'));
    }
}
