<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\IpHelperPortSocketTable;
use PHPUnit\Framework\TestCase;

final class IpHelperPortSocketTableTest extends TestCase
{
    private const int AF_INET = 2;

    private const int AF_INET6 = 23;

    /** A port as the table stores it, in network byte order in the low 16 bits. */
    private static function stored(int $port): int
    {
        return (($port & 0xFF) << 8) | (($port >> 8) & 0xFF);
    }

    private static function v4(int $state, string $local, int $localPort, string $remote, int $remotePort, int $pid): string
    {
        return pack('V', $state) . (string) inet_pton($local) . pack('V', self::stored($localPort)) . (string) inet_pton($remote) . pack('VV', self::stored($remotePort), $pid);
    }

    private static function v6(int $state, string $local, int $localPort, string $remote, int $remotePort, int $pid): string
    {
        return (string) inet_pton($local) . pack('VV', 0, self::stored($localPort)) . (string) inet_pton($remote) . pack('VVVV', 0, self::stored($remotePort), $state, $pid);
    }

    public function testListenersAndEstablishedConnectionsOnThePortAreReadWithTheirProcesses(): void
    {
        $rows = [
            self::v4(2, '127.0.0.1', 7676, '0.0.0.0', 0, 4100),
            self::v4(5, '127.0.0.1', 7676, '127.0.0.1', 50000, 4100),
            self::v4(5, '127.0.0.1', 50000, '127.0.0.1', 7676, 5200),
            self::v4(11, '127.0.0.1', 7676, '127.0.0.1', 50001, 0),
            self::v4(2, '0.0.0.0', 445, '0.0.0.0', 0, 4),
        ];
        $table = pack('V', count($rows)) . implode('', $rows) . str_repeat("\0", 64);

        $sockets = IpHelperPortSocketTable::rows($table, self::AF_INET, 7676);

        self::assertCount(2, $sockets);
        self::assertTrue($sockets[0]->listening);
        self::assertSame(['127.0.0.1', 7676, 4100], [$sockets[0]->localAddress, $sockets[0]->localPort, $sockets[0]->owner]);
        self::assertFalse($sockets[1]->listening);
        self::assertSame(['127.0.0.1', 50000, 4100], [$sockets[1]->remoteAddress, $sockets[1]->remotePort, $sockets[1]->owner]);
    }

    public function testAnIpv6RowCarriesItsAddressesStateAndProcess(): void
    {
        $rows = [
            self::v6(2, '::', 7676, '::', 0, 4100),
            self::v6(5, '::ffff:127.0.0.1', 7676, '::ffff:127.0.0.1', 50002, 6300),
        ];
        $table = pack('V', count($rows)) . implode('', $rows);

        $sockets = IpHelperPortSocketTable::rows($table, self::AF_INET6, 7676);

        self::assertSame(['::', true, 4100], [$sockets[0]->localAddress, $sockets[0]->listening, $sockets[0]->owner]);
        self::assertSame(['::ffff:127.0.0.1', 50002, 6300], [$sockets[1]->remoteAddress, $sockets[1]->remotePort, $sockets[1]->owner]);
    }

    public function testARowCountPastTheBytesReadsOnlyTheWholeRows(): void
    {
        $table = pack('V', 1000) . self::v4(2, '127.0.0.1', 7676, '0.0.0.0', 0, 4100);

        self::assertCount(1, IpHelperPortSocketTable::rows($table, self::AF_INET, 7676));
    }

    /** `S-1-5-80-...` as Windows stores it: revision, count, authority, then little-endian sub-authorities. */
    private static function sid(int ...$subAuthorities): string
    {
        return chr(1) . chr(min(255, count($subAuthorities))) . "\0\0\0\0\0\x05" . pack('V*', ...$subAuthorities);
    }

    public function testOnlyAServiceIdentityReadsAsOne(): void
    {
        self::assertTrue(IpHelperPortSocketTable::isServiceSid(self::sid(80, 1, 2, 3, 4, 5)));
        self::assertFalse(IpHelperPortSocketTable::isServiceSid(self::sid(20)));
        self::assertFalse(IpHelperPortSocketTable::isServiceSid(self::sid(21, 1, 2, 3, 1001)));
        self::assertFalse(IpHelperPortSocketTable::isServiceSid(''));
    }

    public function testTheServerIsTheSameUserCarryingEveryServiceIdentityOfThisProcess(): void
    {
        $networkService = self::sid(20);
        $tabularr = self::sid(80, 1, 2, 3, 4, 5);
        $dnscache = self::sid(80, 9, 8, 7, 6, 5);
        $user = self::sid(21, 1, 2, 3, 1001);
        $service = ['user' => $networkService, 'services' => [$tabularr]];

        self::assertTrue(IpHelperPortSocketTable::sameServer($service, ['user' => $networkService, 'services' => [$tabularr]]));
        self::assertFalse(IpHelperPortSocketTable::sameServer($service, ['user' => $networkService, 'services' => [$dnscache]]));
        self::assertFalse(IpHelperPortSocketTable::sameServer($service, ['user' => $user, 'services' => [$tabularr]]));
        self::assertTrue(IpHelperPortSocketTable::sameServer(['user' => $user, 'services' => []], ['user' => $user, 'services' => []]));
        self::assertFalse(IpHelperPortSocketTable::sameServer(['user' => '', 'services' => []], ['user' => '', 'services' => []]));
    }
}
