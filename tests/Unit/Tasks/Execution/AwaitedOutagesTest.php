<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\UnreadConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\AwaitedOutages;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\AwaitedOutageRepository;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/**
 * A run that could not read a connection before the connection monitor found it down, over the real
 * database and the monitor's own ledger, with each probe and each run at a chosen second.
 *
 * Mirrors: src/Tasks/Execution/AwaitedOutages.php and src/Tasks/Jobs/AwaitedOutageRepository.php
 */
final class AwaitedOutagesTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    private ConnectionHealthLedger $ledger;
    private AwaitedOutages $awaited;

    /** @var list<string> the events that were sent */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->exec('DELETE FROM jobs');
        $this->ledger = new ConnectionHealthLedger($this->library, new SqliteRunnerFactory(), $this->logger);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, MercureEvent $event): Result {
            $this->sent[] = $event->eventType();

            return Result::success();
        });
        $this->awaited = new AwaitedOutages(new AwaitedOutageRepository($this->library, new SqliteRunnerFactory(), $this->logger), $publisher, new ResultHandler($this->logger));
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /**
     * Each step is a probe, as "sonarr up 10", or the end of a run that met connections down, as
     * "run 1: sonarr 12, radarr 14".
     *
     * @param list<string> $steps
     */
    #[DataProvider('courses')]
    public function testStatusCountsARunUntilTheMonitorHoldsTheOutageItMet(array $steps, int $counted): void
    {
        foreach ($steps as $step) {
            $this->step($step);
        }

        self::assertSame($counted, $this->counted());
        self::assertSame('completed_with_errors', $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'), 'The run itself stays as it ended.');
    }

    /** @return iterable<string, array{list<string>, int}> */
    public static function courses(): iterable
    {
        yield 'the monitor has not asked again yet' => [['sonarr up 10', 'run 1: sonarr 12'], 1];
        yield 'one failed probe is no finding' => [['sonarr up 10', 'run 1: sonarr 12', 'sonarr down 20'], 1];
        yield 'the second failed probe finds the outage' => [['sonarr up 10', 'run 1: sonarr 12', 'sonarr down 20', 'sonarr down 30'], 0];
        yield 'the connection is back' => [['sonarr up 10', 'run 1: sonarr 12', 'sonarr down 20', 'sonarr down 30', 'sonarr up 40', 'sonarr up 50'], 0];
        yield 'a run between the two probes' => [['sonarr up 10', 'sonarr down 20', 'run 1: sonarr 22', 'sonarr down 30'], 0];
        yield 'a service that restarted between two probes' => [['sonarr up 10', 'run 1: sonarr 12', 'sonarr up 20'], 1];
        yield 'a probe answered between the run and the outage' => [['sonarr up 10', 'run 1: sonarr 12', 'sonarr up 20', 'sonarr down 30', 'sonarr down 40'], 1];
        yield 'an outage that began and ended while the run worked' => [['sonarr up 10', 'sonarr down 20', 'sonarr down 30', 'sonarr up 40', 'run 1: sonarr 12'], 0];
        yield 'two outages while the run worked, the first of which it met' => [['sonarr up 10', 'sonarr down 20', 'sonarr down 30', 'sonarr up 40', 'sonarr down 41', 'sonarr down 42', 'run 1: sonarr 12'], 0];
        yield 'a fault after the outage was over' => [['sonarr up 10', 'sonarr down 20', 'sonarr down 30', 'sonarr up 40', 'run 1: sonarr 45'], 1];
        yield 'a connection that never answered' => [['run 1: sonarr 12', 'sonarr down 20', 'sonarr down 30'], 0];
        yield 'one of two connections was found' => [['sonarr up 10', 'radarr up 11', 'run 1: sonarr 12, radarr 13', 'sonarr down 20', 'radarr down 21', 'sonarr down 30'], 1];
        yield 'both were found, one after the other' => [['sonarr up 10', 'radarr up 11', 'run 1: sonarr 12, radarr 13', 'sonarr down 20', 'sonarr down 30', 'sonarr up 40', 'radarr down 41', 'radarr down 42'], 0];
        yield 'one was found and the other answered' => [['sonarr up 10', 'radarr up 11', 'run 1: sonarr 12, radarr 13', 'sonarr down 20', 'radarr up 21', 'sonarr down 30', 'radarr down 31', 'radarr down 41'], 1];
        yield 'two runs met one outage' => [['sonarr up 10', 'run 1: sonarr 12', 'run 2: sonarr 15', 'sonarr down 20', 'sonarr down 30'], 0];
        yield 'the second of two runs met another fault' => [['sonarr up 10', 'run 1: sonarr 12', 'sonarr down 20', 'sonarr down 30', 'sonarr up 40', 'run 2: sonarr 45', 'sonarr up 50'], 1];
        yield 'the connection asks another address now' => [['sonarr up 10', 'run 1: sonarr 12', 'sonarr/new down 20', 'sonarr/new down 30'], 1];
    }

    /** The pages hear of it when a check changed what Status shows, and of no other check. */
    public function testThePagesAreToldWhenACheckChangesWhatStatusShows(): void
    {
        $this->step('sonarr up 10');
        $this->step('run 1: sonarr 12');
        $this->step('sonarr down 20');
        self::assertSame([], $this->sent);

        $this->step('sonarr down 30');
        self::assertSame([MercureEvents::HEALTH_CHANGED], $this->sent);

        $this->step('sonarr down 40');
        self::assertCount(1, $this->sent);

        $this->step('sonarr up 50');
        self::assertCount(2, $this->sent, 'The connection is named no more.');
    }

    /** Nothing stays behind once a run is judged, whichever way. */
    public function testARunThatWasJudgedWaitsNoMore(): void
    {
        foreach (['sonarr up 10', 'radarr up 10', 'run 1: sonarr 12', 'run 2: radarr 12', 'radarr up 20', 'sonarr down 20', 'sonarr down 30'] as $step) {
            $this->step($step);
        }

        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.job_awaited_outages'));
        self::assertNull($this->db->querySingle('SELECT failure_cause FROM jobs WHERE id = 2'));
        self::assertSame('unavailable_connection', $this->db->querySingle('SELECT failure_cause FROM jobs WHERE id = 1'));
    }

    /** A dismissal covers the runs up to the newest one the row counted, and a run judged later changes nothing in it. */
    public function testADismissedRowCountsTheRightRunsAfterARunWasJudged(): void
    {
        foreach (['sonarr up 10', 'run 1: sonarr 12', 'run 2: sonarr 13', 'sonarr down 20'] as $step) {
            $this->step($step);
        }
        $this->step('run 3: radarr 22');
        self::assertSame(3, $this->counted());
        $dismissed = 2;
        self::assertSame(1, $this->counted($dismissed), 'Run 3 is newer than the dismissal.');

        $this->step('sonarr down 30');
        self::assertSame(1, $this->counted(), 'Only the run the outage does not explain is left.');
        self::assertSame(1, $this->counted($dismissed));
        self::assertSame(0, $this->counted(3));
    }

    private function step(string $step): void
    {
        if (preg_match('/^run (\d+): (.+)$/', $step, $run) === 1) {
            $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES ({$run[1]}, 'scan', 'completed_with_errors')");
            $waiting = [];
            foreach (explode(', ', $run[2]) as $met) {
                [$connection, $second] = explode(' ', $met);
                $waiting[] = new UnreadConnection($connection, 'print', self::at($second));
            }
            $this->awaited->keep((int) $run[1], $waiting);

            return;
        }
        [$connection, $state, $second] = explode(' ', $step);
        [$id, $print] = [...explode('/', $connection), 'print'];
        $observed = $this->ledger->observe($id, $print, $state === 'up' ? null : 'refused', self::at($second), 2);
        self::assertTrue($observed->isSuccess(), $observed->getMessage());
        $this->awaited->checked($observed->getValue());
    }

    private static function at(string $second): string
    {
        return '2026-12-19 10:00:' . $second;
    }

    private function counted(int $sinceId = 0): int
    {
        $jobs = new TaskJobRepository(new SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), new TaskRegistry());
        $snapshot = $jobs->alertableFailureSnapshot($sinceId);
        self::assertTrue($snapshot->isSuccess());

        return $snapshot->getValue()['count'];
    }
}
