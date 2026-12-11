<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRunWatch;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Connections\ConnectionReaches;

/**
 * A run over files asks a media manager nothing more once a request to it failed or while the
 * connection monitor holds it unavailable, and its closing line names each such connection once.
 */
final class ConnectionRunWatchTest extends TestCase
{
    public function testAConnectionThatDidNotAnswerIsAskedNothingMoreAndNamedOnce(): void
    {
        $watch = $this->watch();
        $watch->begin();

        self::assertTrue($watch->mayAsk('sonarr_lab'));
        $watch->failed('sonarr_lab', ConnectionFailure::Refused);
        $watch->failed('sonarr_lab', ConnectionFailure::Refused);

        self::assertFalse($watch->mayAsk('sonarr_lab'));
        self::assertTrue($watch->mayAsk('radarr_lab'));
        self::assertSame(
            'Lab Sonarr did not answer, so it was not told about the changes. Nothing is accepting connections at 192.168.1.201:8989.',
            $watch->sentences(),
        );
    }

    public function testAConnectionTheMonitorHoldsIsLeftOutUnasked(): void
    {
        $watch = $this->watch(['radarr_lab' => new ConnectionOutage('2026-12-10 16:46:39', 'Lab Radarr did not answer at 192.168.1.201:7878; nothing is accepting connections there.')]);
        $watch->begin();

        self::assertFalse($watch->mayAsk('radarr_lab'));
        self::assertSame(UnbrokenTimes::in('Lab Radarr has been unavailable since 2026-12-10 16:46:39.'), $watch->briefly('radarr_lab'));
        self::assertSame(
            UnbrokenTimes::in('Lab Radarr was left out, so it was not told about the changes, because it has been unavailable since 2026-12-10 16:46:39. Lab Radarr did not answer at 192.168.1.201:7878; nothing is accepting connections there.'),
            $watch->sentences(),
        );
    }

    public function testAnErrorTheServiceAnsweredForOneTitleDoesNotStopTheRun(): void
    {
        $watch = $this->watch();
        $watch->begin();

        $watch->failed('sonarr_lab', ConnectionFailure::ServiceError);
        $watch->failed('sonarr_lab', ConnectionFailure::Unreadable);

        self::assertTrue($watch->mayAsk('sonarr_lab'));
        self::assertSame('', $watch->sentences());

        $watch->failed('sonarr_lab', ConnectionFailure::CredentialRefused);
        self::assertFalse($watch->mayAsk('sonarr_lab'), 'A refused API key refuses every later request too.');
    }

    public function testNothingIsKeptOutsideARunOrAfterItEnds(): void
    {
        $watch = $this->watch(['radarr_lab' => new ConnectionOutage('2026-12-10 16:46:39', '')]);

        $watch->failed('sonarr_lab', ConnectionFailure::Refused);
        self::assertTrue($watch->mayAsk('sonarr_lab'));
        self::assertTrue($watch->mayAsk('radarr_lab'), 'A page or an action outside a task asks as before.');
        self::assertNull($watch->notRead());

        $watch->begin();
        $watch->failed('sonarr_lab', ConnectionFailure::Refused);
        $watch->end();
        $watch->begin();
        self::assertTrue($watch->mayAsk('sonarr_lab'), 'The next run asks again.');
    }

    /** @param array<string, ConnectionOutage> $outages */
    private function watch(array $outages = []): ConnectionRunWatch
    {
        $connections = [
            'sonarr_lab' => new Connection('sonarr_lab', 'Lab Sonarr', 'sonarr', true, '192.168.1.201', 8989, false, '', 'k', ''),
            'radarr_lab' => new Connection('radarr_lab', 'Lab Radarr', 'radarr', true, '192.168.1.201', 7878, false, '', 'k', ''),
        ];
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): ?Connection => $connections[$key] ?? null);

        return new ConnectionRunWatch(
            ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), $outages),
            $registry,
        );
    }
}
