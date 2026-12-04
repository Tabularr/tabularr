<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Database\SqliteRunnerFactory;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Clock\WallClockSteps;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Pins the reconcile cadence independently of the system clock. */
final class TaskJobLifecycleMonotonicTest extends TestCase
{
    use AssertsResults;
    use CreatesMigratedJobDatabase;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../../Support/Clock/jobs-wall-clock.php';
        $this->createJobDatabase();
        WallClockSteps::$seconds = 2_000_000_000.0;
    }

    protected function tearDown(): void
    {
        WallClockSteps::$seconds = null;
        $this->closeJobDatabase();
    }

    /** A clock step cannot postpone or bypass the throttle between orphan sweeps. */
    #[DataProvider('wallSteps')]
    public function testReconcileUsesElapsedTimeAcrossWallClockSteps(float $wallStep): void
    {
        $clock = new SettableMonotonicClock(0.0);
        $factory = new SqliteRunnerFactory();
        $repository = new TaskJobLifecycleRepository(
            $clock,
            $this->library,
            $factory,
            $this->logger,
            new TaskQueueRepository($this->library, $factory, $this->logger, new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), sameFile: new \App\Core\Files\SameFileOnDisk(null)),
            new \App\Tasks\Execution\History\JobListedFileRepository($this->library, $factory, $this->logger),
            self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class),
            \Tests\Support\Tasks\StoppedRunLogs::inDirectory(),
            self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class),
            self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class),
            self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class),
        );
        $this->db->exec("UPDATE jobs SET updated_at = '2000-01-01 00:00:00' WHERE id = 1");
        self::assertSame(1, self::assertSucceeded($repository->reconcileOrphanedActiveJobs()));
        $this->db->exec("UPDATE jobs SET status = 'running', updated_at = '2000-01-01 00:00:00' WHERE id = 1");

        $clock->advance(SettingsRegistry::ORPHANED_JOB_RECONCILE_INTERVAL_SECONDS - 0.25);
        WallClockSteps::$seconds += $wallStep;
        self::assertSame(0, self::assertSucceeded($repository->reconcileOrphanedActiveJobs()));
        self::assertSame('running', $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'));

        $clock->advance(0.25);
        self::assertSame(1, self::assertSucceeded($repository->reconcileOrphanedActiveJobs()));
        self::assertSame('failed', $this->db->querySingle('SELECT status FROM jobs WHERE id = 1'));

        $this->db->exec("UPDATE jobs SET status = 'running', updated_at = '2000-01-01 00:00:00' WHERE id = 1");
        $clock->advance(1.0);
        self::assertSame(1, self::assertSucceeded($repository->reconcileOrphanedActiveJobs(true)));
        $this->db->exec("UPDATE jobs SET status = 'running', updated_at = '2000-01-01 00:00:00' WHERE id = 1");
        $clock->advance(SettingsRegistry::ORPHANED_JOB_RECONCILE_INTERVAL_SECONDS - 1.0);
        self::assertSame(1, self::assertSucceeded($repository->reconcileOrphanedActiveJobs()));
    }

    /** @return iterable<string, array{float}> */
    public static function wallSteps(): iterable
    {
        yield 'backward' => [-3600.0];
        yield 'forward' => [3600.0];
        yield 'unchanged' => [0.0];
    }
}
