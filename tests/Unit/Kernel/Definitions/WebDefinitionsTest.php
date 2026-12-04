<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel\Definitions;

use App\Config\AppDataRoot;
use App\Core\Lifecycle\LaunchId;
use App\Core\Process\ServerProcess;
use App\Kernel\Definitions\WebDefinitions;
use App\Web\Security\ClientAddress;
use App\Web\Security\LoopbackRelaySighting;
use App\Web\Security\PlainHttpVisitorSighting;
use App\Web\Security\UntrustedProxySighting;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;

/**
 * The sightings the web server records are read by the background runner it started, which
 * sends the health notifications, so both processes key them to the same server.
 */
final class WebDefinitionsTest extends TestCase
{
    use PinsATemporaryDataRoot;

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
        putenv(ServerProcess::PID_ENV);
        LaunchId::overrideForTests(null);
    }

    /** A runner reads what its server's launch recorded, and a later launch reads nothing. */
    public function testTheRunnerReadsTheSightingsItsServersLaunchRecorded(): void
    {
        $this->writeSightings('6c8e76ff081348c9885d10ca0952b775');

        LaunchId::overrideForTests('6c8e76ff081348c9885d10ca0952b775');
        self::assertSame(['192.168.1.30', '203.0.113.50', 'relay.example:8090'], $this->seenByTheContainer());

        LaunchId::overrideForTests('115e4a50de0c4d3cb51e183ec2f0a016');
        self::assertSame([null, null, null], $this->seenByTheContainer());
    }

    /** With no supervisor, the runner reads what the server it names recorded. */
    public function testAnUnsupervisedRunnerReadsItsServersSightings(): void
    {
        LaunchId::overrideForTests('');
        $server = (int) getmypid() + 1;
        $this->writeSightings('pid:' . $server);

        putenv(ServerProcess::PID_ENV . '=' . $server);
        self::assertSame(['192.168.1.30', '203.0.113.50', 'relay.example:8090'], $this->seenByTheContainer());

        putenv(ServerProcess::PID_ENV . '=' . ($server + 1));
        self::assertSame([null, null, null], $this->seenByTheContainer());
    }

    /** Writes each sighting file as the server of this launch records it. */
    private function writeSightings(string $launch): void
    {
        $runtime = AppDataRoot::runtimeDir();
        @mkdir($runtime, 0775, true);
        (new UntrustedProxySighting($runtime . '/' . UntrustedProxySighting::FILE_NAME, $launch))
            ->record(new ClientAddress('192.168.1.30', '192.168.1.30', forwardedByUntrustedPeer: true));
        (new PlainHttpVisitorSighting($runtime . '/' . PlainHttpVisitorSighting::FILE_NAME, $launch))->record('203.0.113.50');
        (new LoopbackRelaySighting($runtime . '/' . LoopbackRelaySighting::FILE_NAME, $launch))->record('relay.example:8090');
    }

    /**
     * What the three sightings a fresh container builds report, as this process reads them.
     *
     * @return list<?string>
     */
    private function seenByTheContainer(): array
    {
        $container = (new ContainerBuilder())->addDefinitions(WebDefinitions::definitions())->build();
        $proxy = $container->get(UntrustedProxySighting::class);
        $plainHttp = $container->get(PlainHttpVisitorSighting::class);
        $relay = $container->get(LoopbackRelaySighting::class);
        self::assertInstanceOf(UntrustedProxySighting::class, $proxy);
        self::assertInstanceOf(PlainHttpVisitorSighting::class, $plainHttp);
        self::assertInstanceOf(LoopbackRelaySighting::class, $relay);

        return [$proxy->peerSeenByThisProcess(), $plainHttp->addressSeenByThisProcess(), $relay->hostSeenByThisProcess()];
    }
}
