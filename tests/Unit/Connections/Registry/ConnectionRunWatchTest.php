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
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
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

    /**
     * On develop 528e928e9 a run that met one unreachable request asked the manager nothing for the
     * rest of the run, so a run of many hours that met a short outage left every later title untold
     * after the manager answered again. The run asks again once the connection monitor has seen the
     * manager answer, reads the monitor's state at most every 30 seconds while it waits, and its
     * closing line names only the titles it did not ask about.
     */
    public function testARunAsksAManagerAgainOnceTheMonitorSeesItAnswer(): void
    {
        $clock = new SettableMonotonicClock();
        $watch = $this->watch(clock: $clock);
        $watch->begin();

        self::assertTrue($watch->mayAsk('sonarr_lab', 'Alpha (2020)'));
        $watch->failed('sonarr_lab', ConnectionFailure::Refused);
        self::assertFalse($watch->mayAsk('sonarr_lab', 'Beta (2021)'));
        self::assertFalse($watch->mayAsk('sonarr_lab', 'Gamma (2022)'));
        self::assertSame(0, $this->monitorReads, 'The run waits before it reads the monitor.');

        $clock->advance(ConnectionRunWatch::RECHECK_SECONDS);
        self::assertFalse($watch->mayAsk('sonarr_lab', 'Delta (2023)'), 'The monitor has not seen it answer yet.');
        self::assertFalse($watch->mayAsk('sonarr_lab', 'Epsilon (2024)'));
        self::assertSame(1, $this->monitorReads, 'One read for each wait, not one for each title.');

        $this->answers = true;
        $clock->advance(ConnectionRunWatch::RECHECK_SECONDS);
        self::assertTrue($watch->mayAsk('sonarr_lab', 'Zeta (2025)'));
        self::assertTrue($watch->mayAsk('sonarr_lab', 'Gamma (2022)'), 'A title the run asks about later is told.');

        self::assertSame(
            'Lab Sonarr did not answer for part of the run, so the run did not ask it about Beta (2021), Delta (2023), and Epsilon (2024), and asked it about the rest once it answered again.',
            $watch->sentences(),
        );
    }

    /** A connection the monitor held unavailable when the run began is asked once the monitor sees it answer. */
    public function testAConnectionLeftOutIsAskedOnceItAnswers(): void
    {
        $clock = new SettableMonotonicClock();
        $watch = $this->watch(['radarr_lab' => new ConnectionOutage('2026-12-10 16:46:39', '')], $clock);
        $watch->begin();

        self::assertFalse($watch->mayAsk('radarr_lab', 'Movie (2001)'));
        $this->answers = true;
        $clock->advance(ConnectionRunWatch::RECHECK_SECONDS);

        self::assertTrue($watch->mayAsk('radarr_lab'));
        self::assertSame(
            'Lab Radarr did not answer for part of the run, so the run did not ask it about Movie (2001), and asked it about the rest once it answered again.',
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

    /** A run waits for the connections the monitor does not hold unavailable, and for no other. */
    public function testARunSaysWhichConnectionsTheMonitorDoesNotHoldYet(): void
    {
        $watch = $this->watch(['radarr_lab' => new ConnectionOutage('2026-12-10 16:46:39', '')]);
        $watch->begin();
        self::assertNull($watch->onlyOutages(), 'A run that read every connection names none.');

        self::assertFalse($watch->mayAsk('radarr_lab'));
        self::assertSame([], $watch->onlyOutages()?->waiting);

        $watch->failed('sonarr_lab', ConnectionFailure::Refused);
        $waiting = $watch->onlyOutages()->waiting ?? [];
        self::assertSame(['sonarr_lab'], array_column($waiting, 'id'), 'The monitor holds Lab Sonarr available, so no row names it yet.');
    }

    /**
     * A request can fail before the monitor asks the connection again, so the connection is looked up
     * as the run ends, and by then the monitor holds it unavailable.
     */
    public function testAConnectionThatFailedInTheRunIsLookedUpAsTheRunEnds(): void
    {
        $watch = $this->watch(['sonarr_lab' => new ConnectionOutage('2026-12-10 16:46:39', '')]);
        $watch->begin();
        $watch->failed('sonarr_lab', ConnectionFailure::Refused);

        self::assertSame([], $watch->onlyOutages()?->waiting);
    }

    public function testAConnectionThatAnsweredAgainInTheRunIsAProblemOfTheRun(): void
    {
        $clock = new SettableMonotonicClock();
        $watch = $this->watch(['radarr_lab' => new ConnectionOutage('2026-12-10 16:46:39', '')], $clock);
        $watch->begin();
        self::assertFalse($watch->mayAsk('radarr_lab', 'Movie (2001)'));
        $this->answers = true;
        $clock->advance(ConnectionRunWatch::RECHECK_SECONDS);
        self::assertTrue($watch->mayAsk('radarr_lab'));

        self::assertNull($watch->onlyOutages(), 'Movie (2001) was left out of a connection that is available.');
    }

    /** A scan's lane hands its list over as data, and the run still knows which connections they are. */
    public function testTheConnectionsALaneCouldNotReadAreLookedUpToo(): void
    {
        $lane = $this->watch();
        $lane->begin();
        $lane->failed('sonarr_lab', ConnectionFailure::Refused);
        $saved = json_decode((string) json_encode($lane->notRead()?->toArray()), true);

        $run = $this->watch(['sonarr_lab' => new ConnectionOutage('2026-12-10 16:46:39', '')]);
        $run->begin();
        $run->absorb($saved);
        self::assertSame([], $run->onlyOutages()?->waiting);

        $other = $this->watch();
        $other->begin();
        $other->absorb($saved);
        self::assertSame($lane->onlyOutages()?->waiting[0]->metAt, $other->onlyOutages()?->waiting[0]->metAt, 'The run waits from when the lane met the outage.');
    }

    /** One good answer to any process of a scan is enough, whichever of them hands its summary over last. */
    public function testTheProcessesOfAScanAreDecidedTogether(): void
    {
        $errors = $this->watch();
        $errors->begin();
        $errors->answeredWithError('sonarr_lab', ConnectionFailure::ServiceError);
        $errors->answeredWithError('radarr_lab', ConnectionFailure::Unreadable);
        $well = $this->watch();
        $well->begin();
        $well->answered('sonarr_lab');
        $lanes = array_map(static fn(ConnectionRunWatch $lane): mixed => json_decode((string) json_encode($lane->toArray()), true), [$errors, $well]);

        foreach ([$lanes, array_reverse($lanes)] as $order) {
            $run = $this->watch();
            $run->begin();
            foreach ($order as $lane) {
                $run->absorb($lane);
            }
            self::assertSame('Lab Radarr could not be read, so its titles were not read. The answer from 192.168.1.201:7878 could not be read.', $run->sentences('its titles were not read', 'their titles were not read'));
            self::assertNull($run->onlyOutages());
        }
    }

    /** A second app that is stopped is named in the same sentence, and the run is still a failed task. */
    public function testAStoppedAppAndOneThatAnsweredOnlyWithErrorsShareOneSentence(): void
    {
        $watch = $this->watch();
        $watch->begin();
        $watch->failed('sonarr_lab', ConnectionFailure::Refused);
        $watch->answeredWithError('radarr_lab', ConnectionFailure::ServiceError);

        self::assertSame(
            'Lab Sonarr and Lab Radarr could not be read, so they were not told about the changes. Lab Sonarr did not answer at 192.168.1.201:8989; nothing is accepting connections there. Lab Radarr at 192.168.1.201:7878 answered with an error of its own.',
            $watch->sentences(),
        );
        self::assertNull($watch->onlyOutages());
    }

    /** A task that names a connection in its own sentence leaves it out of this one. */
    public function testAConnectionTheTaskNamesItselfIsNamedOnce(): void
    {
        $watch = $this->watch();
        $watch->begin();
        $watch->failed('sonarr_lab', ConnectionFailure::Refused);
        $watch->answeredWithError('radarr_lab', ConnectionFailure::ServiceError);
        $watch->namedByTheTask(['radarr_lab']);

        self::assertSame('Lab Sonarr did not answer, so it was not told about the changes. Nothing is accepting connections at 192.168.1.201:8989.', $watch->sentences());
        self::assertNotNull($watch->onlyOutages(), 'The task says itself what its own connections leave.');
    }

    /** Whether the monitor has seen each connection answer since the run found it down. */
    private bool $answers = false;

    /** How many times the run read the monitor's state of a connection it holds down. */
    private int $monitorReads = 0;

    /** @param array<string, ConnectionOutage> $outages */
    private function watch(array $outages = [], ?SettableMonotonicClock $clock = null): ConnectionRunWatch
    {
        $connections = [
            'sonarr_lab' => new Connection('sonarr_lab', 'Lab Sonarr', 'sonarr', true, '192.168.1.201', 8989, false, '', 'k', ''),
            'radarr_lab' => new Connection('radarr_lab', 'Lab Radarr', 'radarr', true, '192.168.1.201', 7878, false, '', 'k', ''),
        ];
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): ?Connection => $connections[$key] ?? null);

        $ledger = self::createStub(ConnectionHealthLedger::class);
        $ledger->method('answeredSince')->willReturnCallback(function (): Result {
            $this->monitorReads++;

            return Result::successWithBool($this->answers);
        });

        return new ConnectionRunWatch(
            ConnectionReaches::with($ledger, self::createStub(Config::class), $outages),
            $registry,
            $clock ?? new SettableMonotonicClock(),
        );
    }
}
