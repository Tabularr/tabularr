<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\ServerNetworks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which interface subnets the Use server networks button offers. The fixtures are the
 * `net_get_interfaces()` shapes measured on Windows 10, a Debian 13 guest and a Docker
 * container on 2026-10-25.
 */
final class ServerNetworksTest extends TestCase
{
    /** @return array<string, array{array<array-key, mixed>, list<string>}> */
    public static function interfaceProvider(): array
    {
        return [
            'Windows, IPv4 only, every subnet private' => [[
                '{E87C9647}' => ['description' => 'Realtek', 'up' => true, 'unicast' => [
                    ['flags' => 193, 'family' => 2, 'address' => '192.168.1.10', 'netmask' => '255.255.255.0'],
                ]],
                '{8090E981}' => ['description' => 'VirtualBox Host-Only', 'up' => true, 'unicast' => [
                    ['flags' => 449, 'family' => 23, 'address' => 'fe80::b42f:804e:4b5c:690c', 'netmask' => 'ffff:ffff:ffff:ffff::'],
                    ['flags' => 449, 'family' => 2, 'address' => '192.168.56.1', 'netmask' => '255.255.255.0'],
                ]],
                '{DA240295}' => ['description' => 'Software Loopback Interface 1', 'up' => true, 'unicast' => [
                    ['flags' => 385, 'family' => 23, 'address' => '::1', 'netmask' => 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
                    ['flags' => 385, 'family' => 2, 'address' => '127.0.0.1', 'netmask' => '255.0.0.0'],
                ]],
                '{525A5F8A}' => ['description' => 'Hyper-V Virtual Ethernet Adapter', 'up' => true, 'unicast' => [
                    ['flags' => 448, 'family' => 2, 'address' => '172.25.96.1', 'netmask' => '255.255.240.0'],
                ]],
            ], []],
            'a Windows adapter that is down is left out' => [[
                '{B745A3EC}' => ['description' => 'Wi-Fi Direct', 'up' => false, 'unicast' => [
                    ['flags' => 453, 'family' => 23, 'address' => '2001:db8:7::5', 'netmask' => 'ffff:ffff:ffff:ffff::'],
                ]],
            ], []],
            'Debian, with packet rows and a Docker bridge' => [[
                'lo' => ['up' => true, 'unicast' => [
                    ['flags' => 65609, 'family' => 17],
                    ['flags' => 65609, 'family' => 2, 'address' => '127.0.0.1', 'netmask' => '255.0.0.0'],
                ]],
                'eth0' => ['up' => true, 'unicast' => [
                    ['flags' => 69699, 'family' => 17],
                    ['flags' => 69699, 'family' => 2, 'address' => '192.168.1.77', 'netmask' => '255.255.255.0', 'broadcast' => '192.168.1.255'],
                    ['flags' => 69699, 'family' => 10, 'address' => 'fe80::be24:11ff:fe1f:aa2d', 'netmask' => 'ffff:ffff:ffff:ffff::'],
                ]],
                'docker0' => ['up' => true, 'unicast' => [
                    ['flags' => 4099, 'family' => 2, 'address' => '172.17.0.1', 'netmask' => '255.255.0.0'],
                ]],
            ], []],
            'inside a container on the default bridge' => [[
                'eth0' => ['up' => true, 'unicast' => [
                    ['flags' => 69699, 'family' => 2, 'address' => '172.17.0.2', 'netmask' => '255.255.0.0'],
                ]],
            ], []],
            'global IPv6, a public IPv4 subnet and a Tailscale host address' => [[
                'dummy0' => ['up' => true, 'unicast' => [
                    ['flags' => 65731, 'family' => 2, 'address' => '100.100.1.2', 'netmask' => '255.255.255.255'],
                    ['flags' => 65731, 'family' => 2, 'address' => '203.0.113.5', 'netmask' => '255.255.255.0'],
                    ['flags' => 65731, 'family' => 10, 'address' => '2001:db8:1::5', 'netmask' => 'ffff:ffff:ffff:ffff::'],
                    ['flags' => 65731, 'family' => 10, 'address' => 'fe80::249d:7bff:fead:64a8', 'netmask' => 'ffff:ffff:ffff:ffff::'],
                ]],
            ], ['203.0.113.0/24', '2001:db8:1::/64']],
            'two addresses in one subnet give one block' => [[
                'eth0' => ['up' => true, 'unicast' => [
                    ['address' => '2001:db8:1::5', 'netmask' => 'ffff:ffff:ffff:ffff::'],
                    ['address' => '2001:db8:1::abcd', 'netmask' => 'ffff:ffff:ffff:ffff::'],
                ]],
            ], ['2001:db8:1::/64']],
            'a broken netmask, a family mismatch and a zero prefix are left out' => [[
                'eth0' => ['up' => true, 'unicast' => [
                    ['address' => '203.0.113.5', 'netmask' => '255.0.255.0'],
                    ['address' => '203.0.113.5', 'netmask' => 'ffff:ffff:ffff:ffff::'],
                    ['address' => '203.0.113.5', 'netmask' => '0.0.0.0'],
                    ['address' => 'not-an-address', 'netmask' => '255.255.255.0'],
                ]],
                'junk' => 'not an interface',
            ], []],
        ];
    }

    /**
     * @param array<array-key, mixed> $interfaces
     * @param list<string> $expected
     */
    #[DataProvider('interfaceProvider')]
    public function testOffersOnlySubnetsOutsideTheLocalBlocks(array $interfaces, array $expected): void
    {
        self::assertSame($expected, ServerNetworks::blocksFrom($interfaces));
    }

    /**
     * The networks inside this machine are the bridges container and virtual machine tools make, as
     * `net_get_interfaces()` named them on lab guest 810, and never the network card or a bridge a
     * person made for it, because the whole local network is on those.
     */
    public function testContainerNetworksAreTheBridgesContainerToolsMake(): void
    {
        $entry = static fn(string $address, string $netmask): array => ['flags' => 4163, 'family' => 2, 'address' => $address, 'netmask' => $netmask];
        $interfaces = [
            'lo'                => ['up' => true, 'unicast' => [$entry('127.0.0.1', '255.0.0.0')]],
            'eth0'              => ['up' => true, 'unicast' => [$entry('192.168.1.61', '255.255.255.0')]],
            'docker0'           => ['up' => true, 'unicast' => [$entry('172.17.0.1', '255.255.0.0'), ['flags' => 4163, 'family' => 17]]],
            'br-b30fc81673a8'   => ['up' => true, 'unicast' => [$entry('172.18.0.1', '255.255.0.0')]],
            'podman0'           => ['up' => true, 'unicast' => [$entry('10.88.0.1', '255.255.0.0')]],
            'virbr0'            => ['up' => true, 'unicast' => [$entry('192.168.122.1', '255.255.255.0')]],
            'br0'               => ['up' => true, 'unicast' => [$entry('192.168.2.5', '255.255.255.0')]],
            'vmbr0'             => ['up' => true, 'unicast' => [$entry('192.168.3.5', '255.255.255.0')]],
            'br-lan'            => ['up' => true, 'unicast' => [$entry('192.168.4.1', '255.255.255.0')]],
            'docker_gwbridge'   => ['up' => true, 'unicast' => [$entry('172.20.0.1', '255.255.0.0')]],
            'lxcbr0'            => ['up' => false, 'unicast' => [$entry('10.0.3.1', '255.255.255.0')]],
        ];

        self::assertSame(['172.17.0.0/16', '172.18.0.0/16', '10.88.0.0/16', '192.168.122.0/24'], ServerNetworks::containerBlocksFrom($interfaces));
        self::assertSame([], ServerNetworks::containerBlocksFrom([]));
    }

    /**
     * A bridge's link-local block is no container network, because every network card of this machine
     * holds the same `fe80::/64`, so a machine of the local network that asks from its own link-local
     * address would fall inside it. A bridge's own IPv6 network, as Docker gives one with IPv6 on, is
     * a container network as its IPv4 one is.
     */
    public function testALinkLocalBlockIsNoContainerNetwork(): void
    {
        $entry = static fn(int $family, string $address, string $netmask): array => ['flags' => 4163, 'family' => $family, 'address' => $address, 'netmask' => $netmask];
        $interfaces = [
            'eth0'    => ['up' => true, 'unicast' => [$entry(2, '192.168.1.61', '255.255.255.0'), $entry(10, 'fe80::be24:11ff:fe8a:61', 'ffff:ffff:ffff:ffff::')]],
            'docker0' => ['up' => true, 'unicast' => [
                $entry(2, '172.17.0.1', '255.255.0.0'),
                $entry(10, 'fd00:d0c::1', 'ffff:ffff:ffff:ffff::'),
                $entry(10, 'fe80::42:a1ff:fe33:9f0e', 'ffff:ffff:ffff:ffff::'),
            ]],
            'virbr0'  => ['up' => true, 'unicast' => [$entry(2, '169.254.10.1', '255.255.0.0')]],
        ];

        self::assertSame(['172.17.0.0/16', 'fd00:d0c::/64'], ServerNetworks::containerBlocksFrom($interfaces));
    }

    public function testReadsThisMachinesInterfaces(): void
    {
        $interfaces = net_get_interfaces();
        self::assertIsArray($interfaces);

        self::assertSame(ServerNetworks::blocksFrom($interfaces), (new ServerNetworks())->outsideLocal());
    }
}
