<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\InProcessPathAnswerProbe;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LogClock;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Cleanup\TrashLocations;
use App\Library\Libraries\LibraryRepository;
use App\Library\Scanner\ScanWalkRecord;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Support\TaskTargetWait;
use App\Tasks\Execution\Support\TaskWaitFolders;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskStallDuty;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\System\FileCleanupSystemTask;
use App\Tasks\System\RereadMediaInfoSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\HeldPathAnswerPoller;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A running task whose share stops answering after it started gets "Waiting for <folder> to
 * answer" on its row from the background runner, and "Every folder answered" once the folder
 * answers, while its worker says nothing. A task that writes, or whose folder answers, is left
 * alone. A share that does not answer is a held poller, on real SQLite.
 */
final class TaskStallDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use AssertsResults;

    private const string SERIES = '/srv/library/media/Series/TV-MAIN-SD';
    private const string EPISODE = self::SERIES . '/Frasier (1993) {tvdb-77811}/Season 11/Frasier - S11E05.mkv';
    /** The key of Library Scan, which several system tasks run. */
    private const string LIBRARY_SCAN = 'bb3ab062';
    private const string TRASH = '/srv/library/media/Trash';

    private SqliteConnection $db;
    private TaskJobRepository $jobs;
    private TaskJobLifecycleRepository $lifecycle;
    private TaskLogRepository $taskLogs;
    private HeldPathAnswerPoller $poller;
    private ScanWalkRecord $walks;
    private SettableMonotonicClock $clock;
    private SpyLogger $logger;
    /** @var list<string> The lines published to the task's topic. */
    private array $published = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->logger = new SpyLogger();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $factory = new SqliteRunnerFactory();
        $this->jobs = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, $factory, $this->logger, taskRegistry: new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), );
        $this->lifecycle = new TaskJobLifecycleRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, $factory, $this->logger, new TaskQueueRepository($main, $factory, $this->logger, new TaskRegistry(), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), sameFile: new \App\Core\Files\SameFileOnDisk(null)), new \App\Tasks\Execution\History\JobListedFileRepository($main, $factory, $this->logger), self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class), \Tests\Support\Tasks\StoppedRunLogs::inDirectory(), self::createStub(\App\Tasks\Execution\Support\StoppedRunEvent::class), self::createStub(\App\Tasks\Execution\Support\ClosingRunUpdate::class), self::createStub(\App\Tasks\Jobs\UnfinishedFirstScans::class));
        $this->taskLogs = new TaskLogRepository($main, $this->logger, $factory);
        $this->poller = new HeldPathAnswerPoller();
        $this->clock = new SettableMonotonicClock();
        $this->walks = new ScanWalkRecord($this->createTemporaryDirectory('scan-walks') . '/' . ScanWalkRecord::DIRECTORY);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAQuietTaskOnASilentFolderSaysWhichFolderItWaitsFor(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $before = $this->row($id);
        $this->poller->hold(self::SERIES, 4.0);

        self::assertTrue($this->duty()->tick()->isSuccess());

        $after = $this->row($id);
        self::assertSame('Waiting for ' . self::SERIES . ' to answer, silent for 4 seconds.', $after['latest_log_line']);
        self::assertSame($before['updated_at'], $after['updated_at'], 'The worker\'s last write stays its own.');
        self::assertSame([$after['latest_log_line']], $this->published);
        self::assertSame(
            ['Task #' . $id . ', Re-read MediaInfo, is waiting for ' . self::SERIES . ' to answer. It has been silent for 4 seconds, and the task goes on when it answers.'],
            $this->logger->messagesAt(LogLevel::Notice),
        );
    }

    /**
     * The runner reads the folders of a quiet run's list a path at a time, so a list as long as a move
     * of 200,000 files never passes whole through its memory. Beside such a move the runner stopped at
     * each start with its 128 MB used up in the decode of the run's list.
     */
    public function testTheFoldersOfALongListAreReadWithoutHoldingTheList(): void
    {
        $targets = [];
        for ($i = 0; $i < 200_000; $i++) {
            $targets[] = sprintf('%s/Series %04d (2001)/Season %02d/Series %04d (2001) - S%02dE%02d - An Episode Title Here.mkv', self::SERIES, intdiv($i, 250), intdiv($i % 250, 25) + 1, intdiv($i, 250), intdiv($i % 250, 25) + 1, $i % 25 + 1);
        }
        $first = $targets[0];
        $id = $this->seedRunning(quietSeconds: 10, targets: $targets);
        unset($targets);
        $this->poller->hold(self::SERIES, 4.0);
        $duty = $this->duty();
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        self::assertSucceeded($duty->tick());

        $grew = memory_get_peak_usage() - $before;
        self::assertSame([[self::SERIES, $first]], array_column($this->poller->calls, 'paths'), 'The list is asked about through the library folder that holds it and its first file.');
        self::assertSame('Waiting for ' . self::SERIES . ' to answer, silent for 4 seconds.', $this->row($id)['latest_log_line']);
        self::assertLessThan(4 * 1024 * 1024, $grew, 'The tick held ' . intdiv($grew, 1024 * 1024) . ' MB, which grows with the list.');
    }

    /** Clean Up Tabularr Data names no target, and its trash folders are what a silent share holds it on. */
    public function testAQuietFileCleanupOnASilentTrashSaysItWaitsForTheTrash(): void
    {
        $id = $this->seedRunning(quietSeconds: 10, taskKey: TaskKeys::of(FileCleanupSystemTask::class), targets: []);
        $this->poller->hold(self::TRASH, 5.0);

        self::assertSucceeded($this->duty()->tick());

        self::assertSame([[self::TRASH]], array_column($this->poller->calls, 'paths'));
        self::assertSame('Waiting for ' . self::TRASH . ' to answer, silent for 5 seconds.', $this->row($id)['latest_log_line']);
    }

    /**
     * A plain scan names no target, and the walk's record names the library path it is in, so a
     * share cut while the walk is inside it is named while it waits. On a lab guest the walk
     * waited 254 s on NFS and the task log said only "Completed.".
     */
    public function testAQuietScanWithNoTargetSaysWhichLibraryPathItsWalkWaitsFor(): void
    {
        $id = $this->seedRunning(quietSeconds: 10, taskKey: self::LIBRARY_SCAN, targets: []);
        $this->walks->enter(self::SERIES);
        $this->poller->hold(self::SERIES, 6.0);

        self::assertSucceeded($this->duty()->tick());

        self::assertSame([[self::SERIES]], array_column($this->poller->calls, 'paths'));
        self::assertSame('Waiting for ' . self::SERIES . ' to answer, silent for 6 seconds.', $this->row($id)['latest_log_line']);
        self::assertStringContainsString('is waiting for ' . self::SERIES . ' to answer', implode("\n", $this->logger->messagesAt(LogLevel::Notice)));
    }

    /** A scan whose walk is between library paths, or done, has nothing to be named for. */
    public function testAQuietScanWhoseWalkIsInNoLibraryPathIsNotAsked(): void
    {
        $id = $this->seedRunning(quietSeconds: 10, taskKey: self::LIBRARY_SCAN, targets: []);
        $this->walks->enter(self::SERIES);
        $this->walks->leave();

        self::assertSucceeded($this->duty()->tick());

        self::assertSame('Worker started.', $this->row($id)['latest_log_line']);
    }

    /** A task that does not read the trash is not held on it. */
    public function testATaskThatDoesNotReadTheTrashIsNotAskedAboutIt(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $this->poller->hold(self::TRASH, 5.0);

        self::assertSucceeded($this->duty()->tick());

        self::assertSame([[self::SERIES, self::EPISODE]], array_column($this->poller->calls, 'paths'));
        self::assertSame('Worker started.', $this->row($id)['latest_log_line']);
    }

    public function testATaskWhoseWorkerWritesIsNotAsked(): void
    {
        $id = $this->seedRunning(quietSeconds: 0);
        $this->poller->hold(self::SERIES);

        self::assertSucceeded($this->duty()->tick());

        self::assertSame('Worker started.', $this->row($id)['latest_log_line']);
        self::assertSame([[]], array_column($this->poller->calls, 'paths'));
    }

    /** A slow file on a share that answers leaves its folder answering, so a slow task is not waiting. */
    public function testAQuietTaskWhoseFolderAnswersIsNotCalledWaiting(): void
    {
        $id = $this->seedRunning(quietSeconds: 600);

        self::assertSucceeded($this->duty()->tick());

        self::assertSame('Worker started.', $this->row($id)['latest_log_line']);
        self::assertSame([[self::SERIES, self::EPISODE]], array_column($this->poller->calls, 'paths'));
        self::assertSame([], $this->published);
    }

    /** A folder silent for less than the patience may only be slow to answer. */
    public function testAFolderSilentForLessThanThePatienceSaysNothingYet(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $this->poller->hold(self::SERIES, 0.25);

        self::assertSucceeded($this->duty()->tick());

        self::assertSame('Worker started.', $this->row($id)['latest_log_line']);
    }

    /**
     * The wait and the answer go into the task's own log, and the worker's flush at the end
     * of the run keeps them among its own lines in the order they happened.
     */
    public function testTheTasksOwnLogKeepsTheWaitAndTheAnswerAfterTheWorkerFlushes(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $duty = $this->duty();
        $this->poller->hold(self::SERIES, 4.0);
        self::assertSucceeded($duty->tick());
        $this->poller->release(self::SERIES);
        $this->clock->advance(3.0);
        self::assertSucceeded($duty->tick());

        $runnerLines = explode("\n", self::assertSucceeded($this->taskLogs->getJobLog($id)));
        self::assertCount(2, $runnerLines);
        self::assertStringContainsString('[TaskStallDuty] Task #' . $id . ', Re-read MediaInfo, is waiting for ' . self::SERIES . ' to answer.', $runnerLines[0]);
        self::assertStringContainsString('[TaskStallDuty] ' . self::SERIES . ' answers again, so task #' . $id . ' goes on.', $runnerLines[1]);

        $this->taskLogs->writeJobLog($id, implode("\n", [
            '[INFO] 2000-01-01 00:00:00.000 +00:00: [job=' . $id . ' pid=1 seq=1] Worker started.',
            '[INFO] 2999-01-01 00:00:00.000 +00:00: [job=' . $id . ' pid=1 seq=2] Completed: 24 checked.',
        ]));

        $log = explode("\n", self::assertSucceeded($this->taskLogs->getJobLog($id)));
        self::assertCount(4, $log);
        self::assertStringContainsString('Worker started.', $log[0]);
        self::assertSame($runnerLines, [$log[1], $log[2]], 'the runner\'s lines sit where they happened');
        self::assertStringContainsString('Completed: 24 checked.', $log[3]);
    }

    public function testTheLineFollowsTheSilenceAndSaysWhenTheFolderAnswers(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $duty = $this->duty();
        $this->poller->hold(self::SERIES, 4.0);
        self::assertSucceeded($duty->tick());
        $this->clock->advance(3.0);
        $this->poller->hold(self::SERIES, 64.0);
        self::assertSucceeded($duty->tick());
        self::assertSame('Waiting for ' . self::SERIES . ' to answer, silent for 1 minute.', $this->row($id)['latest_log_line']);

        $this->poller->release(self::SERIES);
        $this->clock->advance(3.0);
        self::assertSucceeded($duty->tick());

        self::assertSame(TaskStallDuty::ANSWERED_LINE, $this->row($id)['latest_log_line']);
        self::assertCount(3, $this->published);
        self::assertSame(
            [self::SERIES => 1, self::EPISODE => 3],
            $this->poller->opened,
            'A silent folder keeps its one question across passes.',
        );
        self::assertCount(2, $this->logger->messagesAt(LogLevel::Notice), 'One notice when it goes silent and one when it answers.');
    }

    /** The worker's own line wins: once it writes, the duty neither overwrites it nor follows up. */
    public function testAWorkerThatWritesAgainKeepsItsOwnLine(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $duty = $this->duty();
        $this->poller->hold(self::SERIES, 4.0);
        self::assertSucceeded($duty->tick());

        self::assertTrue($this->lifecycle->updateProgress($id, 'running', 40, 'Refreshing MediaInfo... 8 / 20')->isSuccess());
        $this->poller->release(self::SERIES);
        $this->clock->advance(3.0);
        self::assertSucceeded($duty->tick());

        self::assertSame('Refreshing MediaInfo... 8 / 20', $this->row($id)['latest_log_line']);
    }

    /** A folder whose question has not answered yet has not answered, however short its silence is. */
    public function testAFolderNotHeardYetIsNotTakenToHaveAnswered(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $duty = $this->duty();
        $this->poller->hold(self::SERIES, 4.0);
        self::assertSucceeded($duty->tick());

        $this->poller->hold(self::SERIES, 0.25);
        $this->clock->advance(3.0);
        self::assertSucceeded($duty->tick());

        self::assertSame('Waiting for ' . self::SERIES . ' to answer, silent for 4 seconds.', $this->row($id)['latest_log_line']);
    }

    /**
     * A folder whose child did not start was not asked, so a waiting task keeps its line and
     * is not told the folder answers, and a task not yet waiting gets no line.
     */
    public function testAFolderWhoseChildDidNotStartIsNeitherSilentNorAnswered(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $duty = $this->duty();
        $this->poller->hold(self::SERIES, 4.0);
        self::assertSucceeded($duty->tick());

        $this->poller->release(self::SERIES);
        $this->poller->leaveUnstarted(self::SERIES);
        $this->clock->advance(3.0);
        self::assertSucceeded($duty->tick());

        self::assertSame('Waiting for ' . self::SERIES . ' to answer, silent for 4 seconds.', $this->row($id)['latest_log_line']);
    }

    /** A worker that wrote once and went quiet again on the same silent folder gets the line back. */
    public function testAWorkerQuietAgainOnTheSameSilenceGetsTheLineBack(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $duty = $this->duty();
        $this->poller->hold(self::SERIES, 4.0);
        self::assertSucceeded($duty->tick());

        self::assertTrue($this->lifecycle->updateProgress($id, 'running', 40, 'Refreshing MediaInfo... 8 / 20')->isSuccess());
        $this->db->exec(sprintf("UPDATE jobs SET updated_at = '%s' WHERE id = %d", DbClock::fromTimestamp(time() - 5), $id));
        $this->clock->advance(3.0);
        self::assertSucceeded($duty->tick());

        self::assertSame('Waiting for ' . self::SERIES . ' to answer, silent for 4 seconds.', $this->row($id)['latest_log_line']);
    }

    /** A write against a worker's last write the duty did not see changes nothing. */
    public function testALineWrittenAgainstAStaleWorkerWriteGoesNowhere(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $seen = $this->row($id)['updated_at'];
        self::assertTrue($this->lifecycle->updateProgress($id, 'running', 40, 'Refreshing MediaInfo... 8 / 20')->isSuccess());
        $this->db->exec("UPDATE jobs SET updated_at = '2026-10-11 13:00:00' WHERE id = " . $id);

        $written = $this->lifecycle->updateQuietLine($id, $seen, 'Waiting for ' . self::SERIES . ' to answer, silent for 4 seconds.');

        self::assertSame([true, 0], [$written->isSuccess(), $written->getValue()]);
        self::assertSame('Refreshing MediaInfo... 8 / 20', $this->row($id)['latest_log_line']);
    }

    /** Stop ends the worker and the job, and a job that is no longer running gets no line. */
    public function testAJobThatIsNoLongerRunningGetsNoLine(): void
    {
        $id = $this->seedRunning(quietSeconds: 10);
        $this->db->exec("UPDATE jobs SET status = 'canceled' WHERE id = " . $id);
        $this->poller->hold(self::SERIES, 4.0);

        self::assertSucceeded($this->duty()->tick());

        self::assertSame('Worker started.', $this->row($id)['latest_log_line']);
    }

    public function testAPassWaitsForItsTickAndClosesItsQuestionsAtShutdown(): void
    {
        $duty = $this->duty();
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertSucceeded($duty->tick());
        $this->clock->advance(1.0);
        self::assertSame(2, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isNoOp());

        $duty->shutdown();

        self::assertSame(1, $this->poller->closes);
    }

    private function duty(): TaskStallDuty
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([self::SERIES]));
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturnCallback(function (int $jobId, TaskProgressEvent $event): Result {
            $this->published[] = Cast::toString($event->toArray()['message']);

            return Result::success();
        });

        $trash = self::createStub(TrashLocations::class);
        $trash->method('foldersHoldingTrash')->willReturn([self::TRASH]);

        return new TaskStallDuty(
            $this->jobs,
            $this->lifecycle,
            new TaskWaitFolders(
                new TaskTargetWait(
                    new PathAnswerWait(new InProcessPathAnswerProbe(), $this->logger),
                    new LibraryPathGuard($libraries, self::createStub(LoggerInterface::class), new ResultHandler($this->logger)),
                ),
                new TaskRegistry(),
                $trash,
                $this->walks,
            ),
            $this->poller,
            $publisher,
            $this->clock,
            new ResultHandler($this->logger),
            $this->logger,
            $this->taskLogs,
            new LogClock(self::createStub(Config::class)),
            new TaskRegistry(),
        );
    }

    /** @param list<string>|null $targets */
    private function seedRunning(int $quietSeconds, ?string $taskKey = null, ?array $targets = null): int
    {
        $taskKey ??= TaskKeys::of(RereadMediaInfoSystemTask::class);
        $created = $this->lifecycle->createJob(['result_snapshot' => TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), 'task_key' => $taskKey, 'target_paths' => $targets ?? [self::EPISODE]]);
        self::assertTrue($created->isSuccess());
        $id = $created->getValue();
        self::assertTrue($this->lifecycle->markRunning($id)->isSuccess());
        $pid = getmypid();
        self::assertIsInt($pid);
        self::assertTrue($this->lifecycle->updateWorkerPid($id, ProcessIdentity::of($pid))->isSuccess());
        self::assertTrue($this->lifecycle->updateProgress($id, 'running', 5, 'Worker started.')->isSuccess());
        $this->db->exec(sprintf("UPDATE jobs SET updated_at = '%s' WHERE id = %d", DbClock::fromTimestamp(time() - $quietSeconds), $id));

        return $id;
    }

    /** @return array{latest_log_line: string, updated_at: string} */
    private function row(int $id): array
    {
        $row = $this->db->querySingle('SELECT latest_log_line, updated_at FROM jobs WHERE id = ' . $id, true);
        self::assertIsArray($row);

        return [
            'latest_log_line' => Cast::toString($row['latest_log_line'] ?? ''),
            'updated_at'      => Cast::toString($row['updated_at'] ?? ''),
        ];
    }
}
