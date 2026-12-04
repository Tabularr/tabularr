<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PlexProvider;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Core\Net\ThisMachineNames;
use App\MediaServer\ProviderSetup\MediaServerProviderSetup;
use App\MediaServer\ProviderSetup\MediaServerProviderSetups;
use App\Web\PlexProvider\PlexProviderCallers;
use App\Web\PlexProvider\PlexProviderHostAddresses;
use App\Web\PlexProvider\PlexProviderServers;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\ClientAddress;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\StubConnectionRegistry;

/**
 * Which Plex connection a request to the provider came from, told by the address the request came
 * from, which a caller cannot choose, and never by what the request says of itself.
 */
final class PlexProviderCallersTest extends TestCase
{
    private SettableMonotonicClock $clock;

    /** @var array<string, list<string>> */
    private array $names = ['attic.lan' => ['192.168.1.20']];

    private int $idReads = 0;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
    }

    public function testARequestFromAConnectionsAddressIsThatConnections(): void
    {
        $callers = $this->callers([
            new Connection('attic-plex', 'Attic', 'plex', true, '192.168.1.20', 32400, false, '', 'key', ''),
            new Connection('den-plex', 'Den', 'plex', true, 'http://[fd00::30]/', 32400, false, '', 'key', ''),
        ]);

        self::assertSame('attic-plex', $callers->connectionOf(self::from('192.168.1.20')));
        self::assertSame('attic-plex', $callers->connectionOf(self::from('::ffff:192.168.1.20')));
        self::assertSame('den-plex', $callers->connectionOf(self::from('fd00::30')));
        self::assertSame('', $callers->connectionOf(self::from('192.168.1.21')));
    }

    /**
     * A host name is known by the addresses the background runner last found for it, which every
     * request reads, so a changed address is known as soon as the runner has written it.
     */
    public function testAHostNameIsKnownByTheAddressesTheRunnerFound(): void
    {
        $callers = $this->callers([new Connection('attic-plex', 'Attic', 'plex', true, 'attic.lan', 32400, false, '', 'key', '')]);

        self::assertSame('attic-plex', $callers->connectionOf(self::from('192.168.1.20')));
        self::assertSame('', $callers->connectionOf(self::from('192.168.1.99')));

        $this->names['attic.lan'] = ['192.168.1.99'];
        self::assertSame('attic-plex', $callers->connectionOf(self::from('192.168.1.99')), 'A changed address is learned.');
        unset($this->names['attic.lan']);
        self::assertSame('', $callers->connectionOf(self::from('192.168.1.99')), 'A name the runner has not looked up belongs to no request.');
    }

    /**
     * A request to the provider never waits for the system's resolver, because a lookup held the web
     * worker for 5 s on a lab guest whose resolver was slow, and every page that worker would serve
     * waited with it. Only {@see PlexProviderHostAddresses::lookUp()}, which the background runner
     * calls, may ask the resolver, once for the IPv4 addresses and once for the AAAA records.
     */
    public function testNoClassOfTheProviderButTheRunnersLookupAsksTheResolver(): void
    {
        $root = dirname(__DIR__, 4) . '/src/Web/';
        $files = [...(glob($root . 'PlexProvider/*.php') ?: []), ...(glob($root . 'Controllers/PlexProvider*.php') ?: [])];
        self::assertGreaterThan(10, count($files));
        $asking = [];
        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            $calls = preg_match_all('/\b(gethostbyname|gethostbynamel|gethostbyaddr|dns_get_record|checkdnsrr|getmxrr)\s*\(/', $code);
            if ($calls > (basename($file) === 'PlexProviderHostAddresses.php' ? 2 : 0)) {
                $asking[] = basename($file);
            }
        }

        self::assertSame([], $asking);
    }

    /**
     * A Plex in a container on Docker's bridge network asks from its own address on that network,
     * which no connection names, because Tabularr reaches it at a port this machine publishes. Its
     * requests belong to the connection that names this machine when they give the ID that
     * connection's server answered with, which on lab guest 810 they did not before.
     */
    public function testAPlexInAContainerOnThisMachineIsKnownByTheIdItsServerAnsweredWith(): void
    {
        $callers = $this->callers([
            new Connection('docker-plex', 'Docker', 'plex', true, '192.168.1.40', 32400, false, '', 'key', ''),
            new Connection('attic-plex', 'Attic', 'plex', true, '192.168.1.20', 32400, false, '', 'key', ''),
        ], ['docker-plex' => 'aaa111', 'attic-plex' => 'bbb222'], ['172.17.0.0/16', '172.18.0.0/16']);

        self::assertSame('docker-plex', $callers->connectionOf(self::from('172.17.0.2'), 'aaa111'));
        self::assertSame('docker-plex', $callers->connectionOf(self::from('172.18.0.5'), 'aaa111'));
        self::assertSame('', $callers->connectionOf(self::from('172.17.0.2')), 'A request that gives no ID is nobody\'s.');
        self::assertSame('', $callers->connectionOf(self::from('172.17.0.2'), 'zzz999'), 'An ID no server answered with is nobody\'s.');
        self::assertSame('', $callers->connectionOf(self::from('172.17.0.2'), 'bbb222'), 'A connection at another machine is never chosen from a container network.');
        self::assertSame('', $callers->connectionOf(self::from('172.19.0.2'), 'aaa111'), 'An address outside the container networks is nobody\'s.');
        self::assertSame('', $callers->connectionOf(self::from('192.168.1.77'), 'aaa111'), 'The ID alone gives a request to no connection.');
        self::assertSame('docker-plex', $callers->connectionOf(self::from('192.168.1.40')), 'The address of this machine still counts.');
    }

    /**
     * A Plex on the machine Tabularr runs on can reach it from loopback or from any address of this
     * machine, whichever its connection names.
     */
    public function testAPlexOnThisMachineIsKnownByAnyOfThisMachinesAddresses(): void
    {
        $callers = $this->callers([new Connection('local-plex', 'Here', 'plex', true, 'localhost', 32400, false, '', 'key', '')]);

        self::assertSame('local-plex', $callers->connectionOf(self::from('127.0.0.1')));
        self::assertSame('local-plex', $callers->connectionOf(self::from('192.168.1.40')), 'This machine is 192.168.1.40.');
        self::assertSame('', $callers->connectionOf(self::from('192.168.1.41')));
    }

    /**
     * The address a proxy names counts only when the proxy is a trusted one, so a caller that sends a
     * forwarded header itself is nobody's, and a caller behind a trusted proxy is known by its own
     * address and not the proxy's.
     */
    public function testOnlyATrustedProxyNamesTheAddress(): void
    {
        $callers = $this->callers([new Connection('attic-plex', 'Attic', 'plex', true, '192.168.1.20', 32400, false, '', 'key', '')]);

        self::assertSame('', $callers->connectionOf(ClientAddress::fromGlobals(['REMOTE_ADDR' => '10.0.0.9', 'HTTP_X_FORWARDED_FOR' => '192.168.1.20'], [])));
        self::assertSame('', $callers->connectionOf(ClientAddress::fromGlobals(['REMOTE_ADDR' => '192.168.1.20', 'HTTP_X_FORWARDED_FOR' => '10.0.0.9'], [])), 'A peer outside the list that forwards is no one.');
        self::assertSame('attic-plex', $callers->connectionOf(ClientAddress::fromGlobals(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '192.168.1.20'], ['10.0.0.2/32'])));
        self::assertSame('', $callers->connectionOf(ClientAddress::fromGlobals(['REMOTE_ADDR' => '192.168.1.20', 'HTTP_X_FORWARDED_FOR' => '10.0.0.9'], ['192.168.1.20/32'])), 'A trusted proxy speaks for its client.');
    }

    public function testNoConnectionMeansNobodysRequest(): void
    {
        self::assertSame('', $this->callers([])->connectionOf(self::from('192.168.1.20')));
    }

    /**
     * Two Plex servers on one machine have one address, so the address alone cannot say which of them
     * asked. The id the request gives chooses between the connections at that address, and only
     * between them, so it never makes a request another address's connection's.
     */
    public function testTwoConnectionsAtOneAddressAreToldApartByTheIdEachServerGives(): void
    {
        $callers = $this->callers([
            new Connection('main-plex', 'Main', 'plex', true, '192.168.1.20', 32400, false, '', 'key', ''),
            new Connection('music-plex', 'Music', 'plex', true, '192.168.1.20', 32401, false, '', 'key', ''),
            new Connection('den-plex', 'Den', 'plex', true, '192.168.1.30', 32400, false, '', 'key', ''),
        ], ['main-plex' => 'aaa111', 'music-plex' => 'bbb222', 'den-plex' => 'ccc333']);

        self::assertSame('main-plex', $callers->connectionOf(self::from('192.168.1.20'), 'aaa111'));
        self::assertSame('music-plex', $callers->connectionOf(self::from('192.168.1.20'), 'bbb222'));
        self::assertSame('main-plex', $callers->connectionOf(self::from('192.168.1.20')), 'A request that gives no ID belongs to the first connection.');
        self::assertSame('main-plex', $callers->connectionOf(self::from('192.168.1.20'), 'zzz999'), 'An ID no connection has leaves the request with the first connection.');
        self::assertSame('main-plex', $callers->connectionOf(self::from('192.168.1.20'), 'ccc333'), 'The ID of a connection at another address chooses nothing.');
        self::assertSame('', $callers->connectionOf(self::from('192.168.1.99'), 'bbb222'), 'The ID alone gives a request to no connection.');
        self::assertSame('den-plex', $callers->connectionOf(self::from('192.168.1.30'), 'bbb222'));
    }

    public function testTheIdsOfTheServersAreReadOnlyWhereTwoConnectionsShareAnAddressAndOnceAMinute(): void
    {
        $shared = [
            new Connection('main-plex', 'Main', 'plex', true, '192.168.1.20', 32400, false, '', 'key', ''),
            new Connection('music-plex', 'Music', 'plex', true, '192.168.1.20', 32401, false, '', 'key', ''),
        ];
        $alone = $this->callers([$shared[0]], ['main-plex' => 'aaa111']);
        $alone->connectionOf(self::from('192.168.1.20'), 'aaa111');
        self::assertSame(0, $this->idReads, 'One connection at the address needs no ID.');

        $callers = $this->callers($shared, ['main-plex' => 'aaa111', 'music-plex' => 'bbb222']);
        $callers->connectionOf(self::from('192.168.1.20'), 'bbb222');
        $callers->connectionOf(self::from('192.168.1.20'), 'bbb222');
        self::assertSame(1, $this->idReads);
        $this->clock->advance(61.0);
        self::assertSame('music-plex', $callers->connectionOf(self::from('192.168.1.20'), 'bbb222'));
        self::assertSame(2, $this->idReads);
    }

    /**
     * @param list<Connection> $connections
     * @param array<string, string> $serverIds The ID each server answered with, by its connection's key.
     * @param list<string> $containerNetworks The container networks inside this machine.
     */
    private function callers(array $connections, array $serverIds = [], array $containerNetworks = []): PlexProviderCallers
    {
        $setup = self::createStub(MediaServerProviderSetup::class);
        $setup->method('types')->willReturn(['plex']);

        return new PlexProviderCallers(
            new PlexProviderServers(StubConnectionRegistry::of($connections), new MediaServerProviderSetups(['plex' => $setup])),
            new ThisMachineNames($this->clock, static fn(): array => ['tabularr-host', '192.168.1.40']),
            $this->clock,
            fn(string $host): array => $this->names[$host] ?? [],
            new AuthPolicyFactory(self::createStub(Config::class)),
            function () use ($serverIds): array {
                $this->idReads++;

                return $serverIds;
            },
            static fn(): array => $containerNetworks,
        );
    }

    private static function from(string $ip): ClientAddress
    {
        return ClientAddress::fromGlobals(['REMOTE_ADDR' => $ip], []);
    }
}
