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
use PHPUnit\Framework\Attributes\DataProvider;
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
 *
 * Windows refuses such a connection after 2.05 s on an idle computer and after at most 2.5 s with
 * every processor busy four times over (measured 2026-12-10), so the monitor's 3 s limit hears the
 * refusal on a busy computer too. A test run that shares the computer with many others can still
 * stretch one refusal past the limit, so a check that ran out of time is made again, up to three
 * times. A limit shorter than the refusal runs out of time on every check and still fails.
 */
final class ConnectionMonitorRefusedPortTest extends TestCase
{
    use BuildsDestinationPolicy;

    private const string SWITCH = 'APP_DISABLE_OUTBOUND_REQUESTS';

    /** Checks made of a closed port before one that ran out of time counts as the answer. */
    private const int ATTEMPTS = 3;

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

    /**
     * Every type the monitor checks at an address of the person's own says the same, because each
     * type's test is a request of its own, and one that set a shorter limit of its own would read
     * the refusal as a request that ran out of time. TMDB and TVDB are left out, because their
     * addresses are the services' own.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function typesAtAnAddressOfTheirOwn(): iterable
    {
        foreach (['sonarr' => 'Sonarr', 'radarr' => 'Radarr', 'lidarr' => 'Lidarr', 'plex' => 'Plex', 'jellyfin' => 'Jellyfin', 'emby' => 'Emby', 'bazarr' => 'Bazarr', 'tdarr' => 'Tdarr', 'unmanic' => 'Unmanic', 'fileflows' => 'FileFlows'] as $type => $name) {
            yield $type => [$type, $name . ' at home'];
        }
    }

    #[DataProvider('typesAtAnAddressOfTheirOwn')]
    public function testEveryTypeTheMonitorChecksSaysNothingIsAcceptingConnectionsAtAClosedPort(string $type, string $name): void
    {
        $port = self::closedPort();
        $connection = new Connection($type . '_main', $name, $type, true, '127.0.0.1', $port, false, '', 'a-key', '');

        self::assertSame([$name . ' did not answer at 127.0.0.1:' . $port . '; nothing is accepting connections there.'], $this->failuresOf($connection));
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
            new \Tests\Support\Connections\SpyConnectionAnswerObserver(),
            new \Tests\Support\Connections\SpyConnectionCheckObserver(),
        );

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $failures = [];
            $checked = $duty->check($connection);
            self::assertTrue($checked->isSuccess(), $checked->getMessage());
            if (!self::ranOutOfTime($failures)) {
                break;
            }
        }

        self::assertSame(['Sonarr did not answer at 127.0.0.1:' . $port . '; nothing is accepting connections there.'], $failures);
    }

    /**
     * Whether the only check recorded ran out of time, which a busy computer can make of a
     * refusal that Windows sends after about two seconds.
     *
     * @param list<string|null> $failures
     */
    private static function ranOutOfTime(array $failures): bool
    {
        return count($failures) === 1 && is_string($failures[0]) && str_ends_with($failures[0], 'the request ran out of time.');
    }

    private static function closedPort(): int
    {
        $closed = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($closed, $errstr ?? '');
        $name = (string) stream_socket_get_name($closed, false);
        fclose($closed);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * The reason each of the monitor's checks of the connection recorded.
     *
     * @return list<string|null>
     */
    private function failuresOf(Connection $connection): array
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([$connection]);
        $failures = [];
        $ledger = self::createStub(ConnectionHealthLedger::class);
        $ledger->method('pruneExcept')->willReturn(Result::successWithInt(0));
        $ledger->method('observe')->willReturnCallback(static function (string $id, string $fingerprint, ?string $failure) use (&$failures): Result {
            $failures[] = $failure;

            return Result::successWithObject(ConnectionHealthTransition::None);
        });
        $duty = new ConnectionMonitoringDuty(
            new SystemMonotonicClock(),
            $registry,
            ConnectionPorts::probe($this->client(), new SpyLogger()),
            $ledger,
            self::createStub(EventRecorder::class),
            new SpyServiceVersionObserver(),
            new \Tests\Support\Connections\SpyConnectionAnswerObserver(),
            new \Tests\Support\Connections\SpyConnectionCheckObserver(),
        );
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $failures = [];
            $checked = $duty->check($connection);
            self::assertTrue($checked->isSuccess(), $checked->getMessage());
            if (!self::ranOutOfTime($failures)) {
                break;
            }
        }

        return $failures;
    }

    private function client(): HttpClient
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new HttpClient(new SpyLogger(), new TlsVerificationPolicy($config), self::destinationPolicy(1, [], new PortHolder(PortHolder::tableForThisHost())));
    }
}
