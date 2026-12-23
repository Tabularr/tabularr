<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionHealthTransition;
use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Connections\Registry\ConnectionProbe;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTestPass;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Connections\SpyServiceVersionObserver;
use Tests\Support\Logging\SpyLogger;

#[AllowMockObjectsWithoutExpectations]
final class ConnectionMonitoringDutyTest extends TestCase
{
    private ConnectionRegistry&Stub $registry;
    private ConnectionProbe&MockObject $probe;
    private ConnectionHealthLedger&MockObject $ledger;
    private EventRecorder&MockObject $recorder;
    private ConnectionMonitoringDuty $duty;
    private SpyLogger $logger;
    private ResultHandler $handler;
    private SpyServiceVersionObserver $versionObserver;
    private \Tests\Support\Connections\SpyConnectionAnswerObserver $answerObserver;
    private \Tests\Support\Connections\SpyConnectionCheckObserver $checkObserver;

    protected function setUp(): void
    {
        $this->registry = self::createStub(ConnectionRegistry::class);
        $this->probe = $this->createMock(ConnectionProbe::class);
        $this->ledger = $this->createMock(ConnectionHealthLedger::class);
        $this->recorder = $this->createMock(EventRecorder::class);
        $this->logger = new SpyLogger();
        $this->handler = new ResultHandler($this->logger);
        $this->versionObserver = new SpyServiceVersionObserver();
        $this->answerObserver = new \Tests\Support\Connections\SpyConnectionAnswerObserver();
        $this->duty = new ConnectionMonitoringDuty(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->registry,
            $this->probe,
            $this->ledger,
            $this->recorder,
            $this->versionObserver,
            $this->answerObserver,
            $this->checkObserver = new \Tests\Support\Connections\SpyConnectionCheckObserver(),
        );
    }

    public function testAPassedProbeHandsItsVersionToTheObserverAndAFailureDoesNot(): void
    {
        $connection = $this->connection();
        $this->registry->method('getEnabledConnections')->willReturn([$connection]);
        $this->probe->method('supports')->willReturn(true);
        $this->probe->expects(self::exactly(3))->method('test')->willReturnOnConsecutiveCalls(
            Result::successWithObject(new ConnectionTestPass('Connected to Radarr 6.0.1.', '6.0.1')),
            Result::invalidArgumentFailure('Radarr unreachable: HTTP 500', LogLevel::Warning),
            Result::successWithObject(new ConnectionTestPass('Connected to Radarr.')),
        );
        $this->ledger->method('pruneExcept')->willReturn(Result::successWithInt(0));
        $this->ledger->method('observe')->willReturn(Result::successWithObject(ConnectionHealthTransition::None));

        for ($tick = 0; $tick < 3; $tick++) {
            (new ReflectionProperty($this->duty, 'lastTickAt'))->setValue($this->duty, null);
            self::assertTrue($this->duty->tick()->isSuccess());
        }

        self::assertSame([['radarr_main', '6.0.1']], $this->versionObserver->observed);
    }

    /** Each check that the connection answered is heard, so work owed to it starts, and a check it failed is heard only by what follows every check. */
    public function testEachCheckThatAnsweredIsHeardAndAFailedOneIsNot(): void
    {
        $connection = $this->connection();
        $this->registry->method('getEnabledConnections')->willReturn([$connection]);
        $this->probe->method('supports')->willReturn(true);
        $this->probe->expects(self::exactly(3))->method('test')->willReturnOnConsecutiveCalls(
            Result::invalidArgumentFailure('Radarr unreachable: HTTP 500', LogLevel::Warning),
            Result::successWithObject(new ConnectionTestPass('Connected to Radarr.')),
            Result::successWithObject(new ConnectionTestPass('Connected to Radarr.')),
        );
        $this->ledger->method('pruneExcept')->willReturn(Result::successWithInt(0));
        $this->ledger->method('observe')->willReturn(Result::successWithObject(ConnectionHealthTransition::None));

        for ($tick = 0; $tick < 3; $tick++) {
            (new ReflectionProperty($this->duty, 'lastTickAt'))->setValue($this->duty, null);
            self::assertTrue($this->duty->tick()->isSuccess());
        }

        self::assertSame(['radarr_main', 'radarr_main'], $this->answerObserver->answered);
        self::assertCount(3, $this->checkObserver->changes);
    }

    public function testConfirmedTransitionsRecordTheCuratedMessages(): void
    {
        $connection = $this->connection();
        $this->registry->method('getEnabledConnections')->willReturn([$connection]);
        $this->probe->expects(self::atLeastOnce())->method('supports')->with('radarr')->willReturn(true);
        $this->probe->expects(self::exactly(2))
            ->method('test')
            ->with(
                self::callback(static fn(array $fields): bool => $fields['id'] === 'radarr_main'),
                [
                    'connect_timeout' => 3,
                    'timeout' => 5,
                    'log_failure' => false,
                ],
            )
            ->willReturnOnConsecutiveCalls(
                Result::invalidArgumentFailure('Radarr unreachable: HTTP 500', LogLevel::Warning),
                Result::successWithObject(new ConnectionTestPass('Connected.')),
            );
        $this->ledger->expects(self::exactly(2))
            ->method('pruneExcept')
            ->with(['radarr_main'])
            ->willReturn(Result::successWithInt(0));
        $this->ledger->expects(self::exactly(2))
            ->method('observe')
            ->with(
                'radarr_main',
                self::callback(static fn(string $fingerprint): bool => strlen($fingerprint) === 64
                    && !str_contains($fingerprint, 'secret-key')),
                self::logicalOr('Radarr unreachable: HTTP 500.', self::isNull()),
                self::isString(),
                2,
            )
            ->willReturnOnConsecutiveCalls(
                Result::successWithObject(ConnectionHealthTransition::Lost),
                Result::successWithObject(ConnectionHealthTransition::Restored),
            );

        $recorded = [];
        $this->recorder->expects(self::exactly(2))
            ->method('record')
            ->willReturnCallback(static function (EventType $type, string $message) use (&$recorded): void {
                $recorded[] = [$type, $message];
            });

        $this->assertQuietTick();
        $this->makeDue();
        $this->assertQuietTick();

        self::assertSame([
            [EventType::ConnectionLost, 'Lost the connection to Radarr (radarr_main). Radarr unreachable: HTTP 500.'],
            [EventType::ConnectionRestored, 'The connection to Radarr (radarr_main) is back.'],
        ], $recorded);
    }

    public function testItPrunesStateAndSkipsProbesWhenNoConnectionIsUsable(): void
    {
        $this->registry->method('getEnabledConnections')->willReturn([
            new Connection('radarr_main', 'Radarr', 'radarr', true, '', 7878, false, '', 'secret-key', ''),
        ]);
        $this->probe->method('supports')->willReturn(true);
        $this->ledger->expects(self::once())
            ->method('pruneExcept')
            ->with([])
            ->willReturn(Result::successWithInt(1));
        $this->probe->expects(self::never())->method('test');
        $this->recorder->expects(self::never())->method('record');

        $this->assertQuietTick();
        self::assertSame(300, $this->duty->secondsUntilNextTick());
    }

    public function testItSpacesOneProbeAtATimeAcrossTheConnectionSet(): void
    {
        $radarr = $this->connection();
        $sonarr = new Connection(
            'sonarr_main',
            'Main Sonarr',
            'sonarr',
            true,
            '127.0.0.2',
            8989,
            false,
            '',
            'sonarr-key',
            '',
        );
        $this->registry->method('getEnabledConnections')->willReturn([$radarr, $sonarr]);
        $this->probe->method('supports')->willReturn(true);

        $probed = [];
        $this->probe->expects(self::exactly(2))
            ->method('test')
            ->willReturnCallback(static function (array $fields) use (&$probed): Result {
                $probed[] = $fields['id'];
                return Result::successWithObject(new ConnectionTestPass('Connected.'));
            });
        $this->ledger->method('pruneExcept')->willReturn(Result::successWithInt(0));
        $this->ledger->method('observe')->willReturn(
            Result::successWithObject(ConnectionHealthTransition::None),
        );
        $this->recorder->expects(self::never())->method('record');

        $this->assertQuietTick();
        self::assertSame(150, $this->duty->secondsUntilNextTick());
        $this->makeDue();
        $this->assertQuietTick();

        self::assertSame(['radarr_main', 'sonarr_main'], $probed);
    }

    public function testOneMinuteDoesNotTriggerAnotherProbe(): void
    {
        $this->registry->method('getEnabledConnections')->willReturn([$this->connection()]);
        $this->probe->method('supports')->willReturn(true);
        $this->probe->expects(self::once())->method('test')->willReturn(Result::successWithObject(new ConnectionTestPass('Connected.')));
        $this->ledger->expects(self::once())->method('pruneExcept')->willReturn(Result::successWithInt(0));
        $this->ledger->expects(self::once())->method('observe')
            ->willReturn(Result::successWithObject(ConnectionHealthTransition::None));
        $this->recorder->expects(self::never())->method('record');

        $this->assertQuietTick();
        self::assertSame(300, $this->duty->secondsUntilNextTick());
        (new ReflectionProperty(ConnectionMonitoringDuty::class, 'lastTickAt'))->setValue($this->duty, (hrtime(true) / 1_000_000_000) - 60);
        $this->assertQuietTick();
        self::assertSame(240, $this->duty->secondsUntilNextTick());
    }

    public function testLedgerFailuresStillReachTheLog(): void
    {
        $this->registry->method('getEnabledConnections')->willReturn([$this->connection()]);
        $this->probe->method('supports')->willReturn(true);
        $this->probe->expects(self::once())->method('test')->willReturn(Result::successWithObject(new ConnectionTestPass('Connected.')));
        $this->ledger->method('pruneExcept')->willReturn(Result::successWithInt(0));
        $this->ledger->method('observe')->willReturn(Result::databaseFailure('Cannot save connection health.'));
        $this->recorder->expects(self::never())->method('record');

        self::assertTrue($this->duty->tick()->log($this->handler, __METHOD__)->isFailure());
        self::assertSame(['Cannot save connection health.'], $this->logger->messagesAt(LogLevel::Error));
    }

    /** Verifies silence at the runner's result logging boundary. */
    private function assertQuietTick(): void
    {
        self::assertTrue($this->duty->tick()->log($this->handler, __METHOD__)->isSuccess());
        self::assertSame([], $this->logger->entries);
    }

    private function connection(): Connection
    {
        return new Connection(
            'radarr_main',
            'Main Radarr',
            'radarr',
            true,
            '127.0.0.1',
            7878,
            false,
            '',
            'secret-key',
            '',
        );
    }

    private function makeDue(): void
    {
        (new ReflectionProperty(ConnectionMonitoringDuty::class, 'lastTickAt'))->setValue($this->duty, hrtime(true) / 1_000_000_000 - SettingsRegistry::CONNECTION_MONITOR_CYCLE_SECONDS);
    }

    public function testFingerprintsDistinguishEveryEndpointFieldAndNormalizeSpelling(): void
    {
        $connections = [
            new Connection('a', 'A', 'radarr', true, 'host', 123, false, '/base', 'key', ''),
            new Connection('a', 'A', 'RADARR', true, ' HOST ', 123, false, 'base/', 'key', ''),
            new Connection('a', 'A', 'sonarr', true, 'host', 123, false, '/base', 'key', ''),
            new Connection('a', 'A', 'radarr', true, 'other', 123, false, '/base', 'key', ''),
            new Connection('a', 'A', 'radarr', true, 'host', 124, false, '/base', 'key', ''),
            new Connection('a', 'A', 'radarr', true, 'host', 123, true, '/base', 'key', ''),
            new Connection('a', 'A', 'radarr', true, 'host', 123, false, '/other', 'key', ''),
            new Connection('a', 'A', 'radarr', true, 'host', 123, false, '/base', 'other-key', ''),
        ];
        $this->registry->method('getEnabledConnections')->willReturnOnConsecutiveCalls(
            ...array_map(static fn(Connection $connection): array => [$connection], $connections),
        );
        $this->probe->method('supports')->willReturn(true);
        $this->probe->expects(self::exactly(8))->method('test')->willReturn(Result::successWithObject(new ConnectionTestPass('Connected.')));
        $this->ledger->method('pruneExcept')->willReturn(Result::successWithInt(0));
        $fingerprints = [];
        $this->ledger->expects(self::exactly(8))->method('observe')->willReturnCallback(
            static function (string $id, string $fingerprint) use (&$fingerprints): Result {
                $fingerprints[] = $fingerprint;
                return Result::successWithObject(ConnectionHealthTransition::None);
            },
        );
        $this->recorder->expects(self::never())->method('record');
        self::assertSame(0, $this->duty->secondsUntilNextTick());
        foreach ($connections as $connection) {
            $this->makeDue();
            $this->assertQuietTick();
        }
        self::assertSame($fingerprints[0], $fingerprints[1]);
        self::assertCount(7, array_unique($fingerprints));
        (new ReflectionProperty(ConnectionMonitoringDuty::class, 'lastTickAt'))->setValue($this->duty, (hrtime(true) / 1_000_000_000) - 1000);
        self::assertSame(0, $this->duty->secondsUntilNextTick());
    }

    public function testLostEventUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $connection = new Connection('fake_main', 'Main', 'fakeserver', true, 'fixture.invalid', 1234, false, '', 'key', '');
            $this->registry->method('getEnabledConnections')->willReturn([$connection]);
            $this->probe->method('supports')->willReturn(true);
            $this->probe->expects(self::once())->method('test')->willReturn(Result::successWithObject(new ConnectionTestPass('Connected.')));
            $this->ledger->method('pruneExcept')->willReturn(Result::successWithInt(0));
            $this->ledger->method('observe')->willReturn(Result::successWithObject(ConnectionHealthTransition::Lost));
            $this->recorder->expects(self::once())->method('record')->with(EventType::ConnectionLost, 'Lost the connection to Fake Server (fake_main).');
            $this->assertQuietTick();
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testRestoredEventUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $connection = new Connection('fake_main', 'Main', 'fakeserver', true, 'fixture.invalid', 1234, false, '', 'key', '');
            $this->registry->method('getEnabledConnections')->willReturn([$connection]);
            $this->probe->method('supports')->willReturn(true);
            $this->probe->expects(self::once())->method('test')->willReturn(Result::successWithObject(new ConnectionTestPass('Connected.')));
            $this->ledger->method('pruneExcept')->willReturn(Result::successWithInt(0));
            $this->ledger->method('observe')->willReturn(Result::successWithObject(ConnectionHealthTransition::Restored));
            $this->recorder->expects(self::once())->method('record')->with(EventType::ConnectionRestored, 'The connection to Fake Server (fake_main) is back.');
            $this->assertQuietTick();
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

}
