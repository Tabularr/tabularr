<?php

declare(strict_types=1);

namespace Tests\Integration\Connections\Registry;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionHealthTransition;
use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Events\EventRecorder;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Models\Result;
use App\Core\Net\PortHolder;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ConnectionPorts;
use Tests\Support\Connections\SpyServiceVersionObserver;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Logging\SpyLogger;

/**
 * The connection monitor's check of a port nothing listens on says that nothing is accepting
 * connections there, on Windows too, where the system takes about two seconds to refuse a
 * connection to a closed port on this computer. A check that gave up before the refusal came
 * would say the request ran out of time, which sends a person looking for a slow service rather
 * than a stopped one.
 */
final class ConnectionMonitorRefusedPortTest extends TestCase
{
    use BuildsDestinationPolicy;

    private const string SWITCH = 'APP_DISABLE_OUTBOUND_REQUESTS';

    private string|false $outboundSwitch = false;

    protected function setUp(): void
    {
        // The test harness holds outbound requests off, and this one goes to a port on this
        // computer that nothing listens on, so the switch is out for the test.
        $this->outboundSwitch = getenv(self::SWITCH);
        putenv(self::SWITCH);
    }

    protected function tearDown(): void
    {
        putenv($this->outboundSwitch === false ? self::SWITCH : self::SWITCH . '=' . $this->outboundSwitch);
        parent::tearDown();
    }

    public function testTheMonitorSaysNothingIsAcceptingConnectionsAtAClosedPort(): void
    {
        $closed = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($closed, $errstr ?? '');
        $name = (string) stream_socket_get_name($closed, false);
        fclose($closed);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $connection = new Connection('sonarr_main', 'Sonarr', 'sonarr', true, '127.0.0.1', $port, false, '', 'a-key', '');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([$connection]);
        $failures = [];
        $ledger = self::createStub(ConnectionHealthLedger::class);
        $ledger->method('pruneExcept')->willReturn(Result::successWithInt(0));
        $ledger->method('observe')->willReturnCallback(static function (string $id, string $fingerprint, ?string $failure) use (&$failures): Result {
            $failures[] = $failure;

            return Result::successWithObject(ConnectionHealthTransition::None);
        });
        $logger = new SpyLogger();
        $duty = new ConnectionMonitoringDuty(
            new SystemMonotonicClock(),
            $registry,
            ConnectionPorts::probe($this->client(), $logger),
            $ledger,
            self::createStub(EventRecorder::class),
            new SpyServiceVersionObserver(),
        );

        $checked = $duty->check($connection);

        self::assertTrue($checked->isSuccess(), $checked->getMessage());
        self::assertSame(['Sonarr did not answer at 127.0.0.1:' . $port . '; nothing is accepting connections there.'], $failures);
    }

    private function client(): HttpClient
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new HttpClient(new SpyLogger(), new TlsVerificationPolicy($config), self::destinationPolicy(1, [], new PortHolder(PortHolder::tableForThisHost())));
    }
}
