<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventBuffer;
use App\Core\Events\EventFlusher;
use App\Core\Events\EventRepository;
use App\Core\Events\EventType;
use App\Core\Events\FlushedEventsAnnouncer;
use App\Core\Events\OutboxFlush;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\User\Convert\ConvertToMp4;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TaskProgressReporterTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private ?SqliteConnection $db = null;

    protected function tearDown(): void
    {
        $this->db?->close();
    }

    /**
     * A run's start row and its warnings reach `runtime.events` while it runs: the start
     * with the first progress write, a warning within the flush interval after it.
     */
    public function testARunsEventsLandWhileItRuns(): void
    {
        $buffer = new EventBuffer();
        $flusher = new EventFlusher(
            $buffer,
            $this->eventRepository(),
            $this->announcer(),
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new SystemMonotonicClock(),
        );
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('updateProgress')->willReturn(Result::success());
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishTaskEvent')->willReturn(Result::success());
        $clock = new SettableMonotonicClock();
        $reporter = new TaskProgressReporter($clock, $jobs, $mercure, self::createStub(ResultHandler::class), 1, TaskKeys::scan('scan'), null, $flusher);

        $buffer->beginJobScope(1);
        $buffer->record(EventType::TaskStarted, "Started 'Library Scan' on 11 folders.", 'task-worker', 789155);
        $reporter->emit('running', 5, 'Worker started for Library Scan.');
        self::assertSame(['task.started'], $this->storedKinds());

        $clock->advance(5.0);
        $buffer->write(new LogRecord(LogLevel::Warning, 'Cannot read file stats, skipping: /media/a.mkv', 't', 'task-worker', 789155, 'LibraryScanner'));
        $reporter->emit('running', 20, 'Walking the library.');
        self::assertSame(['task.started'], $this->storedKinds(), 'inside the interval the warning waits');

        $clock->advance(SettingsRegistry::EVENTS_RUN_FLUSH_INTERVAL_SECONDS);
        $reporter->emit('running', 21, 'Walking the library.');
        self::assertSame(['task.started', 'warning'], $this->storedKinds());

        $clock->advance(SettingsRegistry::EVENTS_RUN_FLUSH_INTERVAL_SECONDS);
        $buffer->record(EventType::TaskFinished, 'Scanned 3 files.', 'task-worker', 789155);
        $reporter->emit('completed', 100, 'Done');
        self::assertSame(['task.started', 'warning'], $this->storedKinds(), 'the closing row is the worker flush\'s');
    }

    /**
     * A warning logged inside a transaction could not land as it was logged, so the next
     * progress write lands it without waiting out the flush interval.
     */
    public function testAWaitingFaultLandsOnTheNextProgressWrite(): void
    {
        $buffer = new EventBuffer();
        $clock = new SettableMonotonicClock();
        $flusher = new EventFlusher(
            $buffer,
            $this->eventRepository(),
            $this->announcer(),
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $clock,
        );
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('updateProgress')->willReturn(Result::success());
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishTaskEvent')->willReturn(Result::success());
        $reporter = new TaskProgressReporter($clock, $jobs, $mercure, self::createStub(ResultHandler::class), 1, TaskKeys::scan('scan'), null, $flusher);
        $buffer->beginJobScope(1);
        $buffer->record(EventType::TaskStarted, "Started 'Library Scan' on 11 folders.", 'task-worker', 789155);
        $reporter->emit('running', 5, 'Worker started for Library Scan.');

        self::assertNotNull($this->db);
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'));
        $buffer->write(new LogRecord(LogLevel::Warning, 'Could not save the file details, will retry.', 't', 'task-worker', 789155, 'LibraryScanner'));
        $flusher->flushFault();
        self::assertTrue($this->db->exec('ROLLBACK'));
        self::assertSame(['task.started'], $this->storedKinds());

        $clock->advance(5.0);
        $reporter->emit('running', 20, 'Walking the library.');

        self::assertSame(['task.started', 'warning'], $this->storedKinds());
    }

    /** @return list<string> */
    private function storedKinds(): array
    {
        $kinds = [];
        $rows = $this->db?->query('SELECT kind FROM runtime.events WHERE job_id = 1 ORDER BY id');
        while ($rows !== null && $rows !== false && ($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $kinds[] = \App\Core\Utils\Cast::toString($row['kind']);
        }

        return $kinds;
    }

    private function announcer(): FlushedEventsAnnouncer
    {
        $announcer = self::createStub(FlushedEventsAnnouncer::class);
        $announcer->method('announceFlushed')->willReturn(Result::success('published.', LogLevel::Debug));

        return $announcer;
    }

    /** An event repository on a temporary main database with `runtime.db` attached. */
    private function eventRepository(): EventRepository
    {
        $dir = $this->createTemporaryDirectory('reporter-events');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $main->getDb();
        self::assertSucceeded((new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($this->db));

        return new EventRepository($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    public function testEmitFiltersDebugVerboseEchoFromRawOutputBeforePersistingJobLog(): void
    {
        $inputRawOutput = "[DEBUG] preparing command\n"
            . "[VERBOSE] subprocess warmup\n"
            . "[INFO] started\n"
            . "[WARNING] intermittent warning\n"
            . "[ECHO] spinner frame\n"
            . "[ERROR] failed to parse path\n";

        $expectedRawOutput = "[INFO] started\n[WARNING] intermittent warning\n[ERROR] failed to parse path";

        $jobRepository = $this->createMock(TaskJobLifecycleRepository::class);
        $jobRepository->expects($this->once())
            ->method('updateProgress')
            ->with(42, 'running', 55, 'Library scan progress line', $expectedRawOutput)
            ->willReturn(Result::success());

        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publish')->willReturn(Result::success());
        $mercurePublisher->method('publishTaskEvent')->willReturn(Result::success());

        $resultHandler = self::createStub(ResultHandler::class);
        $resultHandler->method('log');

        $taskProgressReporter = new TaskProgressReporter(
            new \App\Core\Utils\SystemMonotonicClock(),
            $jobRepository,
            $mercurePublisher,
            $resultHandler,
            42,
            TaskKeys::scan('scan'),
        );

        $taskProgressReporter->emit('running', 55, 'Library scan progress line', null, 'info', [
            'raw_output' => $inputRawOutput,
        ]);
    }

    public function testEmitWritesNullRawOutputWhenOnlyFilteredLevelsRemain(): void
    {
        $inputRawOutput = "[DEBUG] only debug\n[VERBOSE] only verbose\n[ECHO] only echo\n";

        $jobRepository = $this->createMock(TaskJobLifecycleRepository::class);
        $jobRepository->expects($this->once())
            ->method('updateProgress')
            ->with(77, 'completed', 100, 'Done', null)
            ->willReturn(Result::success());

        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publish')->willReturn(Result::success());
        $mercurePublisher->method('publishTaskEvent')->willReturn(Result::success());

        $resultHandler = self::createStub(ResultHandler::class);
        $resultHandler->method('log');

        $taskProgressReporter = new TaskProgressReporter(
            new \App\Core\Utils\SystemMonotonicClock(),
            $jobRepository,
            $mercurePublisher,
            $resultHandler,
            77,
            TaskKeys::scan('scan'),
        );

        $taskProgressReporter->emit('completed', 100, 'Done', null, 'info', [
            'raw_output' => $inputRawOutput,
        ]);
    }

    /** Every terminal update reaches storage and subscribers inside the cadence window. */
    public function testRepeatedCompletedWithErrorsAlwaysFlushes(): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects(self::exactly(2))->method('updateProgress')->willReturn(Result::success());
        $mercure = $this->createMock(MercurePublisher::class);
        $mercure->expects(self::exactly(2))->method('publishTaskEvent')->willReturn(Result::success());
        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobs, $mercure, self::createStub(ResultHandler::class), 5, TaskKeys::of(ConvertToMp4::class));

        $reporter->emit('completed_with_errors', 40, 'First result.');
        $reporter->emit('completed_with_errors', 40, 'Final result.');
    }

    public function testCoalescesRapidSameStatusProgressToASingleDbWriteAndPublish(): void
    {
        // A burst of same-status intermediate progress that runs well inside the
        // 0.35s cadence window must persist + publish ONCE (the first tick is a
        // status-change milestone); the rest are coalesced away entirely.
        $jobRepository = $this->createMock(TaskJobLifecycleRepository::class);
        $jobRepository->expects($this->once())
            ->method('updateProgress')
            ->willReturn(Result::success());

        $mercurePublisher = $this->createMock(MercurePublisher::class);
        $mercurePublisher->expects($this->once())
            ->method('publishTaskEvent')
            ->willReturn(Result::success());

        $resultHandler = self::createStub(ResultHandler::class);
        $resultHandler->method('log');

        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, $resultHandler, 5, TaskKeys::of(ConvertToMp4::class));

        for ($i = 1; $i <= 50; $i++) {
            $reporter->emit('running', 10 + $i, 'Processing file ' . $i . ' of 50…');
        }
    }

    /**
     * The worker's start line is followed at once by the task's own first line, such as "Removing
     * 5,000 empty titles." The first line falls in the cadence window and was dropped, so a task
     * of one long step said "Worker started" for its whole run. The start line arms one flush, so
     * the task's first line is written and published, and the lines after it are paced again.
     */
    public function testTheTasksFirstLineAfterTheWorkersStartIsAlwaysWritten(): void
    {
        $written = [];
        $jobRepository = $this->createMock(TaskJobLifecycleRepository::class);
        $jobRepository->expects($this->exactly(2))->method('updateProgress')
            ->willReturnCallback(static function (int $jobId, string $status, int $percent, string $message) use (&$written): Result {
                $written[] = $message;
                return Result::success();
            });
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturn(Result::success());
        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 5, TaskKeys::of(ConvertToMp4::class));

        $reporter->started('Convert to MP4', '/media/a.mkv');
        $reporter->emit('running', 1, 'Removing 5,000 empty titles.');
        $reporter->emit('running', 2, 'A tick inside the cadence window.');

        self::assertSame(['Worker started for Convert to MP4.', 'Removing 5,000 empty titles.'], $written);
    }

    /**
     * A line that states work already committed is written inside the cadence window and waits
     * for the database, because a cancel stops the worker with no closing line and the row then
     * keeps the last line it got. The line after it is paced as before.
     */
    public function testALineOfCommittedWorkIsAlwaysWritten(): void
    {
        $written = [];
        $jobRepository = $this->createMock(TaskJobLifecycleRepository::class);
        $jobRepository->expects($this->exactly(3))->method('updateProgress')
            ->willReturnCallback(static function (int $jobId, string $status, int $percent, string $message, ?string $rawOutput, ?string $stagesJson, ?int $mediaFileId, mixed $counts, bool $unlessBusy) use (&$written): Result {
                $written[] = [$message, $unlessBusy];
                return Result::success();
            });
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturn(Result::success());
        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 5, TaskKeys::of(ConvertToMp4::class));

        $reporter->emit('running', 10, 'Removed 10,000 of 45,938 files.');
        $reporter->writeNextLine();
        $reporter->emit('running', 20, 'Removed 20,000 of 45,938 files.');
        $reporter->writeNextLine();
        $reporter->emit('running', 30, 'Removed 30,000 of 45,938 files.');
        $reporter->emit('running', 31, 'A tick inside the cadence window.');

        self::assertSame([
            ['Removed 10,000 of 45,938 files.', false],
            ['Removed 20,000 of 45,938 files.', false],
            ['Removed 30,000 of 45,938 files.', false],
        ], $written);
    }

    /**
     * A failed or canceled run closes at the percent it last wrote, whatever its caller
     * passes, and a completed one at the percent it is handed.
     *
     * @return array<string, array{string, int, int}>
     */
    public static function closingStatuses(): array
    {
        return [
            'canceled' => ['canceled', 100, 52],
            'failed' => ['failed', 0, 52],
            'completed' => ['completed', 100, 100],
        ];
    }

    #[DataProvider('closingStatuses')]
    public function testAFailedOrCanceledRunClosesAtThePercentItReached(string $status, int $passed, int $expected): void
    {
        $written = [];
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturnCallback(function (int $jobId, string $status, int $percent) use (&$written): Result {
            $written[] = $percent;
            return Result::success();
        });
        $published = [];
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturnCallback(function (int $jobId, TaskProgressEvent $event) use (&$published): Result {
            $published[] = $event->toArray()['percent'];
            return Result::success();
        });
        $reporter = new TaskProgressReporter(new SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 5, TaskKeys::of(ConvertToMp4::class));

        $reporter->emit('running', 52, 'Checked 57,433 of 133,751 files.');
        // Coalesced away, so the row still holds 52.
        $reporter->emit('running', 53, 'Checked 58,000 of 133,751 files.');
        $reporter->emit($status, $passed, 'Closing.');

        self::assertSame([52, $expected], $written);
        self::assertSame([52, $expected], $published);
    }

    /** A file's name on Linux is bytes. One that is not UTF-8 keeps no tick from the row or the live update. */
    public function testAFileNameThatIsNotUtf8IsReportedWithoutItsBytes(): void
    {
        $written = [];
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturnCallback(
            function (int $jobId, string $status, int $percent, string $message, ?string $rawOutput, ?string $stages) use (&$written): Result {
                $written[] = [$message, $rawOutput, $stages];

                return Result::success();
            },
        );
        $published = [];
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturnCallback(function (int $jobId, TaskProgressEvent $event) use (&$published): Result {
            $published[] = $event->toArray()['message'];

            return Result::success();
        });
        $reporter = new TaskProgressReporter(new SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 5, TaskKeys::of(ConvertToMp4::class));
        $reporter->setStageSnapshotProvider(static fn(): \App\Core\Progress\StageSnapshot => new \App\Core\Progress\StageSnapshot([
            new \App\Core\Progress\Stage('nfo', 'NFO files', \App\Core\Progress\StageState::Active, note: "vid\xFF.nfo"),
        ]));

        $reporter->emit('running', 5, "Reading vid\xFF.nfo", extra: ['raw_output' => "[INFO] vid\xFF.nfo"]);

        self::assertSame(['Reading vid�.nfo'], $published);
        self::assertCount(1, $written);
        self::assertSame('Reading vid�.nfo', $written[0][0]);
        self::assertStringContainsString('vid�.nfo', (string) $written[0][1]);
        self::assertStringContainsString("vid\u{FFFD}.nfo", (string) $written[0][2]);
    }

    public function testTerminalMilestoneAlwaysFlushesEvenInsideCadenceWindow(): void
    {
        // The first tick establishes 'running'; the terminal 'completed' arrives
        // immediately after (inside the window) but must still write + publish
        // because a terminal state is always a milestone.
        $jobRepository = $this->createMock(TaskJobLifecycleRepository::class);
        $jobRepository->expects($this->exactly(2))
            ->method('updateProgress')
            ->willReturn(Result::success());

        $mercurePublisher = $this->createMock(MercurePublisher::class);
        $mercurePublisher->expects($this->exactly(2))
            ->method('publishTaskEvent')
            ->willReturn(Result::success());

        $resultHandler = self::createStub(ResultHandler::class);
        $resultHandler->method('log');

        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, $resultHandler, 5, TaskKeys::of(ConvertToMp4::class));

        $reporter->emit('running', 40, 'Working…');
        $reporter->emit('completed', 100, 'Done.');
    }

    /**
 * The checklist is built ONLY when the reporter actually writes.
 *
 * This is the load-bearing performance guarantee of the whole staged monitor. `emit()`
 * is called once per FILE during a scan and drops most of those calls inside its
 * cadence window; if the snapshot were built before that early return, a scan would
 * pay to describe itself hundreds of times a second and throw nearly all of it away.
 * Mercure eagerness has slowed this app's scans before, and the fix for it is exactly
 * this ordering.
 */
    public function testTheStageSnapshotIsNotBuiltForATickThatIsCoalescedAway(): void
    {
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturn(Result::success());
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturn(Result::success());
        $resultHandler = self::createStub(ResultHandler::class);

        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, $resultHandler, 42, TaskKeys::scan('scan'));

        $builds = 0;
        $reporter->setStageSnapshotProvider(static function () use (&$builds): StageSnapshot {
            $builds++;
            return new StageSnapshot([new Stage('reconcile', 'Files', StageState::Active, 1, 2)]);
        });

        // First emit is a status change, so it is a milestone and flushes.
        $reporter->emit('running', 1, 'first');
        self::assertSame(1, $builds, 'the flushing emit builds exactly one snapshot');

        // These land inside the 0.35s window with the same status: dropped outright.
        for ($i = 0; $i < 50; $i++) {
            $reporter->emit('running', 2, 'tick ' . $i);
        }

        self::assertSame(1, $builds, 'a coalesced-away tick must not build a snapshot at all');
    }

    /** The same payload goes to the row and onto the wire. Built once, used twice. */
    public function testAFlushingEmitPersistsAndPublishesTheChecklist(): void
    {
        $storedJson = null;
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturnCallback(
            static function (int $jobId, string $status, int $percent, ?string $line, ?string $raw = null, ?string $stages = null) use (&$storedJson): Result {
                $storedJson = $stages;
                return Result::success();
            },
        );

        /** @var TaskProgressEvent|null $published */
        $published = null;
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturnCallback(
            static function (int $jobId, TaskProgressEvent $event, bool $alsoGlobal = false) use (&$published): Result {
                $published = $event;
                return Result::success();
            },
        );

        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 42, TaskKeys::scan('scan'));
        $reporter->setStageSnapshotProvider(static fn(): StageSnapshot => new StageSnapshot(
            [new Stage('reconcile', 'Files', StageState::Active, 120, 4000, 'comparing against the database')],
            'reconciling metadata — 4/9',
        ));

        $reporter->emit('running', 5, 'a line');

        self::assertIsString($storedJson, 'the checklist is persisted so the monitor is right in its first paint');
        $restored = StageSnapshot::fromJson($storedJson, $jsonProblem);
        self::assertCount(1, $restored->stages);
        self::assertSame('reconcile', $restored->stages[0]->key);
        self::assertSame(120, $restored->stages[0]->done);
        self::assertSame('reconciling metadata — 4/9', $restored->tail);

        self::assertNotNull($published);
        $payload = $published->toArray();
        // array_merge'd to the TOP level by TaskProgressEvent::toArray(), not nested under
        // an 'extra' key. Which is the shape the browser actually receives.
        self::assertArrayHasKey('stages', $payload, 'the live event carries the same checklist');
    }

    /** A task with no stages is untouched: no payload key, and the column left alone. */
    /**
     * The push carries the run's count, so a running card's count under its results bar moves with
     * the run, as "2,550 of 3,181 checked" during a library scan's walk, where a page drawn earlier
     * would otherwise keep the count it was drawn with until it is read again.
     */
    public function testAFlushCarriesTheRunsCountForTheResultsBar(): void
    {
        /** @var list<array<string, mixed>> $published */
        $published = [];
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturnCallback(
            static function (int $jobId, TaskProgressEvent $event, bool $alsoGlobal = false) use (&$published): Result {
                $published[] = $event->toArray();
                return Result::success();
            },
        );
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturn(Result::success());
        $jobRepository->method('updateResultTotal')->willReturn(Result::success());

        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 42, 'library-scan');
        $reporter->emit('running', 5, 'Starting');
        $reporter->systemCount(2550, 3181);
        $reporter->emit('completed', 100, 'Scanning files done, step 1 of 11');

        self::assertArrayNotHasKey(TaskProgressEvent::RESULT_COUNTS, $published[0], 'a run that has counted nothing sends no count');
        self::assertSame(
            ['done' => 2550, 'whole' => 3181, 'evaluated' => 2550, 'failed' => 0, 'skipped' => 0, 'changed' => 0, 'matched' => 0, 'would_change' => 0],
            $published[1][TaskProgressEvent::RESULT_COUNTS],
        );
    }

    /**
     * A user task's push carries every count its card's results show, so a page left open writes
     * "4 of 10 files processed" and the bar's changed, failed, and skipped parts from each push.
     */
    public function testAFlushCarriesAUserRunsWholeTally(): void
    {
        /** @var list<array<string, mixed>> $published */
        $published = [];
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturnCallback(
            static function (int $jobId, TaskProgressEvent $event, bool $alsoGlobal = false) use (&$published): Result {
                $published[] = $event->toArray();
                return Result::success();
            },
        );
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturn(Result::success());

        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 42, 'move-files');
        $reporter->setResultCounts(new TaskRunSummary(10, 3, 1, 2, 1, matched: 4, wouldChange: 5));
        $reporter->emit('running', 40, 'Processing file 6 of 10…');

        self::assertSame(
            ['done' => 4, 'whole' => 10, 'evaluated' => 3, 'failed' => 1, 'skipped' => 2, 'changed' => 1, 'matched' => 4, 'would_change' => 5],
            $published[0][TaskProgressEvent::RESULT_COUNTS],
        );
    }

    /**
     * A stop that ends the worker, as Cancel and a time limit send it, writes the tally the reporter
     * holds and has not flushed yet, because the canceled sentence on the Task Dashboard is made from
     * the job's counts, and a tally that waits for the next write would leave the files the run
     * finished last uncounted. A tally a write carried already is not written again.
     */
    public function testAStopWritesTheTallyTheNextFlushWouldHaveWritten(): void
    {
        /** @var list<string> $written */
        $written = [];
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturnCallback(static function (int $jobId, string $status, int $percent, ?string $line, ?string $raw = null, ?string $stages = null, ?int $file = null, ?TaskRunSummary $counts = null) use (&$written): Result {
            $written[] = 'progress ' . ($counts === null ? '-' : $counts->evaluated);

            return Result::success();
        });
        $jobRepository->method('updateRunningCounts')->willReturnCallback(static function (int $jobId, TaskRunSummary $counts) use (&$written): Result {
            $written[] = 'stop ' . $jobId . ' ' . $counts->evaluated . ' of ' . $counts->total;

            return Result::success();
        });
        $stop = new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class));
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturn(Result::success());
        $reporter = new TaskProgressReporter(new SettableMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 42, 'find-abnormal-episode-size', runStopWrites: $stop);

        $reporter->setResultCounts(new TaskRunSummary(12, 4, 0, 0, 0));
        $reporter->emit('running', 30, 'Checking file 5 of 12.');
        $reporter->setResultCounts(new TaskRunSummary(12, 5, 0, 0, 0));
        // Inside the cadence window, so this line is dropped and the tally of 5 waits.
        $reporter->emit('running', 35, 'Checking file 6 of 12.');
        $stop->writeNow();
        $stop->writeNow();

        self::assertSame(['progress 4', 'stop 42 5 of 12'], $written);
    }

    public function testATaskWithoutStagesPublishesNoChecklistAndClearsNothing(): void
    {
        $sawStagesArg = 'unset';
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturnCallback(
            static function (int $jobId, string $status, int $percent, ?string $line, ?string $raw = null, ?string $stages = null) use (&$sawStagesArg): Result {
                $sawStagesArg = $stages;
                return Result::success();
            },
        );

        /** @var TaskProgressEvent|null $published */
        $published = null;
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturnCallback(
            static function (int $jobId, TaskProgressEvent $event, bool $alsoGlobal = false) use (&$published): Result {
                $published = $event;
                return Result::success();
            },
        );

        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 42, 'some-user-task');
        $reporter->emit('running', 5, 'a line');

        self::assertNull($sawStagesArg, 'null means "no news", never "blank the column"');
        self::assertNotNull($published);
        self::assertArrayNotHasKey('stages', $published->toArray());
    }

    /**
 * A monitor is an observation of the work, never part of it: a provider that throws
 * must cost one emit's checklist and nothing else.
 */
    public function testAThrowingSnapshotProviderDoesNotBreakTheEmit(): void
    {
        $updated = false;
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturnCallback(
            static function () use (&$updated): Result {
                $updated = true;
                return Result::success();
            },
        );
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturn(Result::success());

        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 42, TaskKeys::scan('scan'));
        // A provider whose collaborator blows up mid-build. The realistic runtime
        // failure, since returning the wrong TYPE is already impossible (PHPStan enforces
        // the provider's signature). Raised through PHPUnit's willThrowException rather
        // than a `throw` statement, which the codebase bans outside bootstrap paths.
        $exploding = self::createStub(MonotonicClock::class);
        $exploding->method('now')->willThrowException(new \RuntimeException('snapshot exploded'));
        $reporter->setStageSnapshotProvider(static function () use ($exploding): StageSnapshot {
            $exploding->now();
            return StageSnapshot::empty();
        });

        $reporter->emit('running', 5, 'a line');

        self::assertTrue($updated, 'the progress write still happened');
    }

    /**
 * The checklist survives the WORKER'S opening emit, replayed exactly.
 *
 * This is the sequence that actually runs, and the one the earlier tests missed by
 * starting from a fresh reporter: {@see \App\Tasks\Execution\TaskWorkerService} emits
 * `running` BEFORE calling `execute()`, on this same reporter. By the time the task
 * declares its checklist and emits its own opening line, `running` is no longer a
 * status change and the cadence window is still open. So that emit was coalesced
 * away, taking the only early chance to write the checklist with it.
 *
 * For a library scan that is not one lost line. Its next emit is the reconcile phase
 * opening (also inside the window), and after that it walks the whole tree building a
 * file list before it can report a unit. Minutes in which the job had published
 * nothing at all. Declaring a checklist now arms one forced flush.
 */
    public function testAChecklistDeclaredAfterTheWorkersOpeningEmitStillReachesTheRow(): void
    {
        $stagesWrites = [];
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturnCallback(
            static function (int $jobId, string $status, int $percent, ?string $line, ?string $raw = null, ?string $stages = null) use (&$stagesWrites): Result {
                $stagesWrites[] = $stages;
                return Result::success();
            },
        );
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturn(Result::success());

        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 42, TaskKeys::scan('scan'));

        // 1. The worker's own line. A milestone (queued -> running), so it flushes and
        // stamps the cadence clock. And it carries no checklist, because the task has
        // not been handed control yet.
        $reporter->emit('running', 5, 'Worker started for Library Scan.', null, 'debug');
        self::assertCount(1, $stagesWrites);
        self::assertNull($stagesWrites[0]);

        // 2. execute() declares the checklist and emits its opening line, well inside the
        // cadence window and with the status unchanged.
        $reporter->setStageSnapshotProvider(static fn(): StageSnapshot => new StageSnapshot(
            [new Stage('reconcile', 'Files', StageState::Active, null, null, '')],
        ));
        $reporter->emit('running', 1, 'Starting library scan — 4 steps.');

        self::assertCount(2, $stagesWrites, 'the opening emit must not be coalesced away');
        self::assertIsString($stagesWrites[1]);
        self::assertSame('reconcile', StageSnapshot::fromJson($stagesWrites[1], $jsonProblem)->stages[0]->key);
    }

    /** The forced flush is ONE write, not a cadence change. The hot loop stays coalesced. */
    public function testTheForcedFlushDoesNotDisableCoalescingForTheRestOfTheRun(): void
    {
        $writes = 0;
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturnCallback(
            static function () use (&$writes): Result {
                $writes++;
                return Result::success();
            },
        );
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturn(Result::success());

        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 42, TaskKeys::scan('scan'));
        $reporter->emit('running', 5, 'worker line');
        $reporter->setStageSnapshotProvider(static fn(): StageSnapshot => new StageSnapshot(
            [new Stage('reconcile', 'Files', StageState::Active)],
        ));
        $reporter->emit('running', 1, 'opening line');
        self::assertSame(2, $writes);

        for ($i = 0; $i < 50; $i++) {
            $reporter->emit('running', 2, 'tick ' . $i);
        }

        self::assertSame(2, $writes, 'the per-file ticks are still dropped inside the window');
    }

    /**
     * The run's first file and a file after a slow one flush at once, and a file after a fast
     * one rides the cadence. A terminal event names no file.
     */
    public function testTheFileInFlightRidesTheProgressWrite(): void
    {
        $writes = [];
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturnCallback(
            static function (int $jobId, string $status, int $percent, ?string $line, ?string $raw = null, ?string $stages = null, ?int $current = null) use (&$writes): Result {
                $writes[] = $current;
                return Result::success();
            },
        );
        $files = [];
        $jobRepository->method('writeFileInWork')->willReturnCallback(static function (int $jobId, int $mediaFileId) use (&$files): Result {
            $files[] = [$jobId, $mediaFileId];

            return Result::successWithInt(1);
        });
        $events = [];
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturnCallback(
            static function (int $jobId, TaskProgressEvent $event) use (&$events): Result {
                $events[] = $event->toArray();
                return Result::success();
            },
        );
        $clock = new SettableMonotonicClock();

        $reporter = new TaskProgressReporter($clock, $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 42, TaskKeys::scan('scan'));
        $reporter->emit('running', 5, 'worker line');
        $reporter->setCurrentMediaFileId(7);
        $reporter->emit('running', 6, 'file 1');
        self::assertSame([null, 7], $writes, 'the first file is forced through the window');

        $clock->advance(0.5);
        $reporter->emit('running', 7, 'file 2 of 3');
        $reporter->setCurrentMediaFileId(8);
        $reporter->emit('running', 7, 'file 2 of 3');
        self::assertSame([null, 7, 7, 8], $writes, 'a file after a slow one is forced through the window');

        $clock->advance(0.01);
        $reporter->setCurrentMediaFileId(9);
        $reporter->emit('running', 8, 'file 3 of 3');
        self::assertSame([null, 7, 7, 8], $writes, 'a file after a fast one waits for the cadence');
        self::assertArrayNotHasKey('current_media_file_id', $events[0]);
        self::assertSame(8, $events[3]['current_media_file_id'] ?? null);

        // A checksum read of the file starts, and a Cancel could end the worker before the cadence.
        $reporter->writeFileInWork();
        $reporter->writeFileInWork();
        self::assertSame([[42, 9]], $files, 'the file is written once as its read starts');

        $reporter->emit('completed', 100, 'Done');
        self::assertSame([null, 7, 7, 8, 9], $writes);
        self::assertArrayNotHasKey('current_media_file_id', $events[4], 'a terminal event names no file');
    }

    /** The tally rides the next write that goes out, and never forces one through the cadence. */
    public function testTheTallyRidesTheNextProgressWrite(): void
    {
        $writes = [];
        $jobRepository = self::createStub(TaskJobLifecycleRepository::class);
        $jobRepository->method('updateProgress')->willReturnCallback(
            static function (int $jobId, string $status, int $percent, ?string $line, ?string $raw = null, ?string $stages = null, ?int $current = null, ?TaskRunSummary $counts = null) use (&$writes): Result {
                $writes[] = $counts?->evaluated;
                return Result::success();
            },
        );
        $mercurePublisher = self::createStub(MercurePublisher::class);
        $mercurePublisher->method('publishTaskEvent')->willReturn(Result::success());
        $clock = new SettableMonotonicClock();
        $reporter = new TaskProgressReporter($clock, $jobRepository, $mercurePublisher, self::createStub(ResultHandler::class), 42, 'task');

        $reporter->emit('running', 5, 'File 1');
        $reporter->setResultCounts(new TaskRunSummary(total: 3, evaluated: 1, failed: 0, skipped: 0, changed: 1));
        $reporter->emit('running', 6, 'File 2');
        self::assertSame([null], $writes, 'a tally inside the cadence window waits');

        $clock->advance(5.0);
        $reporter->emit('running', 7, 'File 3');
        self::assertSame([null, 1], $writes);
    }

    public function testNormalizedStatusCoalescesAndCompletionFlushesAtOneHundred(): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects($this->exactly(2))->method('updateProgress')->willReturn(Result::success());
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->exactly(2))->method('publishTaskEvent')
            ->with(7, $this->anything(), true)->willReturn(Result::success());
        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobs, $publisher, self::createStub(ResultHandler::class), 7, 'task');

        $reporter->emit('running', 1, 'Start');
        $reporter->emit(' RUNNING ', 99, 'Tick');
        $reporter->emit('running', 100, 'Complete');
    }

    public function testIntermediateWritesHonorTheGlobalPublishInterval(): void
    {
        $globals = [];
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('updateProgress')->willReturn(Result::success());
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->exactly(4))->method('publishTaskEvent')->willReturnCallback(
            static function (int $id, TaskProgressEvent $event, bool $alsoGlobal) use (&$globals): Result {
                $globals[] = $alsoGlobal;
                return Result::success();
            },
        );
        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobs, $publisher, self::createStub(ResultHandler::class), 7, 'task');
        $flush = new \ReflectionProperty(TaskProgressReporter::class, 'lastFlushAt');
        $global = new \ReflectionProperty(TaskProgressReporter::class, 'lastGlobalPublishAt');

        $reporter->emit('running', 1, 'Start');
        $flush->setValue($reporter, 0.0);
        $reporter->emit('running', 2, 'Local');
        $flush->setValue($reporter, 0.0);
        $global->setValue($reporter, 0.0);
        $reporter->emit('running', 3, 'Global');
        $flush->setValue($reporter, 0.0);
        $reporter->emit('running', 4, 'Local again');

        self::assertSame([true, false, true, false], $globals);
    }

    public function testRawOutputKeepsInlineLevelTextAndEmptyOutputBecomesNull(): void
    {
        $raw = [];
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects($this->exactly(2))->method('updateProgress')->willReturnCallback(
            static function (int $id, string $status, int $percent, ?string $message, ?string $output = null) use (&$raw): Result {
                $raw[] = $output;
                return Result::success();
            },
        );
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturn(Result::success());
        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobs, $publisher, self::createStub(ResultHandler::class), 7, 'task');

        $reporter->emit('running', 1, 'Start', extra: ['raw_output' => "\n[INFO] quoted [DEBUG] text\n"]);
        $reporter->emit('completed', 100, 'Done', extra: ['raw_output' => '']);

        self::assertSame(['[INFO] quoted [DEBUG] text', null], $raw);
    }

    /** @param Result<bool> $answer */
    #[\PHPUnit\Framework\Attributes\DataProvider('cancelResults')]
    public function testCancellationRequiresASuccessfulPositiveAnswer(Result $answer, bool $expected): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects($this->once())->method('isCancelRequested')->with(7)->willReturn($answer);
        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobs, self::createStub(MercurePublisher::class), self::createStub(ResultHandler::class), 7, 'task');

        self::assertSame($expected, $reporter->isCancelRequested());
    }

    /** @return iterable<string, array{Result<bool>, bool}> */
    public static function cancelResults(): iterable
    {
        yield 'requested' => [Result::successWithBool(true), true];
        yield 'clear' => [Result::successWithBool(false), false];
        yield 'failure' => [Result::databaseFailure('Unavailable'), false];
    }

    public function testRemovingAProviderDisarmsItsPendingFlush(): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects($this->once())->method('updateProgress')->willReturn(Result::success());
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturn(Result::success());
        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), $jobs, $publisher, self::createStub(ResultHandler::class), 7, 'task');
        $reporter->emit('running', 1, 'Start');
        $reporter->setStageSnapshotProvider(static fn(): StageSnapshot => StageSnapshot::empty());
        $reporter->setStageSnapshotProvider(null);
        $reporter->emit('running', 2, 'Tick');
    }


    #[\PHPUnit\Framework\Attributes\DataProvider('directLogLevels')]
    public function testDirectLogLevelsKeepTheirResultMeaning(string $level, \App\Core\Models\LogLevel $expected): void
    {
        $handler = $this->createMock(ResultHandler::class);
        $handler->expects($this->once())->method('log')
            ->with($this->callback(static function (Result $result) use ($expected): bool {
                self::assertSame($expected, $result->getLogLevel());
                self::assertSame('TaskProgressReporter', $result->getCategory());
                return true;
            }), null);
        $reporter = new TaskProgressReporter(new \App\Core\Utils\SystemMonotonicClock(), self::createStub(TaskJobLifecycleRepository::class), self::createStub(MercurePublisher::class), $handler, 7, 'task');

        $reporter->logDirect('A diagnostic', $level);
    }

    /** @return iterable<string, array{string, \App\Core\Models\LogLevel}> */
    public static function directLogLevels(): iterable
    {
        yield 'debug' => ['debug', \App\Core\Models\LogLevel::Debug];
        yield 'verbose' => ['verbose', \App\Core\Models\LogLevel::Verbose];
        yield 'info' => ['info', \App\Core\Models\LogLevel::Info];
        yield 'warning' => ['warning', \App\Core\Models\LogLevel::Warning];
        yield 'error' => ['error', \App\Core\Models\LogLevel::Error];
        yield 'unknown' => ['other', \App\Core\Models\LogLevel::Error];
    }

}
