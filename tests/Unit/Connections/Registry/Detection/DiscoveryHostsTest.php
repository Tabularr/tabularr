<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry\Detection;

use App\Connections\Registry\Detection\DiscoveryHosts;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Discovery asks this computer, and in a container the computer that runs it, and no other host. */
final class DiscoveryHostsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROUTES = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"
        . "eth0\t00000000\t010011AC\t0003\t0\t0\t0\t00000000\t0\t0\t0\n"
        . "eth0\t000011AC\t00000000\t0001\t0\t0\t0\t0000FFFF\t0\t0\t0\n";

    public function testOutsideAContainerOnlyThisComputerIsAsked(): void
    {
        self::assertSame(['127.0.0.1'], $this->hosts(false, [], self::ROUTES)->hosts());
    }

    public function testInAContainerTheHostNameIsAskedWhereItResolves(): void
    {
        self::assertSame(['127.0.0.1', 'host.docker.internal'], $this->hosts(true, ['host.docker.internal' => ['192.168.65.254']], self::ROUTES)->hosts());
    }

    public function testPodmansHostNameIsTheSecondChoice(): void
    {
        self::assertSame(['127.0.0.1', 'host.containers.internal'], $this->hosts(true, ['host.containers.internal' => ['10.88.0.1']], self::ROUTES)->hosts());
    }

    public function testWithNoNameTheDefaultGatewayIsAsked(): void
    {
        self::assertSame(['127.0.0.1', '172.17.0.1'], $this->hosts(true, [], self::ROUTES)->hosts());
    }

    public function testWithNoNameAndNoRouteOnlyThisComputerIsAsked(): void
    {
        self::assertSame(['127.0.0.1'], $this->hosts(true, [], '')->hosts());
    }

    /** On the host's network or a macvlan the gateway is the router, which discovery never asks. */
    public function testAGatewayThatIsNoRuntimesBridgeIsNotAsked(): void
    {
        $router = "eth0\t00000000\t0101A8C0\t0003\t0\t0\t100\t00000000\t0\t0\t0\n";

        self::assertSame(['127.0.0.1'], $this->hosts(true, [], $router, bridge: '')->hosts());
        self::assertSame(['127.0.0.1'], $this->hosts(true, [], $router, bridge: 'eth1')->hosts());
    }

    /**
     * What the kernel says of the interface a container has on each network, as read in the lab.
     *
     * @param array<string, string> $files
     */
    #[DataProvider('interfaces')]
    public function testOnlyTheRuntimesOwnPairLeadsToTheContainersHost(array $files, string $beside, bool $expected): void
    {
        $root = $this->createTemporaryDirectory('interfaces');
        mkdir($root . '/eth0');
        foreach ($files as $name => $text) {
            file_put_contents($root . '/eth0/' . $name, $text . "
");
        }
        if ($beside !== '') {
            mkdir($root . '/' . $beside . '/bridge', recursive: true);
        }

        self::assertSame($expected, DiscoveryHosts::isRuntimePair($root, 'eth0'));
    }

    /** @return array<string, array{array<string, string>, string, bool}> */
    public static function interfaces(): array
    {
        $pair = ['ifindex' => '2', 'iflink' => '47', 'speed' => '10000', 'duplex' => 'full', 'carrier_changes' => '2', 'uevent' => "INTERFACE=eth0
IFINDEX=2"];

        return [
            'the bridge of a runtime'     => [$pair, '', true],
            'the network card of a host'  => [[...$pair, 'iflink' => '2'], '', false],
            'a macvlan'                   => [[...$pair, 'ifindex' => '49', 'iflink' => '2', 'speed' => '-1', 'duplex' => 'unknown', 'carrier_changes' => '0'], '', false],
            'a macvlan on a fast card'    => [[...$pair, 'ifindex' => '49', 'iflink' => '2', 'carrier_changes' => '0'], '', false],
            'a macvlan on a slow card'    => [[...$pair, 'ifindex' => '49', 'iflink' => '2', 'speed' => '1000'], '', false],
            'a VLAN'                      => [[...$pair, 'uevent' => "DEVTYPE=vlan
INTERFACE=eth0"], '', false],
            'a host that is a container'  => [$pair, 'docker0', false],
            'no interface at all'         => [[], '', false],
        ];
    }

    /** A DNS server that answers every name with its own page names a computer on the internet. */
    public function testAHostNameWithAPublicAddressIsNotTheContainersHost(): void
    {
        $elsewhere = ['host.docker.internal' => ['93.184.215.14'], 'host.containers.internal' => ['169.254.1.2', '93.184.215.14']];

        self::assertSame(['127.0.0.1', '172.17.0.1'], $this->hosts(true, $elsewhere, self::ROUTES)->hosts());
        self::assertSame(['127.0.0.1', 'host.docker.internal'], $this->hosts(true, ['host.docker.internal' => ['0.250.250.254']], self::ROUTES)->hosts());
        self::assertSame(['127.0.0.1', 'host.containers.internal'], $this->hosts(true, ['host.containers.internal' => ['169.254.1.2']], self::ROUTES)->hosts());
    }

    /** A DNS server that does not answer holds neither lookup past one second, and the gateway is asked then. */
    public function testEachNameIsLookedUpInAChildWithALimit(): void
    {
        $asked = [];
        $commands = self::createStub(CommandRunner::class);
        $commands->method('runWithTimeout')->willReturnCallback(static function (CommandLine $command, int $seconds) use (&$asked): Result {
            $asked[] = [...$command->argv(), $seconds];

            return Result::commandFailure('Command timed out after 1s.');
        });
        $commands->method('stdout')->willReturn('192.168.65.254 STREAM host.docker.internal');

        self::assertSame(['127.0.0.1', '172.17.0.1'], $this->resolvingHosts($commands)->hosts());
        self::assertSame([['getent', 'ahostsv4', 'host.docker.internal', 1], ['getent', 'ahostsv4', 'host.containers.internal', 1]], $asked);
    }

    public function testANameThatResolvesIsReadFromTheLookupsAnswer(): void
    {
        $commands = self::createStub(CommandRunner::class);
        $commands->method('runWithTimeout')->willReturn(Result::success());
        $commands->method('stdout')->willReturn("192.168.65.254  STREAM host.docker.internal\n192.168.65.254  DGRAM  \n192.168.65.254  RAW    ");

        self::assertSame(['127.0.0.1', 'host.docker.internal'], $this->resolvingHosts($commands)->hosts());
        self::assertSame(['10.0.0.1', '10.0.0.2'], DiscoveryHosts::addressesIn("10.0.0.1 STREAM a\r\n10.0.0.2\tSTREAM\n10.0.0.1 RAW\n::1 STREAM a\n\nnot found"));
        self::assertSame([], DiscoveryHosts::addressesIn(''));
    }

    private function resolvingHosts(CommandRunner $commands): DiscoveryHosts
    {
        return new class ($commands, self::ROUTES) extends DiscoveryHosts {
            public function __construct(CommandRunner $commands, private readonly string $routes)
            {
                parent::__construct($commands);
            }

            protected function inContainer(): bool
            {
                return true;
            }

            protected function routeTable(): string
            {
                return $this->routes;
            }

            protected function isRuntimeBridge(string $interface): bool
            {
                return true;
            }
        };
    }

    public function testARouteWithoutTheGatewayFlagNamesNoGateway(): void
    {
        self::assertNull(DiscoveryHosts::defaultRoute("Iface\tDestination\tGateway\tFlags\neth0\t00000000\t010011AC\t0001\n"));
        self::assertNull(DiscoveryHosts::defaultRoute("Iface\tDestination\tGateway\tFlags\neth0\t00000000\t00000000\t0003\n"));
        self::assertSame(['interface' => 'eth0', 'gateway' => '192.168.1.1'], DiscoveryHosts::defaultRoute("eth0\t00000000\t0101A8C0\t0003\t0\t0\t100\t00000000\t0\t0\t0"));
    }

    /** @param array<string, list<string>> $addresses the addresses each name resolves to */
    private function hosts(bool $inContainer, array $addresses, string $routes, string $bridge = 'eth0'): DiscoveryHosts
    {
        return new class ($inContainer, $addresses, $routes, $bridge) extends DiscoveryHosts {
            /** @param array<string, list<string>> $addresses */
            public function __construct(private readonly bool $inside, private readonly array $addresses, private readonly string $routes, private readonly string $bridge) {}

            protected function inContainer(): bool
            {
                return $this->inside;
            }

            protected function addressesOf(string $name): array
            {
                return $this->addresses[$name] ?? [];
            }

            protected function routeTable(): string
            {
                return $this->routes;
            }

            protected function isRuntimeBridge(string $interface): bool
            {
                return $interface === $this->bridge;
            }
        };
    }
}
