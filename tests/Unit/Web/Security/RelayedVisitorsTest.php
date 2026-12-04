<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Config;
use App\Core\Lifecycle\ContainerRuntime;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthPolicy;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\AuthRequirement;
use App\Web\Security\RelayedVisitors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins which peers stand for every visitor under Docker Desktop, on the route table it measured.
 *
 * The table is a compose network, 172.18.0.0/16 with its gateway at 172.18.0.1, and a second
 * network, 172.19.0.0/16, that the kernel lists with no gateway.
 */
final class RelayedVisitorsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROUTE_TABLE = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"
        . "eth0\t00000000\t010012AC\t0003\t0\t0\t0\t00000000\t0\t0\t0\n"
        . "eth0\t000012AC\t00000000\t0001\t0\t0\t0\t0000FFFF\t0\t0\t0\n"
        . "eth1\t000013AC\t00000000\t0001\t0\t0\t0\t0000FFFF\t0\t0\t0\n";

    private string $routeTable;

    protected function setUp(): void
    {
        $this->routeTable = $this->createTemporaryDirectory('relayed-visitors') . '/route';
        file_put_contents($this->routeTable, self::ROUTE_TABLE);
        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::DockerDesktop->value);
    }

    protected function tearDown(): void
    {
        putenv(ContainerRuntime::ENV);
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function peersUnderDockerDesktop(): iterable
    {
        yield 'the default gateway, which every visitor arrives from' => ['172.18.0.1', true];
        yield 'the gateway of a second network' => ['172.19.0.1', true];
        yield 'an address from another private range' => ['192.168.65.1', true];
        yield 'a public address' => ['203.0.113.50', true];
        yield 'an IPv6 peer, which the route table cannot place' => ['fd00::1', true];
        yield 'an empty peer' => ['', true];
        yield 'another container on the network' => ['172.18.0.3', false];
        yield 'another container on the second network' => ['172.19.0.7', false];
        yield 'loopback inside the container' => ['127.0.0.1', false];
        yield 'IPv6 loopback inside the container' => ['::1', false];
    }

    #[DataProvider('peersUnderDockerDesktop')]
    public function testThePeersUnderDockerDesktop(string $peer, bool $relayed): void
    {
        self::assertSame($relayed, (new RelayedVisitors($this->routeTable))->isRelayed($peer));
    }

    public function testANetworkWithAnotherGatewayStillNamesItsGateway(): void
    {
        file_put_contents($this->routeTable, str_replace('010012AC', '0A0012AC', self::ROUTE_TABLE));

        self::assertTrue((new RelayedVisitors($this->routeTable))->isRelayed('172.18.0.10'));
    }

    public function testAnUnreadableRouteTableCountsEveryPeerButLoopbackAsRelayed(): void
    {
        $visitors = new RelayedVisitors($this->routeTable . '.missing');

        self::assertTrue($visitors->isRelayed('172.18.0.3'));
        self::assertFalse($visitors->isRelayed('127.0.0.1'));
    }

    /** @return iterable<string, array{string|null}> */
    public static function otherRuntimes(): iterable
    {
        yield 'nothing exported, as on the .deb, the .rpm, Windows and Engine' => [null];
        yield 'a value this build does not know' => ['docker-desktop-2'];
        yield 'a blank value' => [''];
    }

    #[DataProvider('otherRuntimes')]
    public function testNoOtherInstallCountsAnyPeerAsRelayed(?string $runtime): void
    {
        putenv($runtime === null ? ContainerRuntime::ENV : ContainerRuntime::ENV . '=' . $runtime);
        $visitors = new RelayedVisitors($this->routeTable);

        self::assertFalse($visitors->appliesHere());
        self::assertFalse($visitors->isRelayed('172.18.0.1'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function peersUnderPodman(): iterable
    {
        yield "rootlessport's address" => ['10.0.2.100', true];
        yield "slirp4netns's gateway" => ['10.0.2.2', false];
        yield 'a visitor on the network, as pasta hands it over' => ['192.168.1.53', false];
        yield 'loopback inside the container' => ['127.0.0.1', false];
    }

    #[DataProvider('peersUnderPodman')]
    public function testOnlyRootlessportsAddressIsRelayedUnderPodman(string $peer, bool $relayed): void
    {
        foreach ([ContainerRuntime::Podman, ContainerRuntime::PodmanSlirp4netns] as $runtime) {
            putenv(ContainerRuntime::ENV . '=' . $runtime->value);

            self::assertSame($relayed, (new RelayedVisitors($this->routeTable))->isRelayed($peer), $runtime->value);
        }
    }

    public function testOnlyTheSlirp4netnsNetworkHidesEveryVisitor(): void
    {
        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::PodmanSlirp4netns->value);
        self::assertTrue((new RelayedVisitors())->appliesHere());
        self::assertSame("Podman's slirp4netns network", (new RelayedVisitors())->relayName());

        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::Podman->value);
        self::assertFalse((new RelayedVisitors())->appliesHere());
        self::assertSame('', (new RelayedVisitors())->relayName());

        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::DockerDesktop->value);
        self::assertSame('Docker Desktop', (new RelayedVisitors())->relayName());
    }

    public function testDisabledForLocalAddressesNeverSkipsThePasswordForPodmansRelay(): void
    {
        putenv(ContainerRuntime::ENV . '=' . ContainerRuntime::PodmanSlirp4netns->value);
        $_SERVER['REMOTE_ADDR'] = '10.0.2.100';
        $client = $this->factory()->clientAddressUnder([]);

        self::assertTrue($client->isLocal(), 'The relay stays local for Network Access.');
        self::assertFalse($this->localExemption()->allowsWithoutCredentials($client));
    }

    public function testDisabledForLocalAddressesNeverSkipsThePasswordForTheRelay(): void
    {
        $_SERVER['REMOTE_ADDR'] = '172.18.0.1';
        $client = $this->factory()->clientAddressUnder([]);

        self::assertTrue($client->isLocal(), 'The relay stays local for Network Access.');
        self::assertFalse($this->localExemption()->allowsWithoutCredentials($client));
    }

    public function testNoPasswordStillServesTheRelayForFirstTimeSetup(): void
    {
        $_SERVER['REMOTE_ADDR'] = '172.18.0.1';
        $policy = new AuthPolicy(AuthMethod::None, AuthRequirement::DisabledForLocalAddresses, [], 0);

        self::assertTrue($policy->allowsWithoutCredentials($this->factory()->clientAddressUnder([])));
    }

    public function testAnotherContainerKeepsTheExemption(): void
    {
        $_SERVER['REMOTE_ADDR'] = '172.18.0.3';

        self::assertTrue($this->localExemption()->allowsWithoutCredentials($this->factory()->clientAddressUnder([])));
    }

    public function testTrustingTheRelayLetsNoVisitorForgeALocalAddress(): void
    {
        $_SERVER['REMOTE_ADDR'] = '172.18.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.5';

        $client = $this->factory()->clientAddressUnder(['172.16.0.0/12']);

        self::assertSame('10.0.0.5', $client->ip);
        self::assertFalse($this->localExemption()->allowsWithoutCredentials($client));
    }

    public function testDockerEngineKeepsTheExemptionForTheSameGateway(): void
    {
        putenv(ContainerRuntime::ENV);
        $_SERVER['REMOTE_ADDR'] = '172.18.0.1';

        self::assertTrue($this->localExemption()->allowsWithoutCredentials($this->factory()->clientAddressUnder([])));
    }

    private function factory(): AuthPolicyFactory
    {
        return new AuthPolicyFactory(self::createStub(Config::class), new RelayedVisitors($this->routeTable));
    }

    private function localExemption(): AuthPolicy
    {
        return new AuthPolicy(AuthMethod::Forms, AuthRequirement::DisabledForLocalAddresses, [], 0);
    }
}
