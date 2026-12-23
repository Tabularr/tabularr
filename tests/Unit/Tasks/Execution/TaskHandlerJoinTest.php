<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Background\RunnerStartupWait;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\FileUse\WriterHandoverRegistry;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Services\WorkFolderService;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\StartupWaitDuty;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\CompressUpdateBackupsSystemTask;
use App\Tasks\System\RebuildFileAddedDatesLauncher;
use App\Tasks\System\RebuildFileAddedDatesSystemTask;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Services\RebuildTitleMetadataTaskLauncher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\StoppedRunLogs;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Which waiting job a launch joins, over real `jobs` rows.
 *
 * A launch that joins a job is never run itself, so the job must do all the launch asked for:
 * wait until the launch's files settle, and know the file its caller has finished writing.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskHandlerJoinTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string FOLDER = '/media/Movies/Mother (2009)';
    private const string FILE = self::FOLDER . '/Mother (2009).en.srt';

    private SqliteConnection $db;
    private TaskHandler $handler;
    private TaskJobLifecycleRepository $lifecycle;

    /** The clock of the startup wait, made with the first wait of a test. */
    private ?SettableMonotonicClock $monotonic = null;

    /** The file that holds the runner's first start. */
    private ?string $waitFile = null;

    /** How many times the queue was drained. */
    private int $drains = 0;

    /** @var list<array{int, string, ?string}> Each run's event the open pages were sent, as its id, status, and line. */
    private array $published = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $factory = new SqliteRunnerFactory();
        $results = new ResultHandler($logger);
        $registry = new TaskRegistry();
        $queue = new TaskQueueRepository($main, $factory, $logger, $registry, $results, sameFile: new \App\Core\Files\SameFileOnDisk(null));
        $lifecycle = new TaskJobLifecycleRepository(new SystemMonotonicClock(), $main, $factory, $logger, $queue, new JobListedFileRepository($main, $factory, $logger), self::createStub(TaskEndNotifier::class), StoppedRunLogs::inDirectory(), self::createStub(StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
        $this->lifecycle = $lifecycle;
        $gate = self::createStub(QueuedJobGate::class);
        $gate->method('claimNextEligible')->willReturnCallback(function (): null {
            $this->drains++;

            return null;
        });
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(4);
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturnCallback(function (int $jobId, string $taskKey, string $status, int $percent = 0, ?string $message = null): Result {
            $this->published[] = [$jobId, $status, $message];

            return Result::success();
        });
        $publisher->method('publishJobStartMoved')->willReturnCallback(function (int $jobId): Result {
            $this->published[] = [$jobId, 'start moved', null];

            return Result::success();
        });

        $this->handler = new TaskHandler(
            $registry,
            new TaskJobRepository(new SystemMonotonicClock(), $main, $factory, $logger, $results, $registry),
            $lifecycle,
            $queue,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            self::createStub(MediaFileRepository::class),
            $results,
            $logger,
            $publisher,
            $config,
            $gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            LibraryPathGuardFactory::withRoots(['/media']),
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * @param list<string> $paths
     * @return array<string, mixed>
     */
    private static function input(array $paths, bool $handover): array
    {
        return [
            'task_key' => TaskKeys::of(CleanSubtitleFiles::class),
            'target_paths' => $paths,
            'trigger_source' => 'bazarr',
            'writer_handover' => $handover,
            'options' => [],
        ];
    }

    /** @param Result<mixed> $launched */
    private static function jobIdOf(Result $launched): int
    {
        return Cast::toInt(Cast::toStringKeyedArray(self::assertSucceeded($launched))['job_id'] ?? 0);
    }

    /** @param list<string> $paths */
    private function launchNow(array $paths, bool $handover = false): int
    {
        return self::jobIdOf($this->handler->launch(self::input($paths, $handover)));
    }

    private function launchAfterTheWait(): int
    {
        return self::jobIdOf($this->handler->launchDelayed(self::input([self::FOLDER], false), SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS));
    }

    private function queuedSecondsAgo(int $jobId, int $seconds): void
    {
        self::assertTrue($this->db->exec(sprintf("UPDATE jobs SET queued_at = '%s' WHERE id = %d", DbClock::fromTimestamp(time() - $seconds), $jobId)));
    }

    /** A job that may start now would reach the file too early, so the folder's launch waits on its own. */
    public function testAFolderThatWaitsNeverJoinsAJobNobodyDelayed(): void
    {
        $now = $this->launchNow([self::FOLDER]);

        $waiting = $this->launchAfterTheWait();

        self::assertNotSame($now, $waiting);
        self::assertNotNull($this->db->querySingle('SELECT not_before FROM jobs WHERE id = ' . $waiting));
    }

    /** The second of two waiting folders joins the first, whatever else waits for the folder. */
    public function testARepeatJoinsTheFolderThatWaits(): void
    {
        $this->launchNow([self::FOLDER]);
        $waiting = $this->launchAfterTheWait();

        self::assertSame($waiting, $this->launchAfterTheWait());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
    }

    /**
     * 690 1: a folder's run whose start has come, waiting behind another run, has a card in Active
     * Now, a chip, and a place in the top bar's count. A repeat call for the folder moves its start
     * later, so the open pages are told at once and leave it out until then.
     */
    public function testARepeatThatMovesTheStartOfADueRunTellsTheOpenPages(): void
    {
        $running = $this->launchNow([self::FOLDER]);
        self::assertTrue($this->db->exec("UPDATE jobs SET status = 'running' WHERE id = " . $running));
        $waiting = $this->launchAfterTheWait();
        self::assertTrue($this->db->exec(sprintf("UPDATE jobs SET not_before = '%s' WHERE id = %d", DbClock::fromTimestamp(time() - 5), $waiting)));
        $this->published = [];

        self::assertSame($waiting, $this->launchAfterTheWait());

        $startsAt = DbClock::parse(Cast::toString($this->db->querySingle('SELECT not_before FROM jobs WHERE id = ' . $waiting)));
        self::assertNotNull($startsAt);
        self::assertGreaterThan(time(), $startsAt, 'The repeat did not move the run\'s start.');
        self::assertSame([[$waiting, 'start moved', null]], $this->published, 'The open pages were not told the run waits again.');
    }

    /** A repeat that leaves the start where it was changes nothing a page shows, so nothing is sent. */
    public function testARepeatThatKeepsTheStartTellsNothing(): void
    {
        $waiting = $this->launchAfterTheWait();
        self::assertTrue($this->db->exec(sprintf("UPDATE jobs SET not_before = '%s' WHERE id = %d", DbClock::fromTimestamp(time() + SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS + 60), $waiting)));
        $this->published = [];

        self::assertSame($waiting, $this->launchAfterTheWait());

        self::assertSame([], $this->published);
    }

    /**
     * The cap starts a job before a late call's files settle, so that call is a job of its own,
     * and the calls after it join that one.
     */
    public function testACallPastTheCapIsAJobOfItsOwn(): void
    {
        $first = $this->launchAfterTheWait();
        $this->queuedSecondsAgo($first, SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_CAP_SECONDS - 30);
        self::assertTrue($this->db->exec(sprintf("UPDATE jobs SET not_before = '%s' WHERE id = %d", DbClock::fromTimestamp(time() + 30), $first)));

        $late = $this->launchAfterTheWait();

        self::assertNotSame($first, $late);
        self::assertSame($late, $this->launchAfterTheWait());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
    }

    /**
     * A person who starts a task is never held by a start Tabularr delayed by itself, as the run
     * an update queues for after the startup wait, so their launch queues a job of its own.
     */
    public function testAPersonsLaunchNeverJoinsAJobThatWaits(): void
    {
        $input = ['task_key' => TaskKeys::of(CompressUpdateBackupsSystemTask::class), 'trigger_source' => 'auto'];
        $waiting = self::jobIdOf($this->handler->launchDelayed($input, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS));

        $person = self::jobIdOf($this->handler->launch(['trigger_source' => 'manual'] + $input));

        self::assertNotSame($waiting, $person, 'The person\'s run joined the run that waits.');
        self::assertSame('', Cast::toString($this->db->querySingle('SELECT not_before FROM jobs WHERE id = ' . $person)));
    }

    /**
     * A person who turns a media server on or off in the first minutes after startup waits for none
     * of the startup wait: the save's dating starts the run Tabularr queued for after the wait, as
     * one run, rather than join it and wait with it.
     */
    public function testASavesDatingStartsTheRunThatWaitsForTheStartupWait(): void
    {
        $waiting = $this->launchForAfterStartup(RebuildFileAddedDatesSystemTask::class, []);
        $this->drains = 0;
        $fileDates = self::createConfiguredStub(FileAddedDatesOwed::class, ['anyOwed' => Result::successWithBool(true)]);

        $saved = self::jobIdOf((new RebuildFileAddedDatesLauncher($fileDates, $this->handler, new TaskRegistry()))->launchWhenOwed());

        $this->assertStartsNow($waiting, $saved);
    }

    /** The merge the same save queues starts the waiting merge too, so it follows the dating at once. */
    public function testASavesMergeStartsTheMergeThatWaitsForTheStartupWait(): void
    {
        $waiting = $this->launchForAfterStartup(RebuildTitleMetadataSystemTask::class, [RebuildTitleMetadataSystemTask::OWED_ONLY => true]);
        $this->drains = 0;
        $owed = self::createConfiguredStub(MediaTitleOwedMergeRepository::class, ['anyOwed' => Result::successWithBool(true)]);
        $launcher = new RebuildTitleMetadataTaskLauncher($this->handler, new TaskRegistry(), $owed, self::createStub(ShownEpisodeRepository::class));

        $this->assertStartsNow($waiting, self::jobIdOf($launcher->launchForTitlesWaiting()));
    }

    /**
     * A run queued as {@see \App\Tasks\System\ConnectionUseOwedDuty} queues one right after startup.
     *
     * @param class-string $task
     * @param array<string, mixed> $options
     */
    private function launchForAfterStartup(string $task, array $options): int
    {
        $waiting = self::jobIdOf($this->handler->launchDelayed([
            'task_key'       => TaskKeys::of($task),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            ...($options === [] ? [] : ['options' => $options]),
            'target_summary' => 'What a stopped run or an update left waiting.',
            TaskJob::STARTUP_WAIT_OPTION => true,
        ], SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS));
        $startsAt = DbClock::parse(Cast::toString($this->db->querySingle('SELECT not_before FROM jobs WHERE id = ' . $waiting)));
        self::assertNotNull($startsAt);
        self::assertGreaterThan(time() + 60, $startsAt, 'The run waits for the startup wait.');

        return $waiting;
    }

    private function assertStartsNow(int $waiting, int $saved): void
    {
        self::assertSame($waiting, $saved, 'The save\'s launch queued a second run.');
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
        $startsAt = DbClock::parse(Cast::toString($this->db->querySingle('SELECT not_before FROM jobs WHERE id = ' . $waiting)));
        self::assertNotNull($startsAt);
        self::assertLessThanOrEqual(time(), $startsAt, 'The run still waits for the startup wait.');
        self::assertSame(TaskHandler::BROUGHT_FORWARD_LINE, $this->db->querySingle('SELECT latest_log_line FROM jobs WHERE id = ' . $waiting));
        self::assertGreaterThan(0, $this->drains, 'Nothing started the run that was brought forward.');
        // A run that waited for its start time had no card or count on any page, so a run brought
        // forward is announced and shows at once, even when it then waits behind another run.
        self::assertContains([$waiting, 'queued', TaskHandler::BROUGHT_FORWARD_LINE], $this->published, 'The open pages were not told the run is due.');
    }

    /**
     * A save that changes which source wins, as the metadata precedence or the original-title setting
     * does, queues a merge of every title. That merge never joins the merge of owed titles that waits
     * for the startup wait, because their options differ, so the person's merge starts at once.
     */
    public function testAWholeMergeASaveQueuesIsNotHeldByTheMergeThatWaitsForTheStartupWait(): void
    {
        $waiting = $this->launchForAfterStartup(RebuildTitleMetadataSystemTask::class, [RebuildTitleMetadataSystemTask::OWED_ONLY => true]);
        $launcher = new RebuildTitleMetadataTaskLauncher($this->handler, new TaskRegistry(), self::createStub(MediaTitleOwedMergeRepository::class), self::createStub(ShownEpisodeRepository::class));

        $saved = self::jobIdOf($launcher->launch());

        self::assertNotSame($waiting, $saved, 'The save\'s merge joined the merge that waits.');
        self::assertSame('', Cast::toString($this->db->querySingle('SELECT not_before FROM jobs WHERE id = ' . $saved)), 'The save\'s merge waits.');
    }

    /**
     * Tabularr restarts while runs wait in the queue. At the first start of the runner in the new launch,
     * the start of each run Tabularr queued by itself moves to the end of the new startup wait, whether it
     * waited for the earlier wait or for a worker, and so does a schedule's. A run a person started and one
     * another app asked for keep theirs, and a runner that a recycle starts moves nothing.
     */
    public function testARestartMovesTheStartOfTheRunsTabularrQueuedByItself(): void
    {
        $queue = $this->queueAtARestart();
        $wait = $this->startupWait();
        $wait->begin();
        $this->published = [];

        self::assertTrue($this->duty($wait)->tick()->isSuccess());

        foreach (['held', 'waits for a worker', 'schedule'] as $kind) {
            self::assertEqualsWithDelta(time() + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, (int) $this->startOf($queue[$kind]), 2, $kind);
            self::assertContains([$queue[$kind], 'start moved', null], $this->published, $kind);
        }
        self::assertNull($this->startOf($queue['person']));
        self::assertEqualsWithDelta(time() + 90, (int) $this->startOf($queue['webhook']), 2);

        $this->db->exec("UPDATE jobs SET not_before = datetime('now', '+30 seconds') WHERE id = " . $queue['held']);
        $successor = $this->startupWait();
        $successor->begin();
        self::assertTrue($this->duty($successor)->tick()->isNoOp());
        self::assertEqualsWithDelta(time() + 30, (int) $this->startOf($queue['held']), 2, 'a recycled runner keeps the wait');
    }

    /**
     * A clock set back by an hour while the wait lasts leaves each held run an hour more to wait. Once the
     * wait has ended by the monotonic clock, the runs it alone held start, and a start another app chose stays.
     */
    public function testAClockSetBackHoldsNoRunPastTheStartupWait(): void
    {
        $queue = $this->queueAtARestart();
        $wait = $this->startupWait();
        $wait->begin();
        $duty = $this->duty($wait);
        self::assertTrue($duty->tick()->isSuccess());
        $this->db->exec("UPDATE jobs SET not_before = datetime(not_before, '+3600 seconds') WHERE not_before IS NOT NULL");
        self::assertNotNull($this->monotonic);
        $this->monotonic->advance(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 1);
        self::assertTrue($duty->tick()->isNoOp(), 'the wait has a second left');
        self::assertSame(1, $duty->secondsUntilNextTick());
        $this->drains = 0;
        $this->monotonic->advance(1);

        self::assertTrue($duty->tick()->isSuccess());

        foreach (['held', 'waits for a worker', 'schedule'] as $kind) {
            self::assertLessThanOrEqual(time(), (int) $this->startOf($queue[$kind]), $kind);
        }
        self::assertGreaterThan(0, $this->drains);
        self::assertGreaterThan(time() + 3600, (int) $this->startOf($queue['webhook']));
        self::assertGreaterThan(60, $duty->secondsUntilNextTick(), 'nothing is left for the duty to do');
    }

    /** A run that went back to the queue looks again when its own work falls due, so the startup wait has no part in its start. */
    public function testARunThatWentBackToTheQueueKeepsTheStartItChose(): void
    {
        $id = $this->queueAtARestart()['held'];
        $this->db->exec("UPDATE jobs SET status = 'running' WHERE id = " . $id);
        self::assertTrue(self::assertSucceeded($this->lifecycle->returnToQueue($id, DbClock::fromTimestamp(time() + 60), 'This run looks again.')));
        $wait = $this->startupWait();
        $wait->begin();
        $this->duty($wait)->tick()->log(self::createStub(ResultHandler::class), __METHOD__);

        self::assertEqualsWithDelta(time() + 60, (int) $this->startOf($id), 2);
    }

    /** @return array<string, int> A queue as a restart finds it, each kind of run by its id. */
    private function queueAtARestart(): array
    {
        $held = $this->launchForAfterStartup(CompressUpdateBackupsSystemTask::class, []);
        $worker = $this->launchForAfterStartup(RebuildFileAddedDatesSystemTask::class, []);
        $this->db->exec("UPDATE jobs SET not_before = datetime('now', '-60 seconds') WHERE id = " . $worker);
        $input = static fn(string $source, string $path): array => ['task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'target_paths' => [$path], 'trigger_source' => $source];

        return [
            'held' => $held,
            'waits for a worker' => $worker,
            'schedule' => self::jobIdOf($this->handler->launch($input('schedule', self::FOLDER . '/1.srt'))),
            'person' => self::jobIdOf($this->handler->launch($input('manual', self::FOLDER . '/2.srt'))),
            'webhook' => self::jobIdOf($this->handler->launchDelayed($input('bazarr', self::FOLDER . '/3.srt'), 90)),
        ];
    }

    private function startOf(int $jobId): ?int
    {
        return DbClock::parse(Cast::toString($this->db->querySingle('SELECT not_before FROM jobs WHERE id = ' . $jobId)));
    }

    /** The startup wait of one launch, as each runner process of it builds it. */
    private function startupWait(): RunnerStartupWait
    {
        $this->monotonic ??= new SettableMonotonicClock(5_000.0);
        $this->waitFile ??= $this->createTemporaryDirectory('runner-start') . '/' . RunnerStartupWait::FILE_NAME;

        return new RunnerStartupWait($this->waitFile, 'launch', time(...), $this->monotonic);
    }

    private function duty(RunnerStartupWait $wait): StartupWaitDuty
    {
        return new StartupWaitDuty($wait, $this->handler, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class));
    }

    /** A caller that wrote the file again vouches for what it wrote, so the job it joins does too. */
    public function testAJoinedJobVouchesForTheFileAsTheNewestCallLeftIt(): void
    {
        $first = $this->launchNow([self::FILE], handover: true);
        $this->queuedSecondsAgo($first, 600);

        self::assertSame($first, $this->launchNow([self::FILE], handover: true));

        self::assertTrue($this->vouches($first, self::FILE, time()));
    }

    /** A job its caller vouched for nothing on takes the declaration of the launch that joins it. */
    public function testAJoinedJobTakesTheDeclaration(): void
    {
        $first = $this->launchNow([self::FILE]);

        self::assertSame($first, $this->launchNow([self::FILE], handover: true));

        self::assertTrue($this->vouches($first, self::FILE, time()));
    }

    /** A declaration names one file, and a job on several would spread it, so the launch queues its own. */
    public function testALaunchThatVouchesForOneFileJoinsNoJobOnSeveral(): void
    {
        $several = $this->launchNow([self::FILE, self::FOLDER . '/Other.srt'], handover: true);
        $this->queuedSecondsAgo($several, 600);

        $own = $this->launchNow([self::FILE], handover: true);

        self::assertNotSame($several, $own);
        self::assertTrue($this->vouches($own, self::FILE, time()));
        self::assertFalse($this->vouches($several, self::FOLDER . '/Other.srt', time()));
    }

    /** A launch that vouches for nothing leaves the job's own declaration as it was. */
    public function testALaunchThatVouchesForNothingRenewsNothing(): void
    {
        $first = $this->launchNow([self::FILE], handover: true);
        $this->queuedSecondsAgo($first, 600);

        self::assertSame($first, $this->launchNow([self::FILE]));

        self::assertFalse($this->vouches($first, self::FILE, time()));
        self::assertTrue($this->vouches($first, self::FILE, time() - 600));
    }

    /** Whether the job's run takes a file changed at `$mtime` for one its caller finished. */
    private function vouches(int $jobId, string $path, int $mtime): bool
    {
        $row = $this->db->querySingle('SELECT writer_handover, target_paths_json, queued_at FROM jobs JOIN job_inputs ON job_id = id WHERE id = ' . $jobId, true);
        self::assertIsArray($row);
        $registry = new WriterHandoverRegistry();
        $registry->initializeFromJob(
            Cast::toBool($row['writer_handover']),
            Cast::toStringList(json_decode(Cast::toString($row['target_paths_json']), true)),
            Cast::toString($row['queued_at']),
        );

        return $registry->isHandedOver($path, $mtime);
    }
}
