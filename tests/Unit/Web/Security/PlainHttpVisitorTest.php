<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\ClientAddress;
use App\Web\Security\PlainHttpVisitor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which requests count as a visitor from outside the local network reached over plain HTTP. */
final class PlainHttpVisitorTest extends TestCase
{
    /** @return iterable<string, array{ClientAddress, bool, list<string>, bool}> */
    public static function cases(): iterable
    {
        yield 'outside over plain HTTP' => [new ClientAddress('203.0.113.9', '203.0.113.9'), false, [], true];
        yield 'outside over HTTPS' => [new ClientAddress('203.0.113.9', '203.0.113.9'), true, [], false];
        yield 'LAN' => [new ClientAddress('192.168.1.20', '192.168.1.20'), false, [], false];
        yield 'loopback' => [new ClientAddress('127.0.0.1', '127.0.0.1'), false, [], false];
        yield 'allowed network' => [new ClientAddress('198.51.100.7', '198.51.100.7'), false, ['198.51.100.0/24'], false];
        yield 'block covering every address' => [new ClientAddress('203.0.113.9', '203.0.113.9'), false, ['0.0.0.0/0'], true];
        yield 'tailnet' => [new ClientAddress('100.101.102.103', '100.101.102.103'), false, [], false];
        yield 'unlisted proxy' => [new ClientAddress('203.0.113.9', '203.0.113.9', true), false, [], false];
        yield 'unknown address' => [new ClientAddress('', ''), false, [], false];
        yield 'trusted proxy naming no visitor' => [new ClientAddress('203.0.113.9', '203.0.113.9', forwardedAddressUnreadable: true), false, [], false];
    }

    /** @param list<string> $allowedNetworks */
    #[DataProvider('cases')]
    public function testTheRule(ClientAddress $client, bool $encrypted, array $allowedNetworks, bool $expected): void
    {
        self::assertSame($expected, PlainHttpVisitor::isOutsideInClear($client, $encrypted, $allowedNetworks));
    }
}
